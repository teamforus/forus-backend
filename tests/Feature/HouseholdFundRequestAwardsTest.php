<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundFormula;
use App\Models\FundRequest;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestHouseholdApplications;
use Tests\Traits\MakesTestRecords;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class HouseholdFundRequestAwardsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestHouseholdApplications;
    use MakesTestRecords;
    use MakesTestVouchers;

    /**
     * Compare the awards for a partner who turns 18 on the reference date and a child who turns 18 the next day.
     *
     * @throws Throwable
     * @return void
     */
    public function testReferenceDateControlsIndividualBudgetAndProductAwards(): void
    {
        [
            'sponsor' => $sponsor,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
            'adult' => $adult,
            'youth' => $youth,
        ] = $this->makeHouseholdFixture();

        $extra = $this->makeTestFund($sponsor, ['name' => 'Age 17', 'end_date' => '2027-12-31'], [
            'reference_date' => '2027-01-01',
            'allow_fund_requests' => false,
            'allow_direct_requests' => false,
        ]);

        $this->makeFundCriteria($extra, [[
            ...$this->makeCriterion('birth_date', '17', '='),
            'compare_as_completed_years' => true,
        ]]);

        $child = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_2']);
        $count = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $child->makeRecord($count, '2')->makeValidationRequest()->approve($validator->identity, $sponsor);
        $this->assertSame('2', $extra->getTrustedRecordOfType($child, $count->key)->value);

        $extra->fund_formulas()->delete();
        $extra->fund_formulas()->create(['type' => FundFormula::TYPE_FIXED, 'amount' => 3]);

        $extra->fund_formulas()->create([
            'type' => FundFormula::TYPE_MULTIPLY_VOUCHERS,
            'record_type_key' => $count->key,
            'amount' => 5,
        ]);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail()));

        $product = $this->makeTestProduct($provider, attributes: [
            'expire_at' => '2027-09-30',
            'unlimited_stock' => true,
        ]);

        $this->addProductToFund($extra, $product, true);
        $extra->fund_formula_products()->create(['product_id' => $product->id, 'price' => 7]);

        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $answers['household_partner_birth_date'] = '2009-01-01';
        $answers['household_child_2_birth_date'] = '02-01-2009';

        $response = $this->postHouseholdAnswers($adult, $applicant, $answers)->assertSuccessful();
        $request = FundRequest::findOrFail($response->json('data.id'));
        $this->apiFundRequestAssignRequest($request, $validator)->assertOk();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $proposed = $preview->collect('members')->keyBy('slot');

        $expected = [
            'applicant' => [$adult->id => 20000],
            'partner' => [$adult->id => 20000],
            'child_1' => [$youth->id => 10000],
            'child_2' => [$youth->id => 33500, $extra->id => 2700],
        ];

        $this->assertSame(4, $preview->json('pass_count'));

        foreach ($expected as $slot => $amounts) {
            $outcomes = collect($proposed[$slot]['outcomes'])->keyBy('fund_id');
            $this->assertCount(3, $outcomes);

            foreach ([$adult->id, $youth->id, $extra->id] as $fundId) {
                $outcome = $outcomes[$fundId];
                $this->assertSame('2027-01-01', $outcome['reference_date']);

                if (isset($amounts[$fundId])) {
                    $this->assertSame('eligible', $outcome['status']);
                    $this->assertSame($amounts[$fundId], (int) round($outcome['total_amount'] * 100));
                } else {
                    $this->assertSame('skipped', $outcome['status']);
                    $this->assertSame('unmet_criteria', $outcome['reason']);
                }
            }
        }

        $award = collect($proposed['child_2']['outcomes'])->sole('fund_id', $extra->id);
        $this->assertSame(4, $award['voucher_count']);
        $this->assertCount(3, $award['vouchers']);

        $rows = collect($award['vouchers'])->keyBy('type');
        $this->assertSame($product->name, $rows['product']['product_name']);

        // The main voucher includes the fixed €3 and the product formula price of €7.
        foreach ([
            'main' => [1, 1000, '2027-12-31'],
            'separate' => [2, 500, '2027-12-31'],
            'product' => [1, 700, '2027-09-30'],
        ] as $type => [$quantity, $cents, $expiry]) {
            $this->assertSame($quantity, $rows[$type]['quantity']);
            $this->assertSame($cents, (int) round($rows[$type]['amount'] * 100));
            $this->assertSame($quantity * $cents, (int) round($rows[$type]['total_amount'] * 100));
            $this->assertSame($expiry, $rows[$type]['expire_at']);
        }

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $history = $this
            ->apiGetFundRequestRequest($sponsor, $validator, $request)
            ->assertOk()
            ->collect('data.household_outcomes')
            ->keyBy('slot');

        $members = $request->members()->with(['profile.identity', 'vouchers', 'voucher_passes'])->get()->keyBy('slot');

        foreach ($expected as $slot => $amounts) {
            $member = $members[$slot];
            $issued = $member->vouchers->groupBy('fund_id');
            $saved = collect($history[$slot]['outcomes'])->keyBy('fund_id');
            $this->assertSame($bsns[$slot], $member->profile->identity->bsn);
            $this->assertEqualsCanonicalizing(array_keys($amounts), $issued->keys()->all());
            $this->assertCount(3, $saved);
            $this->assertCount(1, $member->voucher_passes);
            $this->assertSame($proposed[$slot]['passes'], $history[$slot]['passes']);

            foreach ($proposed[$slot]['outcomes'] as $outcome) {
                $fundId = $outcome['fund_id'];

                if (isset($amounts[$fundId])) {
                    $outcome['status'] = 'created';
                    $this->assertCount($outcome['voucher_count'], $issued[$fundId]);
                    $this->assertSame($amounts[$fundId], (int) round($issued[$fundId]->sum('amount') * 100));
                }

                $this->assertSame($outcome, $saved[$fundId]);
            }
        }

        $vouchers = $extra->vouchers()->get();
        $this->assertCount(4, $vouchers);

        $budgetCents = $vouchers
            ->whereNull('product_id')
            ->map(fn (Voucher $voucher) => (int) round($voucher->amount * 100));

        $this->assertEqualsCanonicalizing([500, 500, 1000], $budgetCents->all());

        $productVoucher = $vouchers->sole('product_id', $product->id);
        $this->assertSame(700, (int) round($productVoucher->amount * 100));

        foreach ($vouchers as $voucher) {
            $this->assertSame($child->id, $voucher->identity_id);
            $this->assertSame($members['child_2']->id, $voucher->fund_request_member_id);
            $this->assertSame($validator->id, $voucher->employee_id);
            $this->assertSame($voucher->product_id ? '2027-09-30' : '2027-12-31', $voucher->expire_at->toDateString());
        }

        $this->assertSame(4, $sponsor->voucher_passes()->count());
    }

    /**
     * Save profiles and trusted records even when no formula matches the adults and the child already has a voucher.
     *
     * @throws Throwable
     * @return void
     */
    public function testApprovalWithoutNewVouchersKeepsAdultClaimsAndIssuesNoPasses(): void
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
        $child = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_1']);
        $existing = $this->makeTestVoucher($youth, $child, amount: 90);
        $original = $existing->refresh()->getAttributes();

        $adult->fund_formulas()->sole()->conditions()->create([
            'record_type_id' => RecordType::where('key', 'birth_date')->sole()->id,
            'compare_as_completed_years' => true,
            'operator' => '>=',
            'value' => '65',
        ]);

        $answers = $this->householdAnswers(['partner' => $partner->bsn, 'child_1' => $child->bsn]);
        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $preview->assertJsonPath('pass_count', 0)->assertJsonPath('delivery', null);
        $proposed = $preview->collect('members')->keyBy('slot');

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $history = $this
            ->apiGetFundRequestRequest($sponsor, $validator, $request)
            ->assertOk()
            ->collect('data.household_outcomes')
            ->keyBy('slot');

        $this->assertTrue($request->refresh()->isApproved());
        $this->assertFalse($adult->vouchers()->exists());
        $this->assertSame($original, $youth->vouchers()->sole()->getAttributes());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertSame(3, $sponsor->profiles()->count());
        ['home' => $home, 'people' => $people] = $this->householdDetails();

        foreach (['applicant' => $applicant, 'partner' => $partner, 'child_1' => $child] as $slot => $identity) {
            $member = $request->members->sole('slot', $slot);
            $this->assertSame($identity->id, $member->profile->identity_id);
            $this->assertTrustedRecords($identity, $adult, [...$people[$slot], ...$home]);
            $this->assertSame([], $history[$slot]['passes']);
            $this->assertSame($proposed[$slot]['outcomes'], $history[$slot]['outcomes']);

            $outcomes = collect($history[$slot]['outcomes'])->keyBy('fund_id');
            $this->assertSame(['skipped'], $outcomes->pluck('status')->unique()->all());
            $adultReason = $slot === 'child_1' ? 'unmet_criteria' : 'no_matching_formula';
            $youthReason = $slot === 'child_1' ? 'existing_voucher' : 'unmet_criteria';
            $this->assertSame($adultReason, $outcomes[$adult->id]['reason']);
            $this->assertSame($youthReason, $outcomes[$youth->id]['reason']);
        }

        foreach ([$partner, $applicant] as $identity) {
            $this->postHouseholdAnswers($adult, $identity, $this->householdAnswers())->assertForbidden();
        }
    }

    /**
     * Use the applicant's quantity for another fund's eligibility and product vouchers.
     *
     * @throws Throwable
     * @return void
     */
    public function testAdditionalAnswerDeterminesEligibilityAndProductQuantityForAnotherFund(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $quantity = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $adult->criteria()->create($this->makeCriterion($quantity->key, '', '*'));
        $extra = $this->makeTestFund($sponsor);
        $this->makeFundCriteria($extra, [$this->makeCriterion($quantity->key, '1', '>=')]);
        $extra->fund_formulas()->delete();

        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $product = $this->makeTestProduct($provider, attributes: [
            'expire_at' => '2027-09-30',
            'unlimited_stock' => true,
        ]);

        $this->addProductToFund($extra, $product, true);
        $extra->fund_formula_products()->create([
            'product_id' => $product->id,
            'price' => 7,
            'record_type_key_multiplier' => $quantity->key,
        ]);

        $child = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_1']);
        $this->makeValidatedIdentityRecordForFund($child, $extra, $quantity->key, '1');
        $answers = [...$this->householdAnswers($bsns), $quantity->key => '2'];
        $request = $this->submitAndAssignHousehold($adult->refresh(), $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $members = $preview->collect('members')->keyBy('slot');

        foreach (['applicant' => 2, 'child_1' => 1] as $slot => $count) {
            $outcome = collect($members[$slot]['outcomes'])->sole('fund_id', $extra->id);
            $this->assertSame('eligible', $outcome['status']);
            $this->assertSame($count, $outcome['voucher_count']);
            $this->assertEquals(7 * $count, $outcome['total_amount']);
        }

        foreach (['partner', 'child_2'] as $slot) {
            $outcome = collect($members[$slot]['outcomes'])->sole('fund_id', $extra->id);
            $this->assertSame('unmet_criteria', $outcome['reason']);
        }

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $this->assertCount(3, $extra->vouchers);
        $this->assertCount(2, $extra->vouchers->where('identity_id', $applicant->id));
        $this->assertCount(1, $extra->vouchers->where('identity_id', $child->id));
        $this->assertSame('1', $extra->getTrustedRecordOfType($child, $quantity->key)->value);
    }

    /**
     * Keep the previous trusted values when an answer is blank or a correction hides a submitted answer.
     *
     * @throws Throwable
     * @return void
     */
    public function testBlankAndExcludedApplicantAnswersPreserveTrustedValues(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'validator' => $validator,
            'applicant' => $applicant,
        ] = $this->makeHouseholdFixture();

        $hours = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $income = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $details = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_STRING, RecordType::CONTROL_TYPE_TEXT);
        $other = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $checkbox = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_BOOL, RecordType::CONTROL_TYPE_CHECKBOX);

        // Create the dependent questions first so changing the hours must also hide the income details.
        foreach ([$details->key => $income->key, $income->key => $hours->key] as $key => $source) {
            $question = $adult->criteria()->create($this->makeCriterion($key, '', '*'));
            $question->fund_criterion_rules()->forceCreate([
                'record_type_key' => $source,
                'operator' => '>',
                'value' => '0',
            ]);
        }

        $adult->criteria()->create($this->makeCriterion($hours->key, '', '*'));
        $adult->criteria()->create([...$this->makeCriterion($other->key, '', '*'), 'optional' => true]);
        $adult->criteria()->create([...$this->makeCriterion($checkbox->key, 'Ja', '='), 'optional' => true]);

        $extra = $this->makeTestFund($sponsor);
        $this->makeFundCriteria($extra, [
            $this->makeCriterion($income->key, '20000', '='),
            $this->makeCriterion($other->key, '500', '='),
        ]);

        $this->makeValidatedIdentityRecordForFund($applicant, $extra, $income->key, '20000');
        $this->makeValidatedIdentityRecordForFund($applicant, $extra, $other->key, '500');

        $answers = [
            ...$this->householdAnswers(),
            'household_has_partner' => null,
            $hours->key => '10',
            $income->key => '9000',
            $details->key => 'Part-time work',
            $other->key => '',
            $checkbox->key => null,
        ];

        $this
            ->postHouseholdAnswers($adult->refresh(), $applicant, [...$answers, $checkbox->key => 'Ja'], validate: true)
            ->assertSuccessful();

        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $answers);
        $this->assertSame('', $request->records->sole('record_type_key', $checkbox->key)->value);
        $this->assertSame('Nee', $request->records->sole('record_type_key', 'household_has_partner')->value);

        $record = $request->records->sole('record_type_key', $hours->key);
        $this->apiUpdateFundRequestRecordRequest($record, ['value' => '0'], $validator)->assertOk();
        $this->assertSame('9000', $request->records()->where('record_type_key', $income->key)->sole()->value);

        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $outcomes = $preview->collect('members')->sole()['outcomes'];
        $this->assertSame('eligible', collect($outcomes)->sole('fund_id', $extra->id)['status']);

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $this->assertSame($applicant->id, $extra->vouchers()->sole()->identity_id);
        $this->assertSame('Part-time work', $request->records()->where('record_type_key', $details->key)->sole()->value);
        $this->assertSame('20000', $extra->getTrustedRecordOfType($applicant, $income->key)->value);
        $this->assertSame('500', $extra->getTrustedRecordOfType($applicant, $other->key)->value);
        $trusted = Record::where('fund_request_id', $request->id)->pluck('record_type_id');
        $this->assertNotContains($income->id, $trusted);
        $this->assertNotContains($details->id, $trusted);
        $this->assertNotContains($other->id, $trusted);
        $this->assertNotContains($checkbox->id, $trusted);
    }

    /**
     * Apply the fund's default and record-specific validity periods separately to each child's trusted records.
     *
     * @throws Throwable
     * @return void
     */
    public function testOnlyUnexpiredTrustedValuesAffectASeparateFund(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $extra = $this->makeTestFund($sponsor, [], ['record_validity_days' => 30]);
        $first = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_1']);
        $second = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_2']);
        $other = $this->makeTestOrganization($this->makeIdentity(), ['is_sponsor' => true]);
        $type = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $standard = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $extra->fund_config_records()->forceCreate(['record_type' => $type->key, 'record_validity_days' => 5]);

        $this->makeFundCriteria($extra, [
            $this->makeCriterion($type->key, '1', '>='),
            $this->makeCriterion($standard->key, '2', '='),
        ]);

        foreach ([[$first, 2], [$second, 7]] as [$identity, $days]) {
            $validation = $identity->makeRecord($type, '1')->makeValidationRequest();
            $validation->approve($validator->identity, $sponsor);
            $validation->forceFill(['created_at' => now()->subDays($days)])->save();

            // This record is still valid after seven days because it uses the fund's 30-day default.
            $validation = $identity->makeRecord($standard, '2')->makeValidationRequest();
            $validation->approve($validator->identity, $sponsor);
            $validation->forceFill(['created_at' => now()->subDays(7)])->save();
        }

        $first->makeRecord($type, '0')->makeValidationRequest()->approve($other->identity, $other);
        $second->makeRecord($type, '1')->makeValidationRequest()->approve($validator->identity, $other);
        $first->makeRecord($type, '0')->makeValidationRequest();
        $identities = ['child_1' => $first, 'child_2' => $second];
        $keys = [$type->key, $standard->key];
        $values = $extra->trustedRecordValues($identities, $keys);
        $this->assertSame('1', $values['child_1'][$type->key]);
        $this->assertNull($values['child_2'][$type->key]);

        foreach ($identities as $slot => $identity) {
            $this->assertSame('2', $values[$slot][$standard->key]);

            foreach ($keys as $key) {
                $this->assertSame($extra->getTrustedRecordOfType($identity, $key)?->value, $values[$slot][$key]);
            }
        }

        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $this->householdAnswers($bsns));
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $proposed = $preview->collect('members')->keyBy('slot');

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $history = $this
            ->apiGetFundRequestRequest($sponsor, $validator, $request)
            ->assertOk()
            ->collect('data.household_outcomes')
            ->keyBy('slot');

        $voucher = $extra->vouchers()->sole();
        $this->assertSame($first->id, $voucher->identity_id);
        $this->assertEquals(300, $voucher->amount);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $youth->vouchers()->pluck('identity_id')->all());

        foreach (array_keys($bsns) as $slot) {
            $award = collect($proposed[$slot]['outcomes'])->sole('fund_id', $extra->id);
            $this->assertSame($slot === 'child_1' ? 'eligible' : 'skipped', $award['status']);
            $this->assertSame($slot === 'child_1' ? null : 'unmet_criteria', $award['reason']);

            if ($slot === 'child_1') {
                $this->assertEquals(300, $award['total_amount']);
                $award['status'] = 'created';
            }

            $this->assertSame($award, collect($history[$slot]['outcomes'])->sole('fund_id', $extra->id));
        }
    }

    /**
     * Require a new preview when changing the youth fund's reference date increases a child's award.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdAwardsExcludeUnsupportedFundsAndRequireACurrentPreview(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $other = $this->makeTestOrganization($this->makeIdentity(), ['is_sponsor' => true]);
        $excluded = [
            $this->makeTestFund($other),
            $this->makeTestFund($sponsor)->changeState(Fund::STATE_PAUSED),
            $this->makeTestFund($sponsor, ['external' => true]),
            $this->makeTestFund($sponsor, [], ['vouchers_type' => FundConfig::VOUCHERS_TYPE_EXTERNAL]),
            $this->makeTestFund($sponsor, [], ['outcome_type' => FundConfig::OUTCOME_TYPE_PAYOUT]),
        ];

        foreach ($excluded as $fund) {
            $this->makeFundCriteria($fund, [$this->makeCriterion('given_name', '', '*')]);
        }

        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $this->householdAnswers($bsns));
        $youth->fund_config->forceFill(['partner_deny' => true])->save();

        $this
            ->apiFundRequestHouseholdPreviewRequest($request, $validator)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fund');

        $youth->fund_config->forceFill(['partner_deny' => false])->save();
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        foreach ($preview->assertJsonCount(4, 'members')->json('members') as $member) {
            $this->assertEqualsCanonicalizing([$adult->id, $youth->id], array_column($member['outcomes'], 'fund_id'));
        }

        $child = $preview->collect('members')->sole('slot', 'child_1');
        $this->assertEquals(100, collect($child['outcomes'])->sole('fund_id', $youth->id)['total_amount']);
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];
        $youth->fund_config->forceFill(['reference_date' => '2027-06-01'])->save();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preview_version');

        $this->assertTrue($request->refresh()->isPending());
        $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());
        $this->assertFalse($sponsor->profiles()->exists());
        $this->assertFalse($sponsor->voucher_passes()->exists());
        $this->assertFalse(Voucher::whereIn('fund_id', [$adult->id, $youth->id])->exists());
        $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());

        $fresh = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $child = $fresh->collect('members')->sole('slot', 'child_1');
        $outcomes = collect($child['outcomes'])->keyBy('fund_id');
        $this->assertSame('2027-01-01', $outcomes[$adult->id]['reference_date']);
        $this->assertSame('2027-06-01', $outcomes[$youth->id]['reference_date']);
        $this->assertEquals(335, $outcomes[$youth->id]['total_amount']);
        $approval['preview_version'] = $fresh->json('preview_version');
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $member = $request->members()->where('slot', 'child_1')->sole();
        $this->assertEquals(335, $member->vouchers->sole()->amount);
        $this->assertSame($youth->id, $member->vouchers->sole()->fund_id);
        $this->assertEquals(335, collect($member->outcomes['funds'])->sole('fund_id', $youth->id)['amount']);

        foreach ($excluded as $fund) {
            $this->assertFalse($fund->vouchers()->exists());
        }
    }

    /**
     * Reject invalid quantities only for matching formulas and issue the corrected number of product vouchers.
     *
     * @throws Throwable
     * @return void
     */
    public function testInvalidProductQuantityBlocksHouseholdAwardsUntilCorrected(): void
    {
        [
            'sponsor' => $sponsor,
            'adult' => $adult,
            'youth' => $youth,
            'validator' => $validator,
            'applicant' => $applicant,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $extra = $this->makeTestFund($sponsor, [], ['reference_date' => '2027-01-01']);
        $this->makeFundCriteria($extra, [$this->makeCriterion('given_name', '', '*')]);
        $extra->fund_formulas()->delete();
        $child = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_1']);
        $older = $this->makeIdentity($this->makeUniqueEmail(), $bsns['child_2']);
        $quantity = $this->makeCriteriaRecordType($sponsor, RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail()));

        $product = $this->makeTestProduct($provider, attributes: [
            'expire_at' => '2027-09-30',
            'unlimited_stock' => true,
        ]);

        $this->addProductToFund($extra, $product, true);

        $formula = $extra->fund_formula_products()->create([
            'product_id' => $product->id,
            'price' => 7,
            'record_type_key_multiplier' => $quantity->key,
        ]);

        $formula->conditions()->create([
            'record_type_id' => RecordType::where('key', 'birth_date')->sole()->id,
            'compare_as_completed_years' => true,
            'operator' => '<',
            'value' => '4',
        ]);

        $this->makeValidatedIdentityRecordForFund($older, $extra, $quantity->key, '101');
        $request = $this->submitAndAssignHousehold($adult, $applicant, $validator, $this->householdAnswers($bsns));

        foreach ([null, '0'] as $value) {
            if ($value !== null) {
                $this->makeValidatedIdentityRecordForFund($child, $extra, $quantity->key, $value);
            }

            $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
            $members = $preview->collect('members')->keyBy('slot');
            $ignored = collect($members['child_2']['outcomes'])->sole('fund_id', $extra->id);
            $this->assertSame('no_matching_formula', $ignored['reason']);
            $award = collect($members['child_1']['outcomes'])->sole('fund_id', $extra->id);

            $this->assertSame('skipped', $award['status']);
            $this->assertSame('no_units', $award['reason']);
        }

        $this->makeValidatedIdentityRecordForFund($child, $extra, $quantity->key, '2');
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $person = $preview->collect('members')->sole('slot', 'child_1');
        $award = collect($person['outcomes'])->sole('fund_id', $extra->id);
        $this->assertSame(2, $award['voucher_count']);
        $this->assertEquals(14, $award['total_amount']);
        $approval = ['preview_version' => $preview->json('preview_version'), 'print_requested' => false];

        foreach (['-1', '1.5', '101'] as $invalid) {
            $this->makeValidatedIdentityRecordForFund($child, $extra, $quantity->key, $invalid);

            $this
                ->apiFundRequestHouseholdPreviewRequest($request, $validator)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($quantity->key);

            $this
                ->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($quantity->key);

            $this->assertTrue($request->refresh()->isPending());
            $this->assertFalse($request->members()->whereNotNull('outcomes')->exists());
            $this->assertFalse($sponsor->profiles()->exists());
            $this->assertFalse($sponsor->voucher_passes()->exists());
            $this->assertFalse(Record::where('fund_request_id', $request->id)->exists());
            $this->assertFalse(Voucher::whereIn('fund_id', [$adult->id, $youth->id, $extra->id])->exists());
        }

        $this->makeValidatedIdentityRecordForFund($child, $extra, $quantity->key, '3');
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();
        $person = $preview->collect('members')->sole('slot', 'child_1');
        $award = collect($person['outcomes'])->sole('fund_id', $extra->id);
        $this->assertSame(3, $award['voucher_count']);
        $this->assertEquals(21, $award['total_amount']);
        $approval['preview_version'] = $preview->json('preview_version');
        $this->apiFundRequestHouseholdApproveRequest($request, $validator, $approval)->assertOk();
        $member = $request->members()->where('slot', 'child_1')->sole();
        $this->assertCount(3, $extra->vouchers);

        foreach ($extra->vouchers as $voucher) {
            $this->assertSame($member->id, $voucher->fund_request_member_id);
            $this->assertSame($child->id, $voucher->identity_id);
            $this->assertSame($product->id, $voucher->product_id);
            $this->assertEquals(7, $voucher->amount);
            $this->assertSame('2027-09-30', $voucher->expire_at->toDateString());
        }
    }
}
