<?php

namespace Tests\Feature;

use App\Enums\RecordValidationKey;
use App\Models\FundFormula;
use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Services\FileService\Models\File;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Tests\TestCase;
use Tests\Traits\MakesTestHouseholdApplications;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class HouseholdFundRequestTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestHouseholdApplications;
    use MakesTestVouchers;

    /**
     * Reject the application if a partner or child BSN field has a missing or incorrect validation preset.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdBsnCriteriaRequireTheBsnPreset(): void
    {
        ['adult' => $fund, 'applicant' => $applicant, 'bsns' => $bsns] = $this->makeHouseholdFixture();
        $answers = $this->householdAnswers($bsns);

        $invalidPresets = ['household_partner_bsn' => null, 'household_child_1_bsn' => RecordValidationKey::SHORT_TEXT];

        foreach ($invalidPresets as $key => $preset) {
            $type = $fund->criteria->sole('record_type_key', $key)->record_type;
            $type->update(['validation_key' => $preset]);

            $this
                ->postHouseholdAnswers($fund, $applicant, $answers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('criteria');

            $type->update(['validation_key' => RecordValidationKey::BSN]);
        }

        $this->assertFalse($fund->fund_requests()->exists());
        $this->postHouseholdAnswers($fund, $applicant, $answers)->assertSuccessful();
    }

    /**
     * Reject approval if a new validation preset no longer accepts the child's initials.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdApprovalRechecksRecordPresetsAfterPreview(): void
    {
        [
            'adult' => $fund,
            'applicant' => $applicant,
            'bsns' => $bsns,
            'validator' => $validator,
        ] = $this->makeHouseholdFixture();

        $answers = $this->householdAnswers($bsns);
        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $record = $request->records->sole('record_type_key', 'household_child_1_initials');
        $record->record_type->update(['validation_key' => RecordValidationKey::SHORT_TEXT]);

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$record->id.value");

        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($request->vouchers()->exists());
    }

    /**
     * Use the corrected income for the applicant's award and keep it out of the family's profiles.
     *
     * @throws Throwable
     * @return void
     */
    public function testCorrectedIncomeBecomesATrustedRecordOnlyForTheApplicant(): void
    {
        [
            'adult' => $fund,
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $income = $this->makeRecordTypeForKey(
            $sponsor,
            'income_level',
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $note = $this->makeRecordTypeForKey(
            $sponsor,
            'applicant_note',
            RecordType::TYPE_STRING,
            RecordType::CONTROL_TYPE_TEXT,
        );

        $income->update(['profile_records' => true]);
        $partner = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $this->makeValidatedIdentityRecordForFund($applicant, $fund, $income->key, '42000');
        $this->makeValidatedIdentityRecordForFund($partner, $fund, $income->key, '15000');

        foreach ([0 => 50, 30000 => 25] as $value => $amount) {
            $formula = $fund->fund_formulas()->create(['type' => FundFormula::TYPE_FIXED, 'amount' => $amount]);
            $formula->conditions()->create(['record_type_id' => $income->id, 'operator' => '=', 'value' => $value]);
        }

        $criteria = $fund->criteria->map(fn ($criterion) => $criterion->getAttributes())->all();
        $criteria[] = $this->makeCriterion($income->key, '30000', '<=', '0');
        $criteria[] = [...$this->makeCriterion($note->key, '', '*'), 'optional' => true];
        $this->updateCriteriaRequest($criteria, $fund)->assertSuccessful();
        $fund->refresh();

        $answers = $this->householdAnswers($bsns);
        $answers[$note->key] = '';
        $index = count($answers);

        $this
            ->postHouseholdAnswers($fund, $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        foreach (['', -1, 30001, 'invalid'] as $value) {
            $this
                ->postHouseholdAnswers($fund, $applicant, [...$answers, $income->key => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors("records.$index.value");
        }

        $answers[$income->key] = 0;
        $indices = array_flip(array_keys($answers));

        foreach (['household_partner_bsn' => (int) $bsns['partner'], $note->key => 123] as $key => $value) {
            $this
                ->postHouseholdAnswers($fund, $applicant, [...$answers, $key => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors("records.$indices[$key].value");
        }

        $records = $this->householdRecords($fund, $answers);
        $records[$index]['value'] = 24567.89;
        $headers = $this->makeWebshopHeaders($applicant, $fund);
        $this->apiMakeFundRequestRequest($applicant, $fund, compact('records'), true, $headers)->assertSuccessful();

        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $record = $request->records->sole('record_type_key', $income->key);
        $this->assertSame('0', $record->value);
        $this->assertSame('', $request->records->sole('record_type_key', $note->key)->value);
        $this->assertFalse($record->makeValidationFor($partner, $income));
        $this->assertFalse($record->makeValidationFor($applicant, $note));

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $outcomes = $preview->collect('members')->sole('slot', 'applicant')['outcomes'];
        $this->assertEquals(250, collect($outcomes)->sole('fund_id', $fund->id)['total_amount']);
        $this->assertSame('42000', $fund->getTrustedRecordOfType($applicant, $income->key)->value);

        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $this
            ->apiUpdateFundRequestRecordRequest($record, ['value' => '30001'], $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->assertSame('0', $record->refresh()->value);
        $bsn = $request->records->sole('record_type_key', 'household_partner_bsn');

        $this
            ->apiUpdateFundRequestRecordRequest($bsn, ['value' => (int) $bsns['partner']], $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->apiUpdateFundRequestRecordRequest($record, ['value' => 30000], $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $outcomes = $preview->collect('members')->sole('slot', 'applicant')['outcomes'];
        $this->assertEquals(225, collect($outcomes)->sole('fund_id', $fund->id)['total_amount']);
        $approval['preview_version'] = $preview->json('preview_version');

        $record->fund_criterion->update(['value' => '29999']);

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$record->id.value");

        $this->assertTrue($request->refresh()->isPending());
        $record->fund_criterion->update(['value' => '30000']);
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $this->assertTrue($request->refresh()->isApproved());
        $this->assertSame('30000', $record->refresh()->value);

        $trusted = Record::where('fund_request_id', $request->id)->get();
        $saved = $trusted->sole('record_type_id', $income->id);
        $validation = $saved->validations_approved()->sole();
        $this->assertSame($applicant->address, $saved->identity_address);
        $this->assertSame('30000', $saved->value);
        $this->assertSame($validator->identity_address, $validation->identity_address);
        $this->assertSame($sponsor->id, $validation->organization_id);
        $this->assertSame('15000', $fund->getTrustedRecordOfType($partner, $income->key)->value);
        $this->assertFalse($trusted->contains('record_type_id', $note->id));

        $amounts = ['applicant' => 225, 'partner' => 200, 'child_1' => 100, 'child_2' => 335];
        $this->assertCount(4, $request->members);

        foreach ($request->members as $member) {
            $this->assertFalse($member->profile->currentRecordsByType()->has($income->id));
            $this->assertEquals($amounts[$member->slot], $member->vouchers->sole()->amount);
            $this->assertCount(1, $member->voucher_passes);
        }
    }

    /**
     * Require an attachment only when the applicant's income activates the additional question.
     *
     * @throws Throwable
     * @return void
     */
    public function testConditionalApplicantQuestionRequiresAnAttachment(): void
    {
        ['adult' => $fund, 'sponsor' => $sponsor, 'applicant' => $applicant] = $this->makeHouseholdFixture();
        $income = $this->makeRecordTypeForKey(
            $sponsor,
            'income_level',
            RecordType::TYPE_NUMBER,
            RecordType::CONTROL_TYPE_NUMBER,
        );

        $details = $this->makeRecordTypeForKey(
            $sponsor,
            'income_details',
            RecordType::TYPE_STRING,
            RecordType::CONTROL_TYPE_TEXT,
        );

        $fund->criteria()->create($this->makeCriterion($income->key, '30000', '<='));
        $question = $fund->criteria()->create([
            ...$this->makeCriterion($details->key, '', '*'),
            'show_attachment' => true,
        ]);

        $question->fund_criterion_rules()->forceCreate([
            'record_type_key' => $income->key,
            'operator' => '>',
            'value' => '0',
        ]);

        $fund->refresh();
        $answers = [...$this->householdAnswers(), $income->key => 25000];
        $index = count($answers);
        $this
            ->postHouseholdAnswers($fund, $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $answers[$details->key] = 'Salary';
        $this
            ->postHouseholdAnswers($fund, $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$index.files");

        $upload = $this->apiUploadFileRequest($applicant, [
            'file' => UploadedFile::fake()->image('income.jpg'),
            'type' => 'fund_request_record_proof',
        ]);

        $files = [$details->key => $upload->assertSuccessful()->json('data.uid')];
        $this
            ->postHouseholdAnswers($fund, $applicant, [...$answers, $income->key => 0], $files)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $response = $this->postHouseholdAnswers($fund, $applicant, $answers, $files)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $record = $request->records->sole('record_type_key', $details->key);
        $this->assertSame($files[$details->key], $record->files->sole()->uid);
    }

    /**
     * Require a file for a checked Nee answer and reject a correction that needs another attachment.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdCheckboxAttachmentsFollowTheConfiguredValueOnSubmissionAndCorrection(): void
    {
        [
            'adult' => $fund,
            'sponsor' => $sponsor,
            'applicant' => $applicant,
            'validator' => $validator,
        ] = $this->makeHouseholdFixture();

        $required = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_BOOL, RecordType::CONTROL_TYPE_CHECKBOX);
        $optional = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_BOOL, RecordType::CONTROL_TYPE_CHECKBOX);

        $fund->criteria()->create([...$this->makeCriterion($required->key, 'Nee', '='), 'show_attachment' => true]);
        $fund->criteria()->create([
            ...$this->makeCriterion($optional->key, 'Ja', '='),
            'optional' => true,
            'show_attachment' => true,
        ]);

        $answers = [...$this->householdAnswers(), $required->key => 'Nee', $optional->key => null];
        $index = array_search($required->key, array_keys($answers), true);

        $this
            ->postHouseholdAnswers($fund->refresh(), $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$index.files");

        $upload = $this->apiUploadFileRequest($applicant, [
            'file' => UploadedFile::fake()->image('document.jpg'),
            'type' => 'fund_request_record_proof',
        ]);

        $files = [$required->key => $upload->assertSuccessful()->json('data.uid')];
        $response = $this->postHouseholdAnswers($fund, $applicant, $answers, $files)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();

        $record = $request->records->sole('record_type_key', $optional->key);

        $this
            ->apiUpdateFundRequestRecordRequest($record, ['value' => 'Ja'], $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->assertSame('', $record->refresh()->value);
        $this->assertEmpty($record->historyLogs());

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $this->assertTrue($request->refresh()->isApproved());
    }

    /**
     * Reject reserved names and BSN presets even when the sponsor can use the underlying record type.
     *
     * @throws Throwable
     * @return void
     */
    public function testAdditionalApplicantQuestionsCannotUseReservedFields(): void
    {
        ['adult' => $fund, 'applicant' => $applicant, 'sponsor' => $sponsor] = $this->makeHouseholdFixture();
        $answers = $this->householdAnswers();

        foreach (['household_child_3_bsn', 'household_extra', 'mailing_extra', 'partner_bsn', 'extra_bsn'] as $key) {
            $type = $this->makeRecordTypeForKey($sponsor, $key, RecordType::TYPE_STRING, RecordType::CONTROL_TYPE_TEXT);

            if ($key === 'extra_bsn') {
                $type->update(['validation_key' => RecordValidationKey::BSN]);
            }

            $criterion = $fund->criteria()->create($this->makeCriterion($key, '', '*'));
            $this
                ->postHouseholdAnswers($fund, $applicant, $answers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('criteria');

            $criterion->delete();
        }

        $this->assertFalse($fund->fund_requests()->exists());
    }

    /**
     * Reject questions that depend on each other, then accept the same answers once the cycle is removed.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdRejectsCircularDependenciesButAllowsQuestionsToDependOnLaterAnswers(): void
    {
        ['adult' => $fund, 'applicant' => $applicant, 'sponsor' => $sponsor] = $this->makeHouseholdFixture();

        $income = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $hours = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);

        $incomeQuestion = $fund->criteria()->create($this->makeCriterion($income->key, '', '*'));
        $hoursQuestion = $fund->criteria()->create($this->makeCriterion($hours->key, '', '*'));

        $incomeQuestion
            ->fund_criterion_rules()
            ->forceCreate([
                'record_type_key' => $hours->key,
                'operator' => '>',
                'value' => '0',
            ]);

        $cycle = $hoursQuestion
            ->fund_criterion_rules()
            ->forceCreate([
                'record_type_key' => $income->key,
                'operator' => '>',
                'value' => '0',
            ]);

        $answers = [...$this->householdAnswers(), $income->key => '9000', $hours->key => '10'];

        $this
            ->postHouseholdAnswers($fund->refresh(), $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('criteria');

        $this->assertFalse($fund->fund_requests()->exists());

        $cycle->delete();

        $this->postHouseholdAnswers($fund->refresh(), $applicant, $answers)->assertSuccessful();
    }

    /**
     * Reject hidden answers, duplicate BSNs and required attachments that belong to another applicant or record.
     *
     * @throws Throwable
     * @return void
     */
    public function testRequiresOnlyActiveHouseholdAnswersAndTheirAttachments(): void
    {
        $attached = 'household_partner_street';

        ['adult' => $fund, 'applicant' => $applicant, 'bsns' => $bsns] = $this->makeHouseholdFixture([$attached]);

        $alone = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $single = $this->householdAnswers();
        $hidden = [...$single, 'household_partner_bsn' => $bsns['partner']];

        $this
            ->postHouseholdAnswers($fund, $alone, $hidden)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->makeValidatedIdentityRecordForFund($applicant, $fund, 'birth_date', '1985-05-10');
        $this->assertNotNull($fund->getTrustedRecordOfType($applicant, 'birth_date'));

        $upload = $this->apiUploadFileRequest($applicant, [
            'file' => UploadedFile::fake()->image('address.jpg'),
            'type' => 'fund_request_record_proof',
        ]);

        $file = File::findByUid($upload->assertSuccessful()->json('data.uid'));
        $files = [$attached => $file->uid];
        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $indices = array_flip(array_keys($answers));
        $required = [
            'birth_date', 'initials', 'household_partner_initials', 'household_child_1_initials',
            $attached, 'mailing_postal_code', 'household_partner_bsn', 'household_child_2_bsn',
        ];

        foreach ($required as $key) {
            $this
                ->postHouseholdAnswers($fund, $applicant, Arr::except($answers, $key), $files)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('records');
        }

        $this
            ->postHouseholdAnswers($fund, $applicant, $answers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$indices[$attached].files");

        foreach ([
            ['household_partner_bsn', 'not-a-bsn'],
            ['household_partner_bsn', '000000000'],
            ['municipality_code', 2020],
            ['household_child_1_bsn', substr($bsns['child_1'], 1)],
            ['household_partner_bsn', $bsns['applicant']],
            ['household_child_2_bsn', $bsns['child_1']],
        ] as [$key, $value]) {
            $this
                ->postHouseholdAnswers($fund, $applicant, [...$answers, $key => $value], $files)
                ->assertUnprocessable()
                ->assertJsonValidationErrors("records.$indices[$key].value");
        }

        $partnerStep = Arr::where($answers, fn ($value, $key) => str_starts_with($key, 'household_partner_'));
        $stepIndex = array_search($attached, array_keys($partnerStep), true);

        $this
            ->postHouseholdAnswers($fund, $applicant, $partnerStep, validate: true)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$stepIndex.files");

        $this->postHouseholdAnswers($fund, $applicant, $partnerStep, $files, validate: true)->assertSuccessful();
        $this->assertFalse($fund->fund_requests()->exists());
        $this->assertNull($file->refresh()->fileable_id);
        $this->assertNull($file->fileable_type);

        $this
            ->postHouseholdAnswers($fund, $alone, $answers, $files)
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$indices[$attached].files");

        $this->assertNull($file->refresh()->fileable_id);
        $this->assertSame($applicant->address, $file->identity_address);

        $used = $this->apiUploadFileRequest($applicant, [
            'file' => UploadedFile::fake()->image('previous.jpg'),
            'type' => 'fund_request_record_proof',
        ]);

        $previous = File::findByUid($used->assertSuccessful()->json('data.uid'));
        $ordinary = $this->makeTestFund($fund->organization);
        $answer = $this->makeRequestCriterionValue($ordinary, 'children_nth', '5');
        $original = $ordinary->makeFundRequest($applicant, [$answer])->records()->sole();
        $original->appendFilesByUid($previous->uid);

        $this
            ->postHouseholdAnswers($fund, $applicant, $answers, [$attached => $previous->uid])
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$indices[$attached].files");

        $this->assertTrue($previous->refresh()->fileable->is($original));
        $this->assertSame($applicant->address, $previous->identity_address);
        $this->assertFalse($fund->fund_requests()->exists());

        $response = $this->postHouseholdAnswers($fund, $applicant, $answers, $files)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->assertEqualsCanonicalizing(array_keys($bsns), $request->members->pluck('slot')->all());
        $this->assertSame('', $request->records->sole('record_type_key', 'family_name_prefix')->value);
        $this->assertSame('', $request->records->sole('record_type_key', 'mailing_house_letter')->value);
        $this->assertSame($bsns['child_1'], $request->records->sole('record_type_key', 'household_child_1_bsn')->value);
        $this->assertTrue($file->refresh()->fileable->is($request->records->sole('record_type_key', $attached)));
        $this->assertSame($applicant->address, $file->identity_address);

        $response = $this->postHouseholdAnswers($fund, $alone, $single)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->assertSame('applicant', $request->members->sole()->slot);
        $this->assertEqualsCanonicalizing(array_keys($single), $request->records->pluck('record_type_key')->all());
    }

    /**
     * A partner can apply after the first request is disregarded, but a pending application blocks restoration.
     *
     * @throws Throwable
     * @return void
     */
    public function testPartnerClaimsBlockCompetingApplicationsAndAreRecheckedOnRestore(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $partner = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $other = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $alone = $this->householdAnswers();
        $couple = $this->householdAnswers(['partner' => $partner->bsn]);

        $response = $this->postHouseholdAnswers($fund, $applicant, $couple)->assertSuccessful();
        $first = FundRequest::findOrFail($response->json('data.id'));

        $this->postHouseholdAnswers($fund, $partner, $alone)->assertForbidden();

        $this
            ->postHouseholdAnswers($fund, $other, $couple)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->apiFundRequestAssignRequest($first, $validator)->assertOk();
        $this->apiFundRequestResignRequest($first, $validator)->assertOk();
        $this->assertNull($first->refresh()->employee_id);
        $this->postHouseholdAnswers($fund, $partner, $alone)->assertForbidden();
        $this->assertSame(1, $fund->fund_requests()->count());

        $this->apiFundRequestAssignRequest($first, $validator)->assertOk();
        $this->apiFundRequestDisregardRequest($first, ['notify' => false], $validator)->assertOk();
        $response = $this->postHouseholdAnswers($fund, $partner, $alone)->assertSuccessful();
        $second = FundRequest::findOrFail($response->json('data.id'));

        $this
            ->apiFundRequestDisregardUndoRequest($first, $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->assertTrue($first->refresh()->isDisregarded());
        $this->assertTrue($second->refresh()->isPending());
        $this->apiFundRequestAssignRequest($second, $validator)->assertOk();
        $this->apiFundRequestDeclineRequest($second, [], $validator)->assertOk();
        $this->apiFundRequestDisregardUndoRequest($first, $validator)->assertOk();
        $this->assertTrue($first->refresh()->isPending());
        $this->postHouseholdAnswers($fund, $partner, $alone)->assertForbidden();

        $review = $this->apiFundRequestHouseholdPreviewRequest($first, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($first, $validator, [
                'preview_version' => $review->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $this->assertTrue($first->refresh()->isApproved());
        $this->assertSame($partner->id, $first->members->sole('slot', 'partner')->profile->identity_id);
        $this->postHouseholdAnswers($fund, $partner, $alone)->assertForbidden();
        $this->assertSame(2, $fund->fund_requests()->count());

        $this->travelTo($fund->end_date->copy()->addDays(2));

        $next = $this->makeTestFund($sponsor, fundConfigsData: [
            'allow_fund_request_household_profiles' => true,
            'reference_date' => '2028-01-01',
            'partner_deny' => false,
        ]);

        $this->makeHouseholdCriteria($next);
        $this->assertTrue($next->start_date->gt($fund->end_date));
        $partner->setBsnRecord($bsns['partner']);
        $this->postHouseholdAnswers($next, $partner, $alone)->assertSuccessful();
        $this->assertSame($partner->id, $next->fund_requests()->sole()->identity_id);
    }

    /**
     * A second household can list the same child, but neither request can be approved while they conflict.
     * The child's BSN cannot be used for an applicant or partner in another household.
     *
     * @throws Throwable
     * @return void
     */
    public function testCompetingChildClaimsBlockReviewUntilOneRequestIsDeclined(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $other = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $answers = $this->householdAnswers(['child_1' => $bsns['child_1']]);
        $response = $this->postHouseholdAnswers($fund, $applicant, $answers)->assertSuccessful();
        $first = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($first, $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($first, $validator)->assertOk();

        $this
            ->postHouseholdAnswers($fund, $other, $this->householdAnswers(['partner' => $bsns['child_1']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $response = $this->postHouseholdAnswers($fund, $other, $answers)->assertSuccessful();
        $second = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($second, $validator)->assertOk();

        foreach ([$first, $second] as $request) {
            $this
                ->apiFundRequestHouseholdPreviewRequest($request, $validator)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('records');
        }

        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $this
            ->apiFundRequestHouseholdApproveRequest($first, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->assertTrue($first->refresh()->isPending());
        $this->assertTrue($second->refresh()->isPending());
        $this->assertNull(Identity::findByBsn($bsns['child_1']));
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse(Voucher::whereIn('fund_id', [$fund->id, $youth->id])->exists());

        $this->apiFundRequestDeclineRequest($second, [], $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($first, $validator)->assertOk();
        $approval['preview_version'] = $preview->json('preview_version');
        $this->apiFundRequestHouseholdApproveRequest($first, $validator, $approval)->assertOk();

        $child = $first->members()->where('slot', 'child_1')->sole();
        $voucher = $child->vouchers()->sole();
        $pass = $child->voucher_passes()->sole();
        $this->assertSame($bsns['child_1'], $child->profile->identity->bsn);
        $this->assertSame($youth->id, $voucher->fund_id);
        $this->assertSame($applicant->id, $pass->target_identity_id);

        $identity = $child->profile->identity;
        $identity->addEmail($this->makeUniqueEmail(), verified: true, primary: true);
        $this->postHouseholdAnswers($fund, $identity, $this->householdAnswers())->assertForbidden();

        $later = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $response = $this->postHouseholdAnswers($fund, $later, $answers)->assertSuccessful();
        $third = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($third, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdPreviewRequest($third, $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this
            ->apiFundRequestHouseholdApproveRequest($third, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->assertTrue($third->refresh()->isPending());
        $this->assertTrue($first->refresh()->isApproved());
        $this->assertSame($voucher->id, $youth->vouchers()->sole()->id);
        $this->assertTrue($voucher->refresh()->isActivated());
        $this->assertSame($applicant->id, $pass->refresh()->target_identity_id);
        $this->assertSame(VoucherPass::STATE_ACTIVE, $pass->state);
        $this->assertSame(2, $sponsor->voucher_passes()->count());
    }

    /**
     * Release the original BSN and require a new preview before issuing a voucher and pass to the new partner.
     *
     * @throws Throwable
     * @return void
     */
    public function testCorrectingPartnerBsnReplacesTheClaimAndInvalidatesReview(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $original = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $claimed = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $corrected = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn(leadingZero: true));
        $alone = $this->householdAnswers();
        $couple = $this->householdAnswers(['partner' => $original->bsn]);
        $this->postHouseholdAnswers($fund, $claimed, $alone)->assertSuccessful();

        $response = $this->postHouseholdAnswers($fund, $applicant, $couple)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $record = $request->records->sole('record_type_key', 'household_partner_bsn');

        $invalidChanges = [
            [$applicant->bsn, "records.$record->id.value"],
            [$claimed->bsn, 'records'],
            [substr($corrected->bsn, 1), 'value'],
        ];

        foreach ($invalidChanges as [$bsn, $key]) {
            $this
                ->apiUpdateFundRequestRecordRequest($record, ['value' => $bsn], $validator)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($key);

            $this->assertSame($original->bsn, $record->refresh()->value);
            $this->assertEmpty($record->historyLogs());
            $this->postHouseholdAnswers($fund, $original, $alone)->assertForbidden();
        }

        $this->apiUpdateFundRequestRecordRequest($record, ['value' => $corrected->bsn], $validator)->assertOk();
        $this->assertSame($corrected->bsn, $record->refresh()->value);
        $this->assertCount(1, $record->historyLogs());
        $this->postHouseholdAnswers($fund, $original, $alone)->assertSuccessful();
        $this->postHouseholdAnswers($fund, $corrected, $alone)->assertForbidden();

        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($fund->vouchers()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());

        $fresh = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $this->assertNotSame($approval['preview_version'], $fresh->json('preview_version'));
        $approval['preview_version'] = $fresh->json('preview_version');
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();

        $owners = [$applicant->id, $corrected->id];
        $this->assertEqualsCanonicalizing($owners, $sponsor->profiles()->pluck('identity_id')->all());
        $this->assertEqualsCanonicalizing($owners, $fund->vouchers()->pluck('identity_id')->all());
        $this->assertEqualsCanonicalizing($owners, $sponsor->voucher_passes()->pluck('owner_identity_id')->all());

        $partner = $request->members()->where('slot', 'partner')->sole();
        $this->assertSame($corrected->id, $partner->profile->identity_id);
        $this->assertSame($corrected->id, $partner->vouchers()->sole()->identity_id);
        $this->assertSame($corrected->id, $partner->voucher_passes()->sole()->owner_identity_id);
    }

    /**
     * Check both adults at submission and reject approval if the partner receives a voucher after preview.
     *
     * @throws Throwable
     * @return void
     */
    public function testActiveAdultFundVouchersBlockHouseholdSubmissionAndApproval(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $partner = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $answers = $this->householdAnswers(['partner' => $partner->bsn]);
        $holder = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $voucher = $this->makeTestVoucher($fund, $holder, amount: 100);
        $this->assertNull($voucher->fund_request_id);
        $this->postHouseholdAnswers($fund, $holder, $this->householdAnswers())->assertForbidden();

        $this
            ->postHouseholdAnswers($fund, $applicant, $this->householdAnswers(['partner' => $holder->bsn]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->assertFalse($fund->fund_requests()->exists());
        $this->makeTestVoucher($fund, $partner, ['expire_at' => today()->subDay()], 50);
        $this->makeTestVoucher($this->makeTestFund($sponsor), $applicant, amount: 75);

        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this->makeTestVoucher($fund, $partner, amount: 80);
        $fundIds = $sponsor->funds()->pluck('id');
        $vouchers = Voucher::whereIn('fund_id', $fundIds)->orderBy('id')->get()->toArray();
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $this->assertTrue($request->refresh()->isPending());
        $this->assertSame($validator->id, $request->employee_id);
        $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertSame($vouchers, Voucher::whereIn('fund_id', $fundIds)->orderBy('id')->get()->toArray());
    }

    /**
     * Reject edits that require missing partner, child or address records without changing claims or edit history.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdCorrectionsCannotActivateUnsubmittedQuestions(): void
    {
        [
            'adult' => $fund,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $answers = $this->householdAnswers(['child_1' => $bsns['child_1']]);
        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $records = $request->records->keyBy('record_type_key');
        $claims = $request->members->pluck('subject_ref', 'slot')->sortKeys()->all();

        $changes = [
            'household_has_partner' => 'Ja',
            'household_children_count' => '2',
            'has_different_mailing_address' => 'Ja',
        ];

        foreach ($changes as $key => $value) {
            $record = $records[$key];

            $this
                ->apiUpdateFundRequestRecordRequest($record, compact('value'), $validator)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['value' => trans('validation.fund_request.household_missing_answers')]);

            $this->assertSame($answers[$key], $record->refresh()->value);
            $this->assertEmpty($record->historyLogs());
            $this->assertSame($claims, $request->members()->pluck('subject_ref', 'slot')->sortKeys()->all());
        }
    }

    /**
     * Allow members to be removed and restored, then issue vouchers and passes only to those still included.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdCorrectionsUpdateMembershipAndExcludeInactiveAnswers(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $partner = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $adult->update(['default_validator_employee_id' => $validator->id]);
        $answers = $this->householdAnswers($bsns, separatePartner: true);
        $response = $this->postHouseholdAnswers($adult, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->assertSame($validator->id, $request->employee_id);
        $this->assertTrue($request->isPending());
        $this->assertSame(1, $request->logs()->where('event', FundRequest::EVENT_ASSIGNED)->count());
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $records = $request->records->keyBy('record_type_key');
        $claims = $request->members->pluck('subject_ref', 'slot');
        $this->assertCount(4, $claims);

        $this->postHouseholdAnswers($adult, $partner, $this->householdAnswers())->assertForbidden();

        $hasPartner = $records['household_has_partner'];
        $childrenCount = $records['household_children_count'];
        $partnerAddress = $records['household_partner_has_different_address'];

        $this->apiUpdateFundRequestRecordRequest($partnerAddress, ['value' => 'Nee'], $validator)->assertOk();
        $this->apiUpdateFundRequestRecordRequest($partnerAddress, ['value' => 'Ja'], $validator)->assertOk();
        $this->apiUpdateFundRequestRecordRequest($hasPartner, ['value' => 'Nee'], $validator)->assertOk();
        $this->apiUpdateFundRequestRecordRequest($childrenCount, ['value' => '1'], $validator)->assertOk();

        $remaining = $claims
            ->only([
                'applicant', 'child_1',
            ])
            ->sortKeys()
            ->all();

        $this->assertSame($remaining, $request->members()->pluck('subject_ref', 'slot')->sortKeys()->all());

        $this->apiUpdateFundRequestRecordRequest($hasPartner, ['value' => 'Ja'], $validator)->assertOk();
        $this->apiUpdateFundRequestRecordRequest($childrenCount, ['value' => '2'], $validator)->assertOk();

        $this->assertSame(
            $claims->sortKeys()->all(),
            $request->members()->pluck('subject_ref', 'slot')->sortKeys()->all(),
        );

        $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this->apiUpdateFundRequestRecordRequest($hasPartner, ['value' => 'Nee'], $validator)->assertOk();
        $this->apiUpdateFundRequestRecordRequest($childrenCount, ['value' => '1'], $validator)->assertOk();
        $this->postHouseholdAnswers($adult, $partner, $this->householdAnswers())->assertSuccessful();

        $this
            ->apiUpdateFundRequestRecordRequest($hasPartner, ['value' => 'Ja'], $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records');

        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => true];

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $fresh = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $this->assertSame(array_keys($remaining), $fresh->collect('members')->pluck('slot')->all());
        $approval['preview_version'] = $fresh->json('preview_version');

        $address = $records['household_child_1_has_different_address'];

        $this
            ->apiUpdateFundRequestRecordRequest($address, ['value' => 'Ja'], $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        $this->assertSame('Nee', $address->refresh()->value);
        $this->assertEmpty($address->historyLogs());
        $this->assertSame($remaining, $request->members()->pluck('subject_ref', 'slot')->sortKeys()->all());
        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
        $this->assertFalse(Voucher::whereIn('fund_id', [$adult->id, $youth->id])->exists());

        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $this->assertTrue($request->refresh()->isApproved());
        $this->assertNull(Identity::findByBsn($bsns['child_2']));
        $this->assertSame(array_keys($remaining), $request->members->pluck('slot')->sort()->values()->all());
        $this->assertSame(2, $sponsor->profiles()->count());
        $this->assertSame(2, $sponsor->voucher_passes()->count());
        $this->assertSame(2, Voucher::whereIn('fund_id', [$adult->id, $youth->id])->count());

        foreach (['applicant' => [$adult, 200], 'child_1' => [$youth, 100]] as $slot => [$fund, $amount]) {
            $member = $request->members->sole('slot', $slot);
            $identity = $member->profile->identity;
            $voucher = $member->vouchers->sole();
            $pass = $member->voucher_passes->sole();
            $outcome = collect($member->outcomes['funds'])->sole('status', 'created');
            $this->assertSame($fund->id, $outcome['fund_id']);
            $this->assertEquals($amount, $outcome['amount']);
            $this->assertSame($bsns[$slot], $identity->bsn);
            $this->assertSame($identity->id, $voucher->identity_id);
            $this->assertSame($fund->id, $voucher->fund_id);
            $this->assertEquals($amount, $voucher->amount);
            $this->assertSame($identity->id, $pass->owner_identity_id);
            $this->assertSame($applicant->id, $pass->target_identity_id);
        }

        $owners = $request->members->map(fn ($member) => $member->profile->identity->address);
        $validated = Record::where('fund_request_id', $request->id)->distinct()->pluck('identity_address');
        $this->assertEqualsCanonicalizing($owners->all(), $validated->all());
    }

    /**
     * Block both approval routes and keep the applicant's claim after the fund disables household applications.
     *
     * @throws Throwable
     * @return void
     */
    public function testPendingHouseholdRequestKeepsItsModeWhenTheFormIsDisabled(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $fund,
            'applicant' => $applicant,
            'validator' => $validator,
        ] = $this->makeHouseholdFixture();

        $answers = $this->householdAnswers();
        $fund->update(['start_date' => today()->addDay()]);
        $this->postHouseholdAnswers($fund, $applicant, $answers)->assertForbidden();
        $fund->update(['start_date' => today()]);

        $initials = $fund->criteria->sole('record_type_key', 'initials');
        $initials->update(['optional' => true]);
        $this->postHouseholdAnswers($fund, $applicant, $answers)->assertUnprocessable();
        $this->assertFalse($fund->fund_requests()->exists());
        $initials->update(['optional' => false]);

        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $claim = $request->members()->sole()->subject_ref;
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();
        $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertUnprocessable();
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertUnprocessable();
        $this->apiFundRequestApproveRequest($request, $validator)->assertForbidden();
        $this->assertTrue($request->refresh()->is_household);
        $this->assertTrue($request->isPending());
        $this->assertSame($claim, $request->members()->sole()->subject_ref);
        $this->assertFalse($fund->vouchers()->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
    }
}
