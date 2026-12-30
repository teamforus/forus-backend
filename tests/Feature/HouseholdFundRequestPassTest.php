<?php

namespace Tests\Feature;

use App\Models\FundRequestRecord;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\RecordType;
use App\Modules\DCP\Enums\DCPOrderState;
use App\Modules\RequesterImport\Models\RequesterImportRow;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Traits\MakesTestDCPOrders;
use Tests\Traits\MakesTestHouseholdApplications;
use Throwable;

class HouseholdFundRequestPassTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestDCPOrders;
    use MakesTestHouseholdApplications;

    /**
     * Issue both pass types to the applicant, including the one linked only to a zero-value voucher.
     *
     * @throws Throwable
     * @return void
     */
    public function testFundsWithSharedPassTypesIssueOnePassPerType(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'adultType' => $adultType,
            'validator' => $validator,
            'applicant' => $applicant,
        ] = $this->makeHouseholdFixture();

        $extra = $this->makeTestFund($sponsor);
        $this->makeFundCriteria($extra, [$this->makeCriterion('given_name', '', '*')]);
        $extra->fund_formulas()->sole()->update(['amount' => 0]);
        $adultType->funds()->attach($extra->id, ['auto_allocate' => true]);
        $second = $this->makeVoucherPassType($sponsor, 'Extra', [$extra->id]);
        $second->funds()->updateExistingPivot($extra->id, ['auto_allocate' => true]);
        $this->makeVoucherPassType($sponsor, 'Coverage', [$adult->id]);

        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $this->householdAnswers());
        $sponsor->forceFill(['allow_voucher_passes' => false])->save();

        $this
            ->apiFundRequestHouseholdPreviewRequest($request, $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fund');

        $sponsor->forceFill(['allow_voucher_passes' => true])->save();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $preview->assertJsonPath('pass_count', 2);
        $this->assertSame([$adultType->name, $second->name], $preview->json('members.0.passes'));
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];
        $second->funds()->updateExistingPivot($extra->id, ['auto_allocate' => false]);

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse($adult->vouchers()->exists());
        $this->assertFalse($extra->vouchers()->exists());

        $second->funds()->updateExistingPivot($extra->id, ['auto_allocate' => true]);
        $fresh = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $approval['preview_version'] = $fresh->json('preview_version');
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();

        $member = $request->members()->sole();
        $this->assertEquals(0, $member->vouchers->sole('fund_id', $extra->id)->amount);
        $this->assertEquals(200, $member->vouchers->sole('fund_id', $adult->id)->amount);

        $passes = $sponsor->voucher_passes()->get();
        $this->assertEqualsCanonicalizing([$adultType->id, $second->id], $passes->pluck('voucher_pass_type_id')->all());
        $this->assertCount(2, $passes->pluck('code')->unique());
        $this->enableHouseholdPrinting($sponsor);

        $this
            ->apiGetVoucherPassDCPIdsRequest($sponsor, $sponsor->identity)
            ->assertOk()
            ->assertExactJson(['data' => []]);

        foreach ($passes as $pass) {
            $this->assertNotEmpty($pass->code);
            $this->assertSame($member->id, $pass->fund_request_member_id);
            $this->assertSame($applicant->id, $pass->owner_identity_id);
            $this->assertSame($applicant->id, $pass->target_identity_id);
            $this->assertSame(VoucherPass::STATE_ACTIVE, $pass->state);
            $this->assertFalse($pass->print_requested);
        }
    }

    /**
     * Keep the submitted sponsor code for every profile, award and printed pass, even at a separate address.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdKeepsTheSponsorMunicipalityCodeFromSubmissionThroughPrinting(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture(municipalityCode: '0268');

        $this->enableHouseholdPrinting($sponsor);

        $type = RecordType::where('key', 'municipality_code')->sole();

        $type->update([
            'type' => RecordType::TYPE_STRING,
            'control_type' => RecordType::CONTROL_TYPE_TEXT,
            'profile_records' => true,
        ]);

        $youth->criteria()->create($this->makeCriterion('municipality_code', '0268', '='));

        $answers = $this->householdAnswers($bsns, separatePartner: true);
        unset($answers['municipality_code'], $answers['household_partner_municipality_code']);

        $this
            ->postHouseholdAnswers($adult, $applicant, [...$answers, 'municipality_code' => '2021'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records.' . count($answers) . '.fund_criterion_id');

        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $record = $request->records->sole('source', FundRequestRecord::SOURCE_SPONSOR);

        $this->assertNull($record->fund_criterion_id);
        $this->assertSame('municipality_code', $record->record_type_key);
        $this->assertSame('0268', $record->value);

        $this
            ->apiGetWebshopFundRequestDetail($request, $applicant)
            ->assertOk()
            ->assertJsonMissing(['record_type_key' => 'municipality_code']);

        $this->apiGetWebshopFundRequestRecord($record, $applicant)->assertForbidden();
        $this->apiUpdateFundRequestRecordRequest($record, ['value' => '2021'], $validator)->assertForbidden();

        $sponsor->forceFill(['municipality_code' => null])->save();
        $street = $request->records->sole('record_type_key', 'household_partner_street');
        $this->apiUpdateFundRequestRecordRequest($street, ['value' => 'Parklaan'], $validator)->assertOk();

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        foreach ($preview->json('members') as $person) {
            $change = collect($person['profile']['records'])->sole('record_type_key', 'municipality_code');
            $this->assertSame('0268', $change['application_value']);
        }

        $sponsor->forceFill(['municipality_code' => '2021'])->save();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => true,
            ])
            ->assertOk();

        $members = $request->members()->with(['profile.identity', 'vouchers', 'voucher_passes'])->get();
        $this->assertCount(4, $members);

        foreach ($members as $member) {
            $fund = str_starts_with($member->slot, 'child_') ? $youth : $adult;
            $profile = $member->profile;
            $code = $profile->currentRecordsByType()->get($type->id);

            $this->assertSame('0268', $code->value);
            $this->assertSame($record->id, $code->origin_id);
            $this->assertSame('0268', $fund->getTrustedRecordOfType($profile->identity, 'municipality_code')->value);
            $this->assertSame($fund->id, $member->vouchers->sole()->fund_id);

            $order = $this->prepareDCPOrder($member->voucher_passes->sole());
            $this->assertSame('0268', $order->order_rows[0]['tagIds'][0]['printedCityCode']);
        }

        Http::assertNothingSent();
    }

    /**
     * Use each owner's details for printing and the applicant's mailing or home address for delivery.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdPassDraftsUseOwnerDetailsAndApplicantDelivery(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $this->enableHouseholdPrinting($sponsor);
        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $answers['given_name'] = 'A';
        $answers['mailing_street'] = 'Plein 1944';
        $answers['mailing_city'] = "'s-Hertogenbosch";
        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => true,
            ])
            ->assertOk();

        $this->assertFalse(RequesterImportRow::where('organization_id', $sponsor->id)->exists());

        $passes = $sponsor->voucher_passes()->orderBy('id')->get();
        $this->assertCount(4, $passes);
        $this->assertFalse($sponsor->voucher_passes()->has('dcp_orders')->exists());

        $this
            ->apiGetVoucherPassDCPIdsRequest($sponsor, $sponsor->identity)
            ->assertOk()
            ->assertExactJson(['data' => $passes->modelKeys()]);

        $data = ['pass_ids' => $passes->modelKeys()];

        $results = $this
            ->apiPrepareVoucherPassDCPRequest($sponsor, $data, $sponsor->identity, preview: true)
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->collect('data');

        foreach ($passes as $pass) {
            $this->assertSame('would_create', $results->sole('id', $pass->id)['status']);
            $this->assertFalse($pass->dcp_orders()->exists());
        }

        $results = $this
            ->apiPrepareVoucherPassDCPRequest($sponsor, $data, $sponsor->identity)
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->collect('data');

        $people = $this->householdDetails()['people'];

        foreach ($request->members as $member) {
            $pass = $member->voucher_passes()->sole();
            $order = $pass->dcp_orders()->sole();
            $card = $order->order_rows[0]['tagIds'][0];
            $person = $people[$member->slot];
            $this->assertSame('created', $results->sole('id', $pass->id)['status']);
            $this->assertSame(DCPOrderState::DRAFT, $order->state);
            $this->assertSame($bsns[$member->slot], $pass->owner_identity->bsn);
            $this->assertSame($applicant->id, $pass->target_identity_id);
            $this->assertSame($person['initials'], $card['printedFirstName']);
            $this->assertSame($person['family_name'], $card['printedLastName']);
            $this->assertSame(Carbon::parse($person['birth_date'])->format('d-m-Y'), $card['printedDateOfBirth']);
            $this->assertSame($member->slot === 'partner' ? '2021' : '2020', $card['printedCityCode']);
            $this->assertSame($pass->code, $card['printedCardNumber']);
            $this->assertSame('A', $order->delivery_first_name);
            $this->assertSame('Jansen', $order->delivery_last_name);
            $this->assertSame('Plein 1944 56', $order->delivery_address1);
            $this->assertSame('6512AB', $order->delivery_postal_code);
            $this->assertSame("'S-HERTOGENBOSCH", $order->delivery_city);
        }

        $child = $request->members->sole('slot', 'child_1');
        $headers = $this->makeWebshopHeaders($applicant, $adult);

        $this
            ->apiGetWebshopPassVouchersRequest($child->voucher_passes->sole(), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $child->vouchers->sole()->id);

        $single = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $home = $this->submitAndAssignHousehold($adult, $single, $validator, $this->householdAnswers());
        $review = $this->apiFundRequestHouseholdPreviewRequest($home, $validator)->assertOk();
        $review->assertJsonPath('delivery.address', 'Markt 12');

        $this
            ->apiFundRequestHouseholdApproveRequest($home, $validator, [
                'preview_version' => $review->json('preview_version'),
                'print_requested' => true,
            ])
            ->assertOk();

        $order = $this->prepareDCPOrder($home->members()->sole()->voucher_passes()->sole());
        $this->assertSame(DCPOrderState::DRAFT, $order->state);
        $this->assertSame('Markt 12', $order->delivery_address1);
        $this->assertSame('6811CG', $order->delivery_postal_code);
        $this->assertSame('ARNHEM', $order->delivery_city);
        Http::assertNothingSent();
    }

    /**
     * Clear the old mailing address and use the applicant's home address for both print drafts.
     *
     * @throws Throwable
     * @return void
     */
    public function testHomeDeliveryClearsThePreviousMailingAddressBeforePreparingHouseholdPasses(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $this->enableHouseholdPrinting($sponsor);
        $profile = $sponsor->findOrMakeProfile($applicant);
        $previous = $profile->updateRecords([
            ...$this->householdDetails()['postal'],
            'mailing_house_letter' => 'B',
            'mailing_house_number_addition' => '2',
        ]);

        $answers = $this->householdAnswers(['child_1' => $bsns['child_1']]);
        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $preview->assertJsonPath('delivery.address', 'Markt 12');
        $member = $preview->collect('members')->sole('slot', 'applicant');
        $changes = collect($member['profile']['records'])->keyBy('record_type_key');
        $this->assertCount(6, $changes->where('action', 'clear'));

        foreach ($previous as $key => $record) {
            $this->assertSame('clear', $changes[$key]['action'], $key);
            $this->assertSame($record->value, $changes[$key]['current_value'], $key);
            $this->assertNull($changes[$key]['application_value'], $key);
        }

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => true,
            ])
            ->assertOk();

        $current = $profile->fresh()->currentRecordsByType();
        $history = $profile->profile_records()->whereKey($previous->modelKeys())->pluck('value', 'id');

        foreach ($previous as $key => $record) {
            $this->assertSame('', $current[$record->record_type_id]->value, $key);
            $this->assertSame($record->value, $history[$record->id], $key);
        }

        foreach (['applicant', 'child_1'] as $slot) {
            $pass = $request->members->sole('slot', $slot)->voucher_passes()->sole();
            $order = $this->prepareDCPOrder($pass);
            $this->assertSame(DCPOrderState::DRAFT, $order->state);
            $this->assertSame('Markt 12', $order->delivery_address1);
            $this->assertSame('6811CG', $order->delivery_postal_code);
            $this->assertSame('ARNHEM', $order->delivery_city);
        }

        Http::assertNothingSent();
    }

    /**
     * Allow deactivation and reject changes that would give the partner two passes of the same type.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdPassEditsLockOwnerAndRecipientAndRejectDuplicateTypes(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'adultType' => $adultType,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $second = $this->makeVoucherPassType($sponsor, 'Extra', [$adult->id]);
        $second->funds()->updateExistingPivot($adult->id, ['auto_allocate' => true]);
        $answers = $this->householdAnswers(['partner' => $bsns['partner']]);
        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $member = $request->members()->where('slot', 'partner')->sole();
        $owner = $member->profile->identity;
        $pass = $member->voucher_passes->sole('voucher_pass_type_id', $adultType->id);
        $other = $this->makeTestOrganization($this->makeIdentity(), ['is_sponsor' => true, 'allow_profiles' => true]);
        $other->findOrMakeProfile($owner)->updateRecords(['given_name' => 'Elsewhere']);
        $other->findOrMakeProfile($applicant)->updateRecords(['given_name' => 'Other']);
        $staff = $this->makeTestEmployeeWithPermissions($sponsor, [Permission::MANAGE_IDENTITIES]);

        foreach ([$staff->identity, $sponsor->identity] as $viewer) {
            $list = $this->apiGetVoucherPassesRequest($sponsor, $viewer)->assertOk();
            $row = $list->collect('data')->sole('id', $pass->id);
            $this->assertSame('application', $row['source']);
            $this->assertSame('Bram Bakker', $row['owner_name']);
            $this->assertSame('Ada Jansen', $row['target_name']);
            $this->assertFalse($row['can_change_recipient']);
            $this->assertSame($viewer->is($staff->identity) ? null : $request->id, $row['fund_request_id']);
        }

        $this->assertFalse(RequesterImportRow::where('organization_id', $sponsor->id)->exists());

        $data = $this->makeVoucherPassData($owner, $applicant, [
            'type_name' => $adultType->name,
            'external_id' => null,
            'print_label' => '',
            'print_requested' => false,
            'state' => VoucherPass::STATE_DEACTIVATED,
        ]);

        $this
            ->apiUpdateVoucherPassRequest($sponsor, $pass, $data, $staff->identity)
            ->assertOk()
            ->assertJsonPath('data.fund_request_id', null)
            ->assertJsonPath('data.state', VoucherPass::STATE_DEACTIVATED);

        $original = $pass->refresh()->getAttributes();
        $history = $member->outcomes;
        $replacement = $this->makeVoucherPassParty($sponsor);

        foreach ([
            'owner_bsn' => $replacement->bsn,
            'target_bsn' => $replacement->bsn,
            'type_name' => $second->name,
        ] as $field => $value) {
            $this
                ->apiUpdateVoucherPassRequest($sponsor, $pass, [...$data, $field => $value], $staff->identity)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field)
                ->assertJsonMissingValidationErrors('external_id');

            $this->assertSame($original, $pass->refresh()->getAttributes());
            $this->assertSame($history, $member->refresh()->outcomes);
        }
    }

    /**
     * @param Organization $sponsor
     * @return void
     */
    private function enableHouseholdPrinting(Organization $sponsor): void
    {
        Config::set('dcp.enabled', true);
        Config::set('dcp.environments.sandbox', 'https://dcp.test');
        $connection = $this->makeDCPConnection($sponsor);
        $sponsor->forceFill(['dcp_connection_id' => $connection->id])->save();
    }
}
