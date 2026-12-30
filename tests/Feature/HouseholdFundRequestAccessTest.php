<?php

namespace Tests\Feature;

use App\Exports\FundRequestsExport;
use App\Models\Employee;
use App\Models\FundRequest;
use App\Models\Permission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Tests\TestCase;
use Tests\Traits\BaseExport;
use Tests\Traits\MakesTestHouseholdApplications;
use Throwable;

class HouseholdFundRequestAccessTest extends TestCase
{
    use DatabaseTransactions;
    use BaseExport;
    use MakesTestHouseholdApplications;

    /**
     * Reject approval by other employees and prevent the assigned validator from using the ordinary approval route.
     *
     * @throws Throwable
     * @return void
     */
    public function testOnlyTheAssignedValidatorCanUseHouseholdApproval(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'applicant' => $applicant,
            'validator' => $validator,
        ] = $this->makeHouseholdFixture();

        $other = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::VALIDATE_RECORDS]);
        $staff = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::VIEW_FUNDS]);
        $manager = $sponsor->findEmployee($sponsor->identity);
        $fund->fund_config->forceFill(['allow_fund_request_profile_copy' => true])->save();

        $answers = $this->householdAnswers();

        foreach (array_filter($answers, filled(...)) as $key => $value) {
            $this->makeValidatedIdentityRecordForFund($applicant, $fund, $key, $value);
        }

        foreach ($fund->criteria as $criterion) {
            $this->assertTrue($fund->checkFundCriteria($applicant, $criterion), $criterion->record_type_key);
        }

        $this->apiApplyForFundRequest($fund, $applicant)->assertForbidden();
        $this->assertFalse($fund->vouchers()->exists());
        $response = $this->postHouseholdAnswers($fund, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertForbidden();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => str_repeat('0', 64),
                'print_requested' => false,
            ])
            ->assertForbidden();

        $this->apiFundRequestAssignRequest($request, $manager)->assertOk();
        $this->assertTrue($sponsor->identityCan($manager->identity, Permission::MANAGE_IDENTITIES));
        $this->apiFundRequestProfileCopyPreviewRequest($request, $manager)->assertForbidden();
        $this->apiFundRequestResignRequest($request, $manager)->assertOk();

        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
        $this->assertFalse($sponsor->identityCan($validator->identity, Permission::MANAGE_IDENTITIES));
        $this->assertFalse($sponsor->identityCan($validator->identity, Permission::VIEW_PERSON_BSN_DATA));
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        foreach ([$staff, $other] as $employee) {
            $this->apiFundRequestHouseholdPreviewRequest($request, $employee)->assertForbidden();
            $this->apiFundRequestHouseholdApproveRequest($request, $employee, $approval)->assertForbidden();
        }

        $this->apiFundRequestApproveRequest($request, $validator)->assertForbidden();
        $this->apiFundRequestFormulaRequest($request, $validator)->assertForbidden();
        $this->apiFundRequestProfileCopyPreviewRequest($request, $validator)->assertForbidden();

        $this
            ->apiMakeFundRequestRecordRequest($request, [
                'record_type_key' => 'partner_bsn',
                'value' => $this->makeUniqueBsn(),
            ], $validator)
            ->assertForbidden();

        foreach ([
            ['preview_version', Arr::except($approval, 'preview_version')],
            ['print_requested', Arr::except($approval, 'print_requested')],
            ['print_requested', [...$approval, 'print_requested' => '1']],
        ] as [$field, $payload]) {
            $this
                ->apiFundRequestHouseholdApproveRequest($request, $validator, $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($request->records->contains('record_type_key', 'partner_bsn'));
        $this->assertFalse($fund->vouchers()->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());

        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $this->assertTrue($request->refresh()->isApproved());
        $this->assertSame($applicant->id, $request->vouchers()->sole()->identity_id);

        $ordinary = $this->makeTestFund($sponsor);
        $records = [$this->makeRequestCriterionValue($ordinary, 'children_nth', '5')];
        $response = $this->apiMakeFundRequestRequest($applicant, $ordinary, compact('records'), false);
        $regular = FundRequest::findOrFail($response->assertSuccessful()->json('data.id'));
        $this->apiFundRequestAssignRequest($regular, $validator)->assertOk();
        $this->apiFundRequestHouseholdPreviewRequest($regular, $validator)->assertForbidden();
        $this->apiFundRequestHouseholdApproveRequest($regular, $validator, $approval)->assertForbidden();
        $this->assertTrue($regular->refresh()->isPending());
    }

    /**
     * Check who can see BSNs, attachments and history after reassignment or when the sponsor disables BSN access.
     *
     * @throws Throwable
     * @return void
     */
    public function testRelativeBsnsAndFilesFollowAssignmentAndOrganizationAccess(): void
    {
        $key = 'household_partner_bsn';

        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'applicant' => $applicant,
            'validator' => $validator,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture([$key, 'given_name']);

        $next = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::VALIDATE_RECORDS]);
        $manager = $sponsor->findEmployee($sponsor->identity);
        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $files = [];

        foreach ([$key, 'given_name'] as $field) {
            $files[$field] = $this
                ->apiUploadFileRequest($applicant, [
                    'file' => UploadedFile::fake()->image("$field.jpg"),
                    'type' => 'fund_request_record_proof',
                ])
                ->assertSuccessful()
                ->json('data.uid');
        }

        $response = $this->postHouseholdAnswers($fund, $applicant, $answers, $files)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $partner = $request->records->sole('record_type_key', $key);
        $ordinary = $request->records->sole('record_type_key', 'given_name');
        $attachment = $partner->files->sole();
        $ordinaryFile = $ordinary->files->sole();
        $relatives = Arr::except($bsns, 'applicant');

        $detail = $this->apiGetWebshopFundRequestDetail($request, $applicant)->assertOk();
        $records = $detail->collect('data.records')->keyBy('record_type_key');

        foreach ($relatives as $slot => $bsn) {
            $this->assertFalse($records->has("household_{$slot}_bsn"));
            $this->assertStringNotContainsString($bsn, $detail->getContent());
        }

        $this->assertSame($ordinary->value, $records['given_name']['value']);
        $this->apiGetWebshopFundRequestRecord($partner, $applicant)->assertForbidden();
        $this->apiGetFileRequest($applicant, $attachment)->assertForbidden();
        $this->apiDownloadFileRequest($applicant, $attachment)->assertForbidden();
        $this->apiGetWebshopFundRequestRecord($ordinary, $applicant)->assertOk()->assertJsonPath('data.value', 'Ada');

        $this
            ->apiGetFileRequest($applicant, $ordinaryFile)
            ->assertOk()
            ->assertJsonPath('data.uid', $files['given_name']);

        $this->assertNotEmpty($this->apiDownloadFileRequest($applicant, $ordinaryFile)->assertOk()->streamedContent());

        $unassigned = $this->apiGetFundRequestRequest($sponsor, $validator, $request)->assertOk();
        $unassigned->assertJsonPath('data.bsn', $bsns['applicant'])->assertJsonPath('data.employee_id', null);
        $records = $unassigned->collect('data.records')->keyBy('record_type_key');

        foreach ($relatives as $slot => $bsn) {
            $this->assertSame($bsn, $records["household_{$slot}_bsn"]['value']);
        }

        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();

        $this
            ->apiMakeFundRequestClarificationRequest($request, $validator, [
                'fund_request_record_id' => $partner->id,
                'question' => 'Please confirm this number.',
                'text_requirement' => 'required',
                'files_requirement' => 'no',
            ])
            ->assertForbidden();

        $this->assertFalse($request->clarifications()->exists());

        do {
            $corrected = $this->makeUniqueBsn();
        } while (in_array($corrected, $bsns, true));

        $this->apiUpdateFundRequestRecordRequest($partner, ['value' => $corrected], $validator)->assertOk();
        $event = $partner->refresh()->historyLogs()->sole();
        $raw = $event->getRawOriginal('data');
        $this->assertStringNotContainsString($bsns['partner'], $raw);
        $this->assertStringNotContainsString($corrected, $raw);

        $assertAccess = function (Employee $reviewer) use (
            $sponsor,
            $request,
            $key,
            $corrected,
            $files,
            $bsns,
            $attachment,
        ): void {
            $detail = $this->apiGetFundRequestRequest($sponsor, $reviewer, $request)->assertOk();
            $records = $detail->collect('data.records')->keyBy('record_type_key');
            $this->assertSame($corrected, $records[$key]['value']);
            $this->assertSame($bsns['child_1'], $records['household_child_1_bsn']['value']);
            $this->assertSame($bsns['child_2'], $records['household_child_2_bsn']['value']);
            $this->assertSame($files[$key], $records[$key]['files'][0]['uid']);
            $this->assertSame($bsns['partner'], $records[$key]['history'][0]['old_value']);
            $this->assertSame($corrected, $records[$key]['history'][0]['new_value']);
            $record = $request->records->sole('record_type_key', $key);
            $index = $this->apiGetFundRequestRecordsRequest($request, $reviewer)->assertOk();
            $single = $this->apiGetFundRequestRecordRequest($record, $reviewer)->assertOk();

            foreach ([$index->collect('data')->sole('id', $record->id), $single->json('data')] as $visible) {
                $this->assertSame($corrected, $visible['value']);
                $this->assertSame($bsns['partner'], $visible['history'][0]['old_value']);
                $this->assertSame($files[$key], $visible['files'][0]['uid']);
            }

            $this->apiGetFileRequest($reviewer->identity, $attachment)->assertOk();
            $download = $this->apiDownloadFileRequest($reviewer->identity, $attachment)->assertOk();
            $this->assertNotEmpty($download->streamedContent());
        };

        $assertAccess($validator);

        $this
            ->apiFundRequestAssignEmployeeRequest($request, $manager, ['employee_id' => $next->id])
            ->assertOk()
            ->assertJsonPath('data.employee_id', $next->id);

        $assertAccess($next);

        $assertRestricted = function (Employee $reviewer, ?string $name) use (
            $request,
            $partner,
            $ordinary,
            $files,
            $key,
            $bsns,
            $corrected,
        ): void {
            $this->apiGetFundRequestRecordRequest($partner, $reviewer)->assertForbidden();
            $index = $this->apiGetFundRequestRecordsRequest($request, $reviewer)->assertOk();
            $this->assertStringNotContainsString($files[$key], $index->getContent());

            foreach ([$bsns['partner'], $bsns['child_1'], $bsns['child_2'], $corrected] as $bsn) {
                $this->assertStringNotContainsString($bsn, $index->getContent());
            }

            $record = $index->collect('data')->sole('id', $partner->id);
            $this->assertNull($record['value']);
            $this->assertSame([], $record['files']);
            $this->assertSame([], $record['history']);
            $this->assertSame([], $record['clarifications']);

            $this
                ->apiGetFundRequestRecordRequest($ordinary, $reviewer)
                ->assertOk()
                ->assertJsonPath('data.value', $name);
        };

        $assertRestricted($validator, null);
        $former = $this->apiGetFundRequestRequest($sponsor, $validator, $request)->assertOk();
        $former->assertJsonPath('data.bsn', $bsns['applicant']);
        $this->apiGetFileRequest($validator->identity, $attachment)->assertForbidden();
        $this->apiDownloadFileRequest($validator->identity, $attachment)->assertForbidden();

        $sponsor->forceFill(['bsn_enabled' => false])->save();
        $assertRestricted($next, 'Ada');
        $disabled = $this->apiGetFundRequestRequest($sponsor, $next, $request)->assertOk();
        $disabled->assertJsonPath('data.bsn', null);

        foreach ([$former, $disabled] as $hidden) {
            $records = $hidden->collect('data.records')->keyBy('record_type_key');
            $this->assertStringNotContainsString($files[$key], $hidden->getContent());

            foreach ($relatives as $slot => $bsn) {
                $this->assertFalse($records->has("household_{$slot}_bsn"));
                $this->assertStringNotContainsString($bsn, $hidden->getContent());
            }

            $this->assertStringNotContainsString($corrected, $hidden->getContent());
        }

        $this->apiGetFileRequest($next->identity, $attachment)->assertForbidden();
        $this->apiDownloadFileRequest($next->identity, $attachment)->assertForbidden();
        $this->apiUpdateFundRequestRecordRequest($partner, ['value' => $bsns['partner']], $next)->assertForbidden();
        $this->assertSame($corrected, $partner->refresh()->value);
        $this->assertCount(1, $partner->historyLogs());

        $sponsor->forceFill(['bsn_enabled' => true])->save();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $next)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $next, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk()
            ->assertJsonMissingPath('data.household_outcomes');

        $approved = $this->apiGetFundRequestRequest($sponsor, $next, $request)->assertOk();
        $approved->assertJsonCount(4, 'data.household_outcomes');
        $outcomes = json_encode($approved->json('data.household_outcomes'), JSON_THROW_ON_ERROR);

        foreach ([...$bsns, $corrected] as $bsn) {
            $this->assertStringNotContainsString($bsn, $outcomes);
        }

        $this
            ->apiGetFundRequestRequest($sponsor, $validator, $request)
            ->assertOk()
            ->assertJsonMissingPath('data.household_outcomes');

        $this
            ->apiGetFundRequestsRequest($sponsor, $next, ['fund_id' => $fund->id])
            ->assertOk()
            ->assertJsonPath('data.0.id', $request->id)
            ->assertJsonMissingPath('data.0.household_outcomes');

        $this
            ->apiGetWebshopFundRequestDetail($request, $applicant)
            ->assertOk()
            ->assertJsonMissingPath('data.household_outcomes');
    }

    /**
     * Apply assignment restrictions to dashboard exports and hide all BSNs in both exports when BSN access is off.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdBsnVisibilityInDashboardAndBiExports(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $sponsor->forceFill(['allow_bi_connection' => true])->save();
        $other = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::VALIDATE_RECORDS]);
        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $this->householdAnswers($bsns));

        $ip = '192.168.0.1';
        $this->serverVariables = ['REMOTE_ADDR' => $ip];
        $token = $this->createBiConnectionToken($sponsor, $ip, ['fund_requests']);
        $fundColumn = FundRequestsExport::trans('fund_name');
        $bsnColumn = FundRequestsExport::trans('bsn');

        $export = function (Employee $employee) use ($fundColumn, $fund): array {
            $rows = $this->assertCsvExportResponse($this->apiExportFundRequestsRequest($employee));
            $headers = array_shift($rows);
            $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");

            return collect($rows)->map(fn ($row) => array_combine($headers, $row))->sole($fundColumn, $fund->name);
        };

        $search = function (string $q) use ($other, $sponsor): array {
            $response = $this->apiGetFundRequestsRequest($sponsor, $other, compact('q'))->assertOk();

            return $response->collect('data')->pluck('id')->all();
        };

        $this->assertSame([$request->id], $search($bsns['applicant']));
        $assigned = $export($validator);
        $restricted = $export($other);
        $bi = $this->getBiExportResponse($token)->assertOk()->collect('Aanvragen')->sole($fundColumn, $fund->name);

        foreach ([$assigned, $restricted, $bi] as $row) {
            $this->assertSame('Ada', $row['given_name']);
            $this->assertSame($bsns['applicant'], $row[$bsnColumn]);
        }

        $relatives = Arr::except($bsns, 'applicant');

        foreach ($relatives as $slot => $bsn) {
            $key = "household_{$slot}_bsn";
            $this->assertSame($bsn, $assigned[$key]);
            $this->assertSame($bsn, $bi[$key]);
            $this->assertSame('-', $restricted[$key]);
            $this->assertNotContains($bsn, $restricted);
        }

        $sponsor->forceFill(['bsn_enabled' => false])->save();
        $this->assertSame([], $search($bsns['applicant']));
        $this->assertSame([$request->id], $search($applicant->email));
        $bi = $this->getBiExportResponse($token)->assertOk()->collect('Aanvragen')->sole($fundColumn, $fund->name);

        foreach ([$export($validator), $bi] as $row) {
            $this->assertSame('Ada', $row['given_name']);
            $this->assertSame('-', $row[$bsnColumn]);
            $this->assertEmpty(array_intersect($bsns, $row));

            foreach (array_keys($relatives) as $slot) {
                $this->assertArrayNotHasKey("household_{$slot}_bsn", $row);
            }
        }
    }
}
