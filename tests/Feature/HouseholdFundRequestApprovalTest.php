<?php

namespace Tests\Feature;

use App\Mail\Funds\FundRequests\FundRequestApprovedMail;
use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\Permission;
use App\Models\ProfileRecord;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\RecordValidation;
use App\Models\Voucher;
use App\Models\VoucherToken;
use App\Modules\RequesterImport\Models\RequesterImportRow;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestHouseholdApplications;
use Tests\Traits\MakesTestRecords;
use Throwable;

class HouseholdFundRequestApprovalTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestHouseholdApplications;
    use MakesTestRecords;

    /**
     * Compare the preview with the issued vouchers and passes, then check that a formula change leaves history intact.
     *
     * @throws Throwable
     * @return void
     */
    public function testApprovesFourPeopleAndPreservesTheirAwardHistory(): void
    {
        [
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
            'adult' => $adult,
            'youth' => $youth,
            'adultType' => $adultType,
            'youthType' => $youthType,
        ] = $this->makeHouseholdFixture();

        [
            'home' => $home,
            'partnerHome' => $partnerHome,
            'postal' => $postal,
            'people' => $people,
        ] = $this->householdDetails();

        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);

        $headers = $this->makeWebshopHeaders($applicant, $adult);
        $records = $this->householdRecords($adult, $answers);
        $response = $this->apiMakeFundRequestRequest($applicant, $adult, compact('records'), false, $headers);
        $response->assertSuccessful()->assertJsonPath('data.state', FundRequest::STATE_PENDING);
        $request = FundRequest::findOrFail($response->json('data.id'));

        $this->assertTrue($request->is_household);
        $this->assertSame($applicant->id, $request->identity_id);
        $this->assertNull($request->employee_id);
        $this->assertFalse($sponsor->identityCan($validator->identity, Permission::MANAGE_IDENTITIES));
        $this->assertFalse($sponsor->identityCan($validator->identity, Permission::VIEW_PERSON_BSN_DATA));

        $fundIds = [$adult->id, $youth->id];

        $assertPending = function () use ($request, $sponsor, $bsns, $fundIds): void {
            $this->assertTrue($request->refresh()->isPending());
            $this->assertEqualsCanonicalizing(array_keys($bsns), $request->members->pluck('slot')->all());

            foreach ($request->members as $member) {
                $this->assertNull($member->profile_id);
                $this->assertNull($member->outcomes);
            }

            foreach (['partner', 'child_1', 'child_2'] as $slot) {
                $this->assertNull(Identity::findByBsn($bsns[$slot]));
            }

            $this->assertFalse($sponsor->profiles()->exists());
            $this->assertFalse($sponsor->voucher_passes()->exists());
            $this->assertFalse(Voucher::whereIn('fund_id', $fundIds)->exists());
            $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
            $this->assertFalse($request->notes()->exists());
            $this->assertFalse($request->logs()->where('event', FundRequest::EVENT_RESOLVED)->exists());
        };

        $assertPending();
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $version = $preview->json('preview_version');
        $this->assertNotEmpty($version);
        $this->assertTrue($preview->headers->hasCacheControlDirective('private'));
        $this->assertTrue($preview->headers->hasCacheControlDirective('no-store'));
        $assertPending();

        $this
            ->apiFundRequestHouseholdPreviewRequest($request, $validator)
            ->assertOk()
            ->assertJsonPath('preview_version', $version);

        $assertPending();
        $this->assertSame($validator->id, $request->employee_id);

        $preview->assertJsonPath('pass_count', 4)->assertJsonPath('delivery', [
            'recipient' => 'Ada Jansen',
            'address' => 'Stationsweg 56',
            'postal_code' => '6512AB',
            'city' => 'NIJMEGEN',
        ]);

        $expected = [
            'applicant' => [$adult, $adultType, 20000],
            'partner' => [$adult, $adultType, 20000],
            'child_1' => [$youth, $youthType, 10000],
            'child_2' => [$youth, $youthType, 33500],
        ];

        $proposed = $preview->assertJsonCount(4, 'members')->collect('members')->keyBy('slot');
        $this->assertEqualsCanonicalizing(array_keys($expected), $proposed->keys()->all());

        foreach ($expected as $slot => [$fund, $type, $cents]) {
            $person = $proposed[$slot];
            $this->assertTrue($person['profile']['is_new']);

            $name = $people[$slot]['given_name'] . ' ' . $people[$slot]['family_name'];
            $this->assertSame($name, $person['profile']['name']);

            $changes = collect($person['profile']['records'])->keyBy('record_type_key');
            $this->assertSame('add', $changes['street']['action']);
            $this->assertSame($slot === 'partner' ? 'Kerkstraat' : 'Markt', $changes['street']['application_value']);
            $this->assertSame([$type->name], $person['passes']);

            $outcomes = collect($person['outcomes'])->keyBy('fund_id');
            $this->assertEqualsCanonicalizing($fundIds, $outcomes->keys()->all());
            $this->assertSame('2027-01-01', $outcomes[$fund->id]['reference_date']);
            $this->assertSame('eligible', $outcomes[$fund->id]['status']);
            $this->assertSame(1, $outcomes[$fund->id]['voucher_count']);
            $this->assertSame($cents, (int) round($outcomes[$fund->id]['total_amount'] * 100));
            $this->assertSame('skipped', $outcomes->except($fund->id)->sole()['status']);
            $this->assertSame('unmet_criteria', $outcomes->except($fund->id)->sole()['reason']);
        }

        $approval = ['preview_version' => $version, 'print_requested' => true, 'note' => 'Household details verified.'];

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertOk()
            ->assertJsonPath('data.state', FundRequest::STATE_APPROVED);

        $this->assertTrue($request->refresh()->isApproved());
        $this->assertSame($approval['note'], $request->notes()->sole()->description);
        $resolution = $request->logs()->where('event', FundRequest::EVENT_RESOLVED)->sole();
        $emails = $this->getEmailOfTypeQuery($applicant->email, FundRequestApprovedMail::class);
        $this->assertSame($resolution->id, $emails->sole()->event_log_id);
        $this->assertFalse(RequesterImportRow::where('organization_id', $sponsor->id)->exists());

        $passes = $this->apiGetWebshopPassesRequest($headers)->assertOk()->collect('data')->keyBy('id');
        $this->assertCount(4, $passes);

        $members = $request->members()->with(['profile.identity', 'vouchers', 'voucher_passes'])->get()->keyBy('slot');
        $this->assertSame($applicant->id, $members['applicant']->profile->identity_id);

        foreach ($expected as $slot => [$fund, $type, $cents]) {
            $member = $members[$slot];
            $profile = $member->profile;
            $identity = $profile->identity;
            $this->assertSame($sponsor->id, $profile->organization_id);
            $this->assertSame($bsns[$slot], $identity->bsn);
            $this->assertSame($slot === 'applicant' ? null : Record::SOURCE_HOUSEHOLD, $identity->record_bsn->source);

            $personal = [...$people[$slot], ...($slot === 'partner' ? $partnerHome : $home)];
            $this->assertTrustedRecords($identity, $fund, $personal);

            $values = $profile->active_profile_records()->with('record_type')->get()->pluck('value', 'record_type.key');
            $this->assertEquals([...$personal, ...($slot === 'applicant' ? $postal : [])], $values->all());

            $voucher = $member->vouchers->sole();
            $this->assertSame($fund->id, $voucher->fund_id);
            $this->assertSame($identity->id, $voucher->identity_id);
            $this->assertSame($slot === 'applicant' ? $request->id : null, $voucher->fund_request_id);
            $this->assertSame($cents, (int) round($voucher->amount * 100));

            $pass = $member->voucher_passes->sole();
            $this->assertSame($identity->id, $pass->owner_identity_id);
            $this->assertSame($applicant->id, $pass->target_identity_id);
            $this->assertSame($type->id, $pass->voucher_pass_type_id);
            $this->assertSame(VoucherPass::STATE_ACTIVE, $pass->state);
            $this->assertTrue($pass->print_requested);
            $this->assertSame($slot === 'applicant' ? 'owned' : 'shared', $passes[$pass->id]['access_type']);
        }

        $history = $this
            ->apiGetFundRequestRequest($sponsor, $validator, $request)
            ->assertOk()
            ->assertJsonCount(4, 'data.household_outcomes')
            ->collect('data.household_outcomes')
            ->keyBy('slot');

        $this->assertEqualsCanonicalizing(array_keys($expected), $history->keys()->all());

        foreach ($expected as $slot => [$fund, $type, $cents]) {
            $saved = $history[$slot];
            $this->assertTrue($saved['print_requested']);
            $this->assertSame([$type->name], $saved['passes']);

            $outcomes = collect($saved['outcomes'])->keyBy('fund_id');
            $this->assertEqualsCanonicalizing($fundIds, $outcomes->keys()->all());
            $this->assertSame('skipped', $outcomes->except($fund->id)->sole()['status']);
            $this->assertSame('unmet_criteria', $outcomes->except($fund->id)->sole()['reason']);

            $award = $outcomes[$fund->id];
            $this->assertSame('created', $award['status']);
            $this->assertSame(1, $award['voucher_count']);
            $this->assertSame($cents, (int) round($award['total_amount'] * 100));

            $row = collect($award['vouchers'])->sole();
            $this->assertSame('main', $row['type']);
            $this->assertSame(1, $row['quantity']);
            $this->assertSame($cents, (int) round($row['amount'] * 100));
            $this->assertSame($cents, (int) round($row['total_amount'] * 100));
        }

        $this->assertSame(1, $adult->fund_formulas()->update(['amount' => 999]));

        $updated = $this->apiGetFundRequestRequest($sponsor, $validator, $request)->assertOk();
        $this->assertSame($history->all(), $updated->collect('data.household_outcomes')->keyBy('slot')->all());

        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertForbidden();
        $this->assertSame(4, Identity::whereHas('record_bsn', fn ($query) => $query->whereIn('value', $bsns))->count());
        $this->assertSame(4, $sponsor->profiles()->count());
        $this->assertSame(4, Voucher::whereIn('fund_id', $fundIds)->count());
        $this->assertSame(4, $sponsor->voucher_passes()->count());
        $this->assertSame(1, $request->notes()->count());
        $this->assertSame(1, $request->logs()->where('event', FundRequest::EVENT_RESOLVED)->count());
        $this->assertSame(1, $emails->count());
    }

    /**
     * Update the partner's profile without changing the original import or the profile at another sponsor.
     *
     * @throws Throwable
     * @return void
     */
    public function testApprovalReusesThePartnerProfileAndSavesTrustedRecordsPerMember(): void
    {
        [
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
            'adult' => $adult,
            'youth' => $youth,
        ] = $this->makeHouseholdFixture();

        $partner = $this->makeIdentity($this->makeUniqueEmail(), $bsns['partner']);
        $partnerBsn = $partner->record_bsn;
        $partnerBsn->update(['source' => Record::SOURCE_REQUESTER_IMPORT]);
        $profile = $sponsor->findOrMakeProfile($partner);

        $imported = [
            'given_name' => 'Bram',
            'gender' => 'mannelijk',
            'family_name_prefix' => 'van',
            'street' => 'Oudeweg',
            'house_number' => '8',
            'house_letter' => 'B',
            'house_number_addition' => '2',
            'postal_code' => '6811CG',
            'city' => 'Arnhem',
            'municipality_code' => '2020',
        ];

        $row = $this->makeRequesterImportRow($sponsor, ['bsn' => $partner->bsn, ...$imported]);
        $row->update(['profile_id' => $profile->id]);
        $types = RecordType::searchRecordTypes($sponsor->id, profileRecords: true, includeKeys: array_keys($imported));

        foreach ($row->records as $origin) {
            $this->makeProfileRecord($profile, $types->get($origin->record_type_key), $origin->value, [
                'source' => ProfileRecord::SOURCE_REQUESTER_IMPORT,
                'origin_type' => $origin->getMorphClass(),
                'origin_id' => $origin->id,
            ]);
        }

        $other = $this->makeTestOrganization($this->makeIdentity(), ['is_sponsor' => true, 'allow_profiles' => true]);
        $otherProfile = $other->findOrMakeProfile($partner);
        $otherProfile->updateRecords(['street' => 'Schoolstraat']);
        $otherRecords = $otherProfile->profile_records()->get()->toArray();

        $original = $profile->profile_records()->get()->toArray();
        $existing = $profile->currentRecordsByType();
        $name = $existing->get($types->get('given_name')->id);
        $gender = $existing->get($types->get('gender')->id);

        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $response = $this->postHouseholdAnswers($adult, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $proposed = $preview->collect('members')->keyBy('slot');

        foreach (array_keys($bsns) as $slot) {
            $this->assertSame($slot !== 'partner', $proposed[$slot]['profile']['is_new']);
        }

        $changes = collect($proposed['partner']['profile']['records'])->keyBy('record_type_key');
        $this->assertFalse($changes->has('gender'));

        foreach ([
            'given_name' => ['unchanged', 'Bram', 'Bram'],
            'family_name' => ['add', null, 'Bakker'],
            'family_name_prefix' => ['clear', 'van', null],
            'street' => ['update', 'Oudeweg', 'Kerkstraat'],
            'house_letter' => ['clear', 'B', null],
            'house_number_addition' => ['clear', '2', null],
        ] as $key => [$action, $current, $value]) {
            $this->assertSame($action, $changes[$key]['action'], $key);
            $this->assertSame($current, $changes[$key]['current_value'], $key);
            $this->assertSame($value, $changes[$key]['application_value'], $key);
        }

        $this->assertSame($profile->id, $sponsor->profiles()->sole()->id);
        $this->assertSame($original, $profile->profile_records()->get()->toArray());
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
        $this->assertNull($adult->getTrustedRecordOfType($partner, 'given_name'));

        $profile->updateRecords(['street' => 'Nieuweweg']);
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $this->assertTrue($request->refresh()->isPending());
        $this->assertSame('Nieuweweg', $profile->fresh()->currentRecordsByType()->get($types['street']->id)->value);
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse(Voucher::whereIn('fund_id', [$adult->id, $youth->id])->exists());

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $partnerFields = $preview->collect('members')->sole('slot', 'partner')['profile']['records'];
        $this->assertSame('Nieuweweg', collect($partnerFields)->sole('record_type_key', 'street')['current_value']);
        $this->assertNotSame($approval['preview_version'], $preview->json('preview_version'));

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $members = $request->members()->with(['profile.identity', 'vouchers'])->get()->keyBy('slot');
        $this->assertSame($profile->id, $members['partner']->profile_id);
        $this->assertSame($partner->id, $profile->refresh()->identity_id);
        $this->assertSame($partnerBsn->id, $partner->record_bsn()->sole()->id);
        $this->assertSame(Record::SOURCE_REQUESTER_IMPORT, $partnerBsn->refresh()->source);
        $this->assertSame(4, $sponsor->profiles()->count());
        $this->assertSame($otherRecords, $otherProfile->profile_records()->get()->toArray());

        $savedRow = RequesterImportRow::where('organization_id', $sponsor->id)->sole();
        $this->assertSame($row->id, $savedRow->id);
        $this->assertSame($profile->id, $savedRow->profile_id);
        $this->assertSame($partner->bsn, $savedRow->bsn);
        $this->assertEquals($imported, $savedRow->records->pluck('value', 'record_type_key')->all());

        $current = $profile->currentRecordsByType()->keyBy('record_type.key');
        $this->assertSame($name->id, $current['given_name']->id);
        $this->assertSame($gender->id, $current['gender']->id);
        $this->assertSame('mannelijk', $current['gender']->value);
        $this->assertSame(ProfileRecord::SOURCE_REQUESTER_IMPORT, $current['given_name']->source);
        $this->assertSame($name->origin_id, $current['given_name']->origin_id);
        $this->assertSame($name->origin_type, $current['given_name']->origin_type);

        $importValues = $profile->fresh()->getCurrentRecordsForVoucherAward();
        $this->assertSame($name->id, $importValues['given_name']->id);
        $this->assertFalse($importValues->has('street'));
        $this->assertFalse($importValues->has('family_name_prefix'));

        $records = $request->records->keyBy('record_type_key');
        $this->assertTrue($current['family_name']->origin->is($records['household_partner_family_name']));

        foreach (['family_name_prefix', 'house_letter', 'house_number_addition'] as $key) {
            $this->assertSame('', $current[$key]->value);
            $this->assertTrue($current[$key]->origin->is($records['household_partner_' . $key]));
        }

        ['home' => $home, 'partnerHome' => $partnerHome, 'people' => $people] = $this->householdDetails();

        foreach ($people as $slot => $personal) {
            $member = $members[$slot];
            $identity = $member->profile->identity;
            $fund = in_array($slot, ['applicant', 'partner']) ? $adult : $youth;
            $address = $slot === 'partner' ? $partnerHome : $home;
            $prefix = $slot === 'partner' ? 'household_partner_' : '';
            $fields = $member->profile->currentRecordsByType()->keyBy('record_type.key');

            foreach ($address as $key => $value) {
                $this->assertSame($value, $fields[$key]->value);
                $this->assertSame($validator->id, $fields[$key]->employee_id);
                $this->assertTrue($fields[$key]->origin->is($records[$prefix . $key]));
            }

            $expected = [...$personal, ...$address];

            $validated = $identity
                ->records()
                ->where('fund_request_id', $request->id)
                ->with(['record_type', 'validations_approved'])
                ->get();

            $this->assertSame($bsns[$slot], $identity->bsn);
            $this->assertCount(count($expected), $validated);
            $this->assertEquals($expected, $validated->pluck('value', 'record_type.key')->all());
            $this->assertTrustedRecords($identity, $fund, $expected);

            foreach ($validated as $record) {
                $validation = $record->validations_approved->sole();
                $this->assertSame($sponsor->id, $validation->organization_id);
                $this->assertSame($validator->identity_address, $validation->identity_address);
            }

            $voucher = $member->vouchers->sole();
            $this->assertSame($fund->id, $voucher->fund_id);
            $this->assertSame($identity->id, $voucher->identity_id);
        }
    }

    /**
     * Fail the fourth pass, check that the application stays pending and retry without duplicating awards.
     *
     * @throws Throwable
     * @return void
     */
    public function testPassCreationFailureRollsBackHouseholdApprovalAndAllowsRetry(): void
    {
        [
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
            'adult' => $adult,
            'youth' => $youth,
        ] = $this->makeHouseholdFixture();

        $profile = $sponsor->findOrMakeProfile($applicant);
        $profile->updateRecords(['street' => 'Oudeweg']);
        $before = $profile->profile_records()->get()->toArray();
        $income = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $adult->criteria()->create($this->makeCriterion($income->key, '', '*'));
        $adult->refresh();

        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $answers[$income->key] = '0';
        $response = $this->postHouseholdAnswers($adult, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $preview->assertJsonPath('pass_count', 4);

        $approval = [
            'preview_version' => $preview->json('preview_version'),
            'print_requested' => true,
            'note' => 'Approved for printing.',
        ];

        $submitted = $request->records()->orderBy('id')->pluck('value', 'id')->all();
        $claims = $request->members()->orderBy('slot')->pluck('subject_ref', 'slot')->all();
        $memberIds = $request->members->modelKeys();
        $fundIds = [$adult->id, $youth->id];
        $attempt = [];
        $dispatcher = VoucherPass::getEventDispatcher();
        VoucherPass::setEventDispatcher(clone $dispatcher);

        try {
            VoucherPass::creating(function (VoucherPass $pass) use (
                $memberIds,
                $sponsor,
                $request,
                $profile,
                $income,
                &$attempt,
            ): ?bool {
                if (!in_array($pass->fund_request_member_id, $memberIds, true)) {
                    return null;
                }

                $passes = $sponsor->voucher_passes()->whereIn('fund_request_member_id', $memberIds)->pluck('id');

                if ($passes->count() !== 3) {
                    return null;
                }

                $relatives = $sponsor->profiles()->whereKeyNot($profile->id)->get();
                $vouchers = Voucher::whereIn('fund_request_member_id', $memberIds)->pluck('id');
                $records = Record::where('fund_request_id', $request->id)->pluck('id');
                $street = $profile->profile_records()->whereRelation('record_type', 'key', 'street')->first();

                $attempt = [
                    'passes' => $passes,
                    'vouchers' => $vouchers,
                    'tokens' => VoucherToken::whereIn('voucher_id', $vouchers)->pluck('id'),
                    'identities' => $relatives->pluck('identity_id'),
                    'newProfiles' => $relatives->modelKeys(),
                    'street' => $street->value,
                    'records' => $records,
                    'income' => Record::whereIn('id', $records)->where('record_type_id', $income->id)->sole()->value,
                    'validations' => RecordValidation::whereIn('record_id', $records)->pluck('id'),
                ];

                return false;
            });

            $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertStatus(500);
        } finally {
            VoucherPass::setEventDispatcher($dispatcher);
        }

        $this->assertNotEmpty($attempt);
        $this->assertCount(3, $attempt['passes']);
        $this->assertCount(4, $attempt['vouchers']);
        $this->assertCount(8, $attempt['tokens']);
        $this->assertCount(3, $attempt['identities']);
        $this->assertCount(3, $attempt['newProfiles']);
        $this->assertSame('Markt', $attempt['street']);
        $this->assertSame('0', $attempt['income']);
        $this->assertNotEmpty($attempt['records']);
        $this->assertCount($attempt['records']->count(), $attempt['validations']);

        $this->assertTrue($request->refresh()->isPending());
        $this->assertSame($validator->id, $request->employee_id);
        $this->assertSame($submitted, $request->records()->orderBy('id')->pluck('value', 'id')->all());
        $this->assertSame($claims, $request->members()->orderBy('slot')->pluck('subject_ref', 'slot')->all());
        $this->assertFalse($request->members()->whereNotNull('profile_id')->exists());
        $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());

        $this->assertSame($profile->id, $sponsor->profiles()->sole()->id);
        $this->assertSame($before, $profile->profile_records()->get()->toArray());
        $this->assertFalse(ProfileRecord::whereIn('profile_id', $attempt['newProfiles'])->exists());
        $this->assertFalse(Identity::whereIn('id', $attempt['identities'])->exists());

        $relativeBsns = array_diff($bsns, [$applicant->bsn]);

        $this->assertFalse(
            Record::withTrashed()
                ->whereRelation('record_type', 'key', RecordType::KEY_BSN)
                ->whereIn('value', $relativeBsns)
                ->exists()
        );

        $this->assertFalse(Record::withTrashed()->where('fund_request_id', $request->id)->exists());
        $this->assertFalse(RecordValidation::whereIn('record_id', $attempt['records'])->exists());
        $this->assertFalse(Voucher::whereIn('fund_id', $fundIds)->exists());
        $this->assertFalse(VoucherToken::whereIn('voucher_id', $attempt['vouchers'])->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse($request->notes()->exists());
        $this->assertFalse($request->logs()->where('event', FundRequest::EVENT_RESOLVED)->exists());
        $this->assertMailableNotSent($applicant->email, FundRequestApprovedMail::class);

        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $this->assertTrue($request->refresh()->isApproved());
        $this->assertSame($approval['note'], $request->notes()->sole()->description);
        $this->assertSame(1, $request->logs()->where('event', FundRequest::EVENT_RESOLVED)->count());
        $this->assertSame(1, $this->getEmailOfTypeQuery($applicant->email, FundRequestApprovedMail::class)->count());
        $this->assertSame(4, $sponsor->profiles()->count());
        $this->assertSame(4, $sponsor->voucher_passes()->count());
        $this->assertSame(4, Voucher::whereIn('fund_id', $fundIds)->count());
        $this->assertSame($attempt['records']->count(), Record::where('fund_request_id', $request->id)->count());
        $this->assertSame('0', $adult->getTrustedRecordOfType($applicant, $income->key)->value);
        $this->assertSame($profile->id, $request->members->sole('slot', 'applicant')->profile_id);

        $street = $profile->profile_records()->whereRelation('record_type', 'key', 'street')->first();
        $this->assertSame('Markt', $street->value);

        $expected = ['applicant' => 20000, 'partner' => 20000, 'child_1' => 10000, 'child_2' => 33500];
        $this->assertEqualsCanonicalizing(array_keys($expected), $request->members->pluck('slot')->all());

        foreach ($request->members as $member) {
            $identity = $member->profile->identity;
            $voucher = $member->vouchers->sole();
            $pass = $member->voucher_passes->sole();
            $trustedDate = $voucher->fund->getTrustedRecordOfType($identity, 'birth_date');

            $this->assertNotNull($member->outcomes);
            $this->assertSame($bsns[$member->slot], $identity->bsn);
            $this->assertSame($identity->id, $voucher->identity_id);
            $this->assertSame($expected[$member->slot], (int) round($voucher->amount * 100));
            $this->assertCount(2, $voucher->tokens);
            $this->assertSame($identity->id, $pass->owner_identity_id);
            $this->assertSame($applicant->id, $pass->target_identity_id);
            $this->assertTrue($pass->print_requested);
            $this->assertSame($request->id, $trustedDate->fund_request_id);
        }
    }

    /**
     * Keep the application pending until household mode is disabled, then issue the ordinary voucher.
     *
     * @throws Throwable
     * @return void
     */
    public function testEnablingHouseholdModeBlocksApprovalOfAnOrdinaryRequest(): void
    {
        [
            'adult' => $adult,
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
        ] = $this->makeHouseholdFixture();

        $adult->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();
        $fund = $this->makeTestFund($sponsor);
        $control = $this->makeIdentity($this->makeUniqueEmail(), $this->makeUniqueBsn());
        $records = [$this->makeRequestCriterionValue($fund, 'children_nth', '5')];

        foreach ([$control, $applicant] as $identity) {
            $response = $this
                ->apiMakeFundRequestRequest($identity, $fund, compact('records'), false)
                ->assertSuccessful();

            $request = FundRequest::findOrFail($response->json('data.id'));
            $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
            $emails = $this->getEmailOfTypeQuery($identity->email, FundRequestApprovedMail::class);

            if ($identity->is($applicant)) {
                $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => true])->save();
                $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertForbidden();

                $this
                    ->apiFundRequestApproveRequest($request, $validator)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('records');

                $this->assertTrue($request->refresh()->isPending());
                $this->assertFalse($request->is_household);
                $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
                $this->assertFalse($request->vouchers()->exists());
                $this->assertFalse($emails->exists());

                $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();
            }

            $this->apiFundRequestApproveRequest($request, $validator)->assertOk();
            $this->assertFalse($request->refresh()->is_household);
            $this->assertFalse($request->members()->exists());
            $this->assertTrue($request->isApproved());
            $this->assertSame(1, $emails->count());

            $voucher = $request->vouchers()->sole();
            $this->assertSame($identity->id, $voucher->identity_id);
            $this->assertSame($fund->id, $voucher->fund_id);
            $this->assertEquals(300, $voucher->amount);
        }
    }
}
