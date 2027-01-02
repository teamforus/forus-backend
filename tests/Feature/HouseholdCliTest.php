<?php

namespace Tests\Feature;

use App\Console\Commands\Household\HouseholdConfiguration;
use App\Console\Commands\Household\HouseholdInspection;
use App\Console\Commands\Household\HouseholdRecordTypes;
use App\Enums\RecordValidationKey;
use App\Models\Fund;
use App\Models\FundCriterionRule;
use App\Models\RecordGroup;
use App\Models\RecordType;
use App\Services\FundRequest\HouseholdFormDefinition as Form;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesTestHouseholdApplications;
use Throwable;

class HouseholdCliTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestHouseholdApplications;

    /**
     * Report all conflicts together and only offer to add absent dependencies.
     *
     * @throws Throwable
     * @return void
     */
    public function testInspectionDistinguishesMissingRulesFromConflicts(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $criteria = $fund->criteria->keyBy('record_type_key');

        $criteria['birth_date']->update([
            'operator' => '<=',
            'value' => '01-01-2009',
            'compare_as_completed_years' => false,
        ]);

        $this->assertSame([], (new HouseholdInspection($fund->fresh()))->formErrors);

        $criteria['household_child_2_street']->fund_criterion_rules()->where('operator', '=')->delete();
        $criteria['household_partner_bsn']->fund_criterion_rules()->update(['value' => 'Nee']);
        $criteria['household_child_1_bsn']->fund_criterion_rules->first()->replicate()->save();
        $criteria['household_child_1_birth_date']->update(['operator' => '>=']);
        $criteria['given_name']->replicate()->save();

        $report = new HouseholdInspection($fund->fresh());

        $this->assertSame([
            'household_child_2_street' => [['household_child_2_has_different_address', '=', 'Ja']],
        ], $report->missingRules);

        $errors = collect($report->formErrors)->flatten()->implode("\n");

        $this->assertStringContainsString('household_partner_bsn', $errors);
        $this->assertStringContainsString('household_child_1_bsn', $errors);
        $this->assertStringContainsString('household_child_1_birth_date', $errors);
        $this->assertStringContainsString('given_name', $errors);
    }

    /**
     * Keep clearable profile fields mandatory even when their questions are absent.
     *
     * @throws Throwable
     * @return void
     */
    public function testInspectionChecksProfileDestinationsPresetsAndCapacity(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $types = (new HouseholdInspection($fund))->types;

        $fund->criteria()->where('record_type_key', 'family_name_prefix')->delete();
        $types['family_name_prefix']->update(['profile_records' => false]);
        $types['household_partner_bsn']->update(['validation_key' => null]);
        $types['household_partner_birth_date']->update(['validation_key' => 'city_name']);
        $types['given_name']->update(['validation_key' => null]);
        $types['household_partner_municipality_code']->record_type_options()->create(['value' => '0099']);
        $types[Form::CHILDREN_COUNT]->record_type_options()->where('value', '1')->delete();

        $report = new HouseholdInspection($fund->fresh());
        $errors = implode("\n", $report->formErrors['Record types']);

        $this->assertNull($report->capacity);
        $this->assertStringContainsString('given_name', implode("\n", $report->warnings['Record types']));
        $this->assertStringContainsString('family_name_prefix', $errors);
        $this->assertStringContainsString('household_partner_bsn', $errors);
        $this->assertStringContainsString('household_partner_birth_date', $errors);
        $this->assertStringContainsString('household_partner_municipality_code', $errors);

        $types[Form::CHILDREN_COUNT]->record_type_options()->where('value', '2')->delete();
        $this->assertSame(0, (new HouseholdInspection($fund->fresh()))->capacity);
    }

    /**
     * Block the template when the child count exceeds the available BSN fields.
     *
     * @throws Throwable
     * @return void
     */
    public function testMissingChildBsnRecordTypeBlocksTemplateCreation(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $this->prepareWaitingFund($fund);

        $count = RecordType::where('key', Form::CHILDREN_COUNT)->sole();
        $number = 3;
        $catalog = RecordType::where('key', 'like', 'household_child_%')->pluck('key');

        while ($catalog->contains("household_child_{$number}_bsn")) {
            $count->record_type_options()->create(['value' => (string) $number]);
            $number++;
        }

        $count->record_type_options()->create(['value' => (string) $number]);

        $plan = new HouseholdConfiguration(new HouseholdInspection($fund->fresh()), HouseholdConfiguration::REQUIRED);
        $this->assertStringContainsString("household_child_{$number}_bsn", implode("\n", $plan->conflicts));
    }

    /**
     * Create the record types for a new child slot and keep their names and options on a second run.
     *
     * @throws Throwable
     * @return void
     */
    public function testCreatesMissingHouseholdRecordTypesWithDutchNamesAndOptions(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $count = RecordType::where('key', Form::CHILDREN_COUNT)->sole();
        $catalog = RecordType::where('key', 'like', 'household_child_%')->pluck('key');
        $number = 2;

        do {
            $number++;
            $prefix = "household_child_{$number}_";
            $count->record_type_options()->create(['value' => (string) $number]);
        } while ($catalog->contains(fn (string $key) => str_starts_with($key, $prefix)));

        RecordType::where('key', 'gender')->sole()->update(['type' => RecordType::TYPE_STRING]);

        $municipality = RecordType::where('key', 'municipality_code')->sole();
        $option = $municipality->record_type_options()->where('value', '2020')->sole();
        $option->translateOrNew('nl')->fill(['name' => 'Arnhem'])->save();

        $fund->organization->municipality_code = '2020';
        $automatic = new HouseholdRecordTypes($fund, null);

        $this->assertArrayHasKey($prefix . 'street', $automatic->additions);
        $this->assertArrayNotHasKey($prefix . 'municipality_code', $automatic->additions);

        $fund->organization->municipality_code = null;

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '2')
            ->doesntExpectOutputToContain('gender')
            ->expectsConfirmation('Create the listed record types?', 'yes')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $bsn = RecordType::where('key', $prefix . 'bsn')->sole();
        $select = RecordType::where('key', $prefix . 'municipality_code')->sole();
        $address = RecordType::where('key', $prefix . 'has_different_address')->sole();

        $this->assertFalse(RecordType::where('key', $prefix . 'gender')->exists());
        $this->assertSame(RecordValidationKey::BSN, $bsn->validation_key);
        $this->assertSame(RecordType::CONTROL_TYPE_TEXT, $bsn->control_type);
        $this->assertSame("Burgerservicenummer van kind $number", $bsn->translate('nl')?->getAttribute('name'));
        $this->assertSame(RecordType::CONTROL_TYPE_CHECKBOX, $address->control_type);
        $this->assertSame(RecordType::CONTROL_TYPE_SELECT, $select->control_type);

        $this->assertEqualsCanonicalizing(
            $municipality->record_type_options->pluck('value')->all(),
            $select->record_type_options->pluck('value')->all(),
        );

        $copy = $select->record_type_options->sole('value', '2020');
        $this->assertSame('Arnhem', $copy->translate('nl')?->getAttribute('name'));

        $bsn->translateOrNew('nl')->fill(['name' => 'BSN kind'])->save();

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '2')
            ->expectsOutputToContain('No record types to add.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame('BSN kind', $bsn->refresh()->translate('nl')?->getAttribute('name'));
        $this->assertSame($copy->id, $select->record_type_options()->where('value', '2020')->sole()->id);
    }

    /**
     * Repair missing BSN settings and a Dutch name without accepting other changes to shared record types.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdCorrectionsRespectIndependentConfirmations(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $fund->update(['state' => Fund::STATE_WAITING]);
        $criteria = $fund->criteria->keyBy('record_type_key');
        $partner = $criteria['household_partner_bsn']->record_type;
        $child = $criteria['household_child_1_bsn'];
        $childType = $child->record_type;
        $initials = $criteria['initials'];

        $partner->update(['validation_key' => null, 'control_type' => RecordType::CONTROL_TYPE_NUMBER]);
        $partner->translateOrNew('nl')->fill(['name' => 'BSN partner'])->save();
        $childType->translations()->delete();
        $child->fund_criterion_rules()->delete();
        $child->delete();
        $initials->update(['optional' => true]);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Apply the required record type changes?', 'yes')
            ->expectsConfirmation('Apply the recommended record type changes?')
            ->expectsConfirmation('Apply these question corrections to the selected fund?')
            ->expectsOutputToContain('initials - Require an answer')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame(RecordValidationKey::BSN, $partner->refresh()->validation_key);
        $this->assertSame(RecordType::CONTROL_TYPE_NUMBER, $partner->control_type);
        $this->assertSame('BSN partner', $partner->translate('nl')?->getAttribute('name'));
        $this->assertSame(
            'Burgerservicenummer van kind 1',
            $childType->refresh()->translate('nl')?->getAttribute('name'),
        );
        $this->assertTrue($initials->refresh()->optional);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Apply the recommended record type changes?')
            ->expectsConfirmation('Apply these question corrections to the selected fund?', 'yes')
            ->expectsConfirmation('Show individual changes?')
            ->expectsConfirmation('Apply the proposed changes?')
            ->expectsOutputToContain('No additional changes applied.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertFalse($initials->refresh()->optional);
        $this->assertSame(RecordType::CONTROL_TYPE_NUMBER, $partner->refresh()->control_type);
        $this->assertFalse($fund->criteria()->where('record_type_key', 'household_child_1_bsn')->exists());
    }

    /**
     * Insert the missing child BSN before the birth date without replacing the answered question or its rules.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdTemplateRestoresQuestionOrderWithoutReplacingExistingQuestions(): void
    {
        ['adult' => $fund, 'applicant' => $applicant, 'sponsor' => $sponsor] = $this->makeHouseholdFixture();
        $criteria = $fund->criteria->keyBy('record_type_key');
        $bsn = $criteria['household_child_1_bsn'];
        $bsn->fund_criterion_rules()->delete();
        $bsn->delete();

        $birthDate = $criteria['household_child_1_birth_date'];
        $birthDate->update(['order' => 420, 'title' => 'Geboortedatum kind']);
        $rule = $birthDate->fund_criterion_rules()->sole();
        $request = $fund->makeFundRequest($applicant, [[
            'fund_criterion_id' => $birthDate->id,
            'value' => '01-02-2018',
        ]]);
        $answer = $request->records()->sole();

        $this->makeRecordTypeForKey($sponsor, 'income_level', RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $income = $fund->criteria()->create([
            ...$this->makeCriterion('income_level', '30000', '<='),
            'fund_criteria_step_id' => $birthDate->fund_criteria_step_id,
            'order' => 425,
        ]);

        $originalIncome = $income->refresh()->getAttributes();

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Continue anyway?', 'yes')
            ->expectsConfirmation('Show individual changes?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsOutputToContain('No changes needed.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $saved = Form::forFund($fund->refresh())->criteria;
        $childBsn = $saved['household_child_1_bsn'];
        $date = $saved['household_child_1_birth_date'];

        $this->assertSame(420, $childBsn->order);
        $this->assertSame(430, $date->order);
        $this->assertSame($birthDate->id, $date->id);
        $this->assertSame($birthDate->title, $date->title);
        $this->assertSame($birthDate->fund_criteria_step_id, $childBsn->fund_criteria_step_id);
        $this->assertSame($birthDate->fund_criteria_step_id, $date->fund_criteria_step_id);
        $this->assertSame($birthDate->fund_criteria_group_id, $childBsn->fund_criteria_group_id);
        $this->assertSame($birthDate->fund_criteria_group_id, $date->fund_criteria_group_id);
        $this->assertSame($rule->getAttributes(), $date->fund_criterion_rules->sole()->getAttributes());
        $this->assertSame($answer->getAttributes(), $request->records()->sole()->getAttributes());
        $this->assertSame($originalIncome, $saved['income_level']->getAttributes());
    }

    /**
     * Declining a plan leaves the form empty. Applying it twice keeps the same questions and rules.
     *
     * @throws Throwable
     * @return void
     */
    public function testConfirmedAdditionsPreserveSavedQuestionsAndGroups(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $this->prepareWaitingFund($fund);
        $settings = $fund->fund_config->getAttributes();

        RecordType::where('key', 'gender')->sole()->update(['type' => RecordType::TYPE_STRING]);

        $this
            ->artisan('household:cli')
            ->expectsQuestion('Fund ID or q to quit', (string) $fund->id)
            ->expectsQuestion('Select action', '1')
            ->doesntExpectOutputToContain('gender')
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Show individual additions?', 'yes')
            ->expectsOutputToContain('household_partner_bsn')
            ->expectsConfirmation('Apply the proposed changes?')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame($settings, $fund->fund_config->fresh()->getAttributes());
        $this->assertSame(0, $fund->criteria_steps()->count());
        $this->assertSame(0, $fund->criteria()->count());

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '1')
            ->expectsConfirmation('Show individual additions?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $required = Form::forFund($fund->refresh())->criteria;

        $this->assertFalse($fund->usesHouseholdForm());
        $this->assertEmpty(preg_grep('/gender$/', $required->keys()->all()));
        $this->assertFalse($required->has('household_child_2_house_letter'));
        $this->assertTrue($required->has('household_child_2_street'));

        $step = $required[Form::HAS_PARTNER]->step;
        $step->forceFill(['order' => 99])->save();

        $blocked = new HouseholdConfiguration(new HouseholdInspection($fund->fresh()), HouseholdConfiguration::FULL);
        $conflict = 'Place household_has_partner before household_partner_family_name_prefix manually.';
        $this->assertContains($conflict, $blocked->conflicts);

        $step->forceFill(['order' => 3])->save();

        $street = $required['household_child_1_street'];
        $street->update(['title' => 'Custom title', 'show_attachment' => true]);
        $street->fund_criterion_rules()->where('operator', '=')->delete();

        $retained = $street->fund_criterion_rules()->sole();
        $original = $street->fresh()->getAttributes();

        $shared = RecordGroup::create(['organization_id' => $fund->organization_id, 'title' => 'Shared', 'order' => 1]);
        $shared->record_group_record_types()->create(['record_type_key' => $street->record_type_key]);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Show individual additions?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsOutputToContain('No changes needed.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame($original, $street->fresh()->getAttributes());
        $this->assertTrue($street->fund_criterion_rules()->get()->contains($retained));

        $full = Form::forFund($fund->refresh())->criteria;

        $this->assertFalse($full->has('household_child_3_street'));
        $this->assertEmpty(preg_grep('/gender$/', $full->keys()->all()));
        $this->assertTrue($full['household_partner_family_name_prefix']->optional);
        $this->assertSame('18', $full['birth_date']->value);
        $this->assertSame('17', $full['household_child_2_birth_date']->max);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '4')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '4')
            ->expectsOutputToContain('No changes needed.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $report = new HouseholdInspection($fund->refresh());

        $this->assertArrayNotHasKey('fund', $report->assignments[$street->record_type_key]);
        $this->assertSame(1, $shared->record_group_record_types()->count());
        $this->assertNotEmpty($report->validatorGroups->where('fund_id', $fund->id));
    }

    /**
     * Preview the missing dependency alongside the order changes and preserve the existing question.
     *
     * @throws Throwable
     * @return void
     */
    public function testSmallRepairKeepsTheExistingQuestionAndRejectsAChangedPlan(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $fund->update(['state' => Fund::STATE_WAITING]);
        $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();

        $question = $fund->criteria()->where('record_type_key', 'household_partner_bsn')->sole();
        $question->fund_criterion_rules()->delete();

        $plan = new HouseholdConfiguration(new HouseholdInspection($fund->fresh()), HouseholdConfiguration::REQUIRED);
        $question->update(['title' => 'Partner BSN']);

        try {
            $plan->apply();
            $this->fail('Changing a saved question must invalidate the preview even when the additions match.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('configuration changed', $error->getMessage());
        }

        $this->assertFalse($question->fund_criterion_rules()->exists());

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '1')
            ->expectsOutputToContain('Missing rule on household_partner_bsn')
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '1')
            ->expectsConfirmation('Show individual changes?', 'yes')
            ->expectsOutputToContain('household_has_partner = Ja')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '1')
            ->expectsOutputToContain('Configuration is valid.')
            ->expectsQuestion('Select action', '5')
            ->expectsConfirmation('Enable household applications?')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame('Partner BSN', $question->refresh()->title);
        $this->assertSame(Form::HAS_PARTNER, $question->fund_criterion_rules()->sole()->record_type_key);
        $this->assertFalse($fund->fresh()->usesHouseholdForm());
    }

    /**
     * Roll back all template changes if a dependency cannot be saved.
     *
     * @throws Throwable
     * @return void
     */
    public function testConfigurationRollsBackIncompleteForms(): void
    {
        ['adult' => $fund] = $this->makeHouseholdFixture();
        $this->prepareWaitingFund($fund);

        FundCriterionRule::creating(static fn () => false);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Show individual additions?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsOutputToContain('No changes saved.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame(0, $fund->criteria_steps()->count());
        $this->assertSame(0, $fund->criteria_groups()->count());
        $this->assertSame(0, $fund->criteria()->count());
    }

    /**
     * Keep manually entered municipality codes when a sponsor sets a default after submission.
     *
     * @throws Throwable
     * @return void
     */
    public function testConfiguredFormSupportsHouseholdSubmissionAndApproval(): void
    {
        ['adult' => $fund, 'applicant' => $applicant, 'validator' => $validator, 'bsns' => $bsns] =
            $this->makeHouseholdFixture();

        $this->prepareWaitingFund($fund);
        $config = $fund->fund_config->getAttributes();

        RecordType::whereIn('key', ['municipality_code', 'household_partner_municipality_code'])
            ->update([
                'type' => RecordType::TYPE_STRING,
                'control_type' => RecordType::CONTROL_TYPE_TEXT,
            ]);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Show individual additions?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '5')
            ->expectsConfirmation('Enable household applications?', 'yes')
            ->expectsQuestion('Select action', '5')
            ->expectsOutputToContain('already enabled')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertSame(Fund::STATE_WAITING, $fund->refresh()->state);
        $config['allow_fund_request_household_profiles'] = 1;
        $this->assertSame($config, $fund->fund_config->getAttributes());

        $fund->changeState(Fund::STATE_ACTIVE);

        $answers = $this->householdAnswers($bsns, mailing: true, separatePartner: true);
        $answers['municipality_code'] = '0268';
        $answers['household_partner_municipality_code'] = '0363';

        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $fund->organization->forceFill(['municipality_code' => '2020'])->save();

        $review = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this->apiFundRequestHouseholdApproveRequest($request, $validator, [
            'preview_version' => $review->json('preview_version'),
            'print_requested' => false,
        ])->assertOk();

        $this->assertTrue($request->refresh()->isApproved());
        $this->assertCount(4, $request->members);

        foreach ($request->members as $member) {
            $this->assertNotNull($member->profile_id);
            $this->assertCount(1, $member->vouchers);
            $this->assertCount(1, $member->voucher_passes);

            $code = $member->profile->currentRecordsByType()->sole('record_type.key', 'municipality_code');
            $this->assertSame($member->slot === 'partner' ? '0363' : '0268', $code->value);
        }
    }

    /**
     * Both templates use the sponsor's code without adding municipality questions or validator fields.
     *
     * @throws Throwable
     * @return void
     */
    public function testSponsorMunicipalityCodeReplacesHouseholdQuestions(): void
    {
        [
            'adult' => $fund,
            'sponsor' => $sponsor,
            'applicant' => $applicant,
            'validator' => $validator,
        ] = $this->makeHouseholdFixture();

        $sponsor->forceFill(['municipality_code' => '2020'])->save();
        $report = new HouseholdInspection($fund->refresh());

        $this->assertArrayHasKey('Household questions', $report->formErrors);
        $this->assertTrue($report->criteria->has('municipality_code'));
        $this->postHouseholdAnswers($fund, $applicant, $this->householdAnswers())->assertUnprocessable();

        $this->prepareWaitingFund($fund);
        $sponsor->forceFill(['municipality_code' => 'invalid'])->save();
        $report = new HouseholdInspection($fund->refresh());
        $this->assertArrayHasKey('Record types', $report->formErrors);

        $sponsor->forceFill(['municipality_code' => '2020'])->save();

        foreach ([HouseholdConfiguration::REQUIRED, HouseholdConfiguration::FULL] as $template) {
            $inspection = new HouseholdInspection($fund->refresh());
            $this->assertEmpty(preg_grep('/_municipality_code$/', $inspection->types->keys()->all()));

            $plan = new HouseholdConfiguration($inspection, $template);
            $this->assertSame([], $plan->conflicts);
            $plan->apply();

            $definition = Form::forFund($fund->refresh());
            $this->assertSame('2020', $definition->municipalityCode);
            $this->assertEmpty(preg_grep('/municipality_code$/', $definition->criteria->keys()->all()));
        }

        $plan = new HouseholdConfiguration(new HouseholdInspection($fund), HouseholdConfiguration::VALIDATORS);
        $this->assertSame([], $plan->conflicts);
        $plan->apply();

        $report = new HouseholdInspection($fund->refresh());
        $this->assertSame(0, $report->ungrouped);

        $keys = $report->validatorGroups
            ->where('fund_id', $fund->id)
            ->pluck('record_group_record_types')
            ->collapse()
            ->pluck('record_type_key');

        $this->assertEmpty(preg_grep('/municipality_code$/', $keys->all()));

        $plan = new HouseholdConfiguration($report, HouseholdConfiguration::ENABLE);
        $this->assertSame([], $plan->conflicts);
        $plan->apply();

        $fund->refresh()->changeState(Fund::STATE_ACTIVE);

        $answers = $this->householdAnswers();
        unset($answers['municipality_code']);

        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $this->assertSame('2020', $fund->getTrustedRecordOfType($applicant, 'municipality_code')->value);
    }

    /**
     * Keep a configured partner question and use its answer for the partner's profile and a second fund.
     *
     * @throws Throwable
     * @return void
     */
    public function testHouseholdTemplatePreservesConfiguredPartnerGenderForProfileAndAward(): void
    {
        [
            'adult' => $fund,
            'sponsor' => $sponsor,
            'applicant' => $applicant,
            'validator' => $validator,
            'bsns' => $bsns,
        ] = $this->makeHouseholdFixture();

        $gender = RecordType::where('key', 'gender')->sole();
        $key = 'household_partner_gender';
        $type = $this->makeRecordTypeForKey($sponsor, $key, RecordType::TYPE_SELECT, RecordType::CONTROL_TYPE_SELECT);
        $type->record_type_options()->firstOrCreate(['value' => 'mannelijk']);

        $question = $fund->criteria()->create($this->makeCriterion($key, '', '*'));

        $question
            ->fund_criterion_rules()
            ->forceCreate([
                'record_type_key' => Form::HAS_PARTNER,
                'operator' => '=',
                'value' => RecordType::TYPE_BOOL_OPTION_YES,
            ]);

        $extra = $this->makeTestFund($sponsor);
        $this->makeFundCriteria($extra, [$this->makeCriterion('gender', 'mannelijk', '=')]);

        $plan = new HouseholdConfiguration(new HouseholdInspection($fund->refresh()), HouseholdConfiguration::FULL);
        $this->assertSame([], $plan->conflicts);
        $plan->apply();

        $criteria = $fund->refresh()->criteria->keyBy('record_type_key');
        $this->assertSame($question->id, $criteria[$key]->id);
        $this->assertFalse($criteria->has('gender'));
        $this->assertFalse($criteria->has('household_child_1_gender'));

        $answers = $this->householdAnswers(['partner' => $bsns['partner']]);
        $index = count($answers);

        $this
            ->postHouseholdAnswers($fund, $applicant, [...$answers, $key => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors("records.$index.value");

        $answers[$key] = 'mannelijk';
        $request = $this->submitAndAssignHousehold($fund, $applicant, $validator, $answers);
        $preview = $this->apiFundRequestHouseholdPreviewRequest($request, $validator)->assertOk();

        $this
            ->apiFundRequestHouseholdApproveRequest($request, $validator, [
                'preview_version' => $preview->json('preview_version'),
                'print_requested' => false,
            ])
            ->assertOk();

        $members = $request->members()->with(['profile', 'vouchers'])->get()->keyBy('slot');
        $records = $members['partner']->profile->currentRecordsByType();
        $this->assertSame('mannelijk', $records[$gender->id]->value);

        $this->assertEqualsCanonicalizing(
            [$fund->id, $extra->id],
            $members['partner']->vouchers->pluck('fund_id')->all(),
        );

        $this->assertSame($fund->id, $members['applicant']->vouchers->sole()->fund_id);
    }

    /**
     * Require a separate confirmation before changing a fund with a pending application.
     *
     * @throws Throwable
     * @return void
     */
    public function testChangingAnActiveFundWithApplicationsRequiresExtraConfirmation(): void
    {
        ['adult' => $fund, 'applicant' => $applicant] = $this->makeHouseholdFixture();
        $this->postHouseholdAnswers($fund, $applicant, $this->householdAnswers())->assertSuccessful();
        $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '5')
            ->expectsOutputToContain('The fund state is active.')
            ->expectsOutputToContain('Existing applications or answers')
            ->expectsConfirmation('Continue anyway?')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertFalse($fund->fresh()->usesHouseholdForm());

        $fund->changeState(Fund::STATE_WAITING);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '4')
            ->expectsOutputToContain('Existing applications or answers')
            ->expectsConfirmation('Continue anyway?', 'yes')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '5')
            ->expectsConfirmation('Continue anyway?', 'yes')
            ->expectsConfirmation('Enable household applications?', 'yes')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertTrue($fund->fresh()->usesHouseholdForm());
        $this->assertSame(1, $fund->fund_requests()->count());
        $this->assertTrue(RecordGroup::where('fund_id', $fund->id)->exists());
    }

    /**
     * Block activation for overlapping periods, partner restrictions and disabled pass allocation.
     *
     * @throws Throwable
     * @return void
     */
    public function testActivationChecksRelatedFundsAndPassTriggersBeforeOpening(): void
    {
        ['adult' => $fund, 'youth' => $youth, 'sponsor' => $sponsor, 'youthType' => $type] =
            $this->makeHouseholdFixture();

        $fund->update(['state' => Fund::STATE_WAITING, 'start_date' => today()->addDay()]);

        $fund->fund_config->forceFill([
            'allow_fund_request_household_profiles' => false,
            'allow_direct_requests' => false,
        ])->save();

        $youth->fund_config->forceFill([
            'allow_fund_request_household_profiles' => true,
            'partner_deny' => true,
        ])->save();

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '5')
            ->expectsOutputToContain('allow_direct_requests')
            ->expectsOutputToContain("Household funds #$youth->id")
            ->expectsOutputToContain('Partner check enabled')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $this->assertFalse($fund->fresh()->usesHouseholdForm());

        $fund->fund_config->forceFill(['allow_direct_requests' => true])->save();

        $youth->fund_config->forceFill([
            'allow_fund_request_household_profiles' => false,
            'partner_deny' => false,
        ])->save();

        $sponsor->forceFill(['allow_voucher_passes' => false])->save();
        $type->funds()->updateExistingPivot($youth->id, ['auto_allocate' => false]);

        $report = new HouseholdInspection($fund->fresh());
        $this->assertSame(["#$fund->id $fund->name"], array_values($report->passes));

        $blocked = new HouseholdConfiguration($report, HouseholdConfiguration::ENABLE);
        $this->assertStringContainsString('Enable sponsor passes', implode("\n", $blocked->conflicts));

        $sponsor->forceFill(['allow_voucher_passes' => true])->save();
        $plan = new HouseholdConfiguration(new HouseholdInspection($fund->fresh()), HouseholdConfiguration::ENABLE);
        $this->assertSame([], $plan->conflicts);

        $type->funds()->updateExistingPivot($youth->id, ['auto_allocate' => true]);

        try {
            $plan->apply();
            $this->fail('The new pass trigger was missing from the confirmed preview.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('configuration changed', $error->getMessage());
        }

        $this->assertFalse($fund->fresh()->usesHouseholdForm());
    }

    /**
     * Add individual questions for ages 0 to 17 once and keep the sponsor's existing question.
     *
     * @throws Throwable
     * @return void
     */
    public function testSecondaryFundAddsMissingIndividualCriteriaWithCompletedYearLimitsOnlyOnce(): void
    {
        ['youth' => $fund] = $this->makeHouseholdFixture();
        $this->prepareWaitingFund($fund);
        $name = $fund->criteria()->create([...$this->makeCriterion('given_name', '', '*'), 'title' => 'First name']);

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '6')
            ->expectsQuestion('Minimum age (optional)', '0')
            ->expectsQuestion('Maximum age (optional)', '17')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '6')
            ->expectsOutputToContain('No changes needed.')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        $criteria = $fund->refresh()->criteria;
        $this->assertFalse($fund->usesHouseholdForm());

        $this->assertEqualsCanonicalizing(
            array_diff(Form::MEMBER_FIELDS, ['gender']),
            $criteria->pluck('record_type_key')->all(),
        );

        $this->assertSame('First name', $name->fresh()->title);
        $this->assertEqualsCanonicalizing([
            'initials', 'family_name_prefix', 'house_letter', 'house_number_addition',
        ], $criteria->where('optional', true)->pluck('record_type_key')->all());

        $birthDate = $criteria->sole('record_type_key', 'birth_date');
        $this->assertTrue($birthDate->compare_as_completed_years);
        $this->assertSame('>=', $birthDate->operator);
        $this->assertSame('0', $birthDate->value);
        $this->assertSame('17', $birthDate->max);
    }

    /**
     * Keep the sponsor's income question and its conditional attachment when adding and enabling the form.
     *
     * @throws Throwable
     * @return void
     */
    public function testConfigurationPreservesAdditionalApplicantQuestions(): void
    {
        ['adult' => $fund, 'sponsor' => $sponsor] = $this->makeHouseholdFixture();
        $this->prepareWaitingFund($fund);

        $this->makeRecordTypeForKey($sponsor, 'income_level', RecordType::TYPE_NUMBER, RecordType::CONTROL_TYPE_NUMBER);
        $this->makeRecordTypeForKey($sponsor, 'income_details', RecordType::TYPE_STRING, RecordType::CONTROL_TYPE_TEXT);

        $step = $fund->criteria_steps()->forceCreate(['title' => 'Income', 'order' => 40]);
        $group = $fund->criteria_groups()->forceCreate(['title' => 'Details', 'order' => 50, 'required' => false]);
        $location = ['fund_criteria_step_id' => $step->id, 'fund_criteria_group_id' => $group->id];

        $income = $fund->criteria()->create([
            ...$location,
            ...$this->makeCriterion('income_level', '30000', '<='),
            'order' => 1,
        ]);

        $details = $fund->criteria()->create([
            ...$location,
            ...$this->makeCriterion('income_details', '', '*'),
            'order' => 2,
            'optional' => true,
            'show_attachment' => true,
            'label' => 'Details',
        ]);

        $rule = $details->fund_criterion_rules()->forceCreate([
            'record_type_key' => 'income_level',
            'operator' => '>',
            'value' => '0',
        ]);

        $rule->forceFill(['record_type_key' => 'family_name_prefix', 'operator' => '=', 'value' => 'van'])->save();
        $report = new HouseholdInspection($fund->fresh());
        $required = new HouseholdConfiguration($report, HouseholdConfiguration::REQUIRED);

        $this->assertContains('Missing source family_name_prefix for income_details.', $required->conflicts);
        $this->assertSame([], (new HouseholdConfiguration($report, HouseholdConfiguration::FULL))->conflicts);

        $rule->forceFill(['record_type_key' => 'income_level', 'operator' => '>', 'value' => '0'])->save();

        $original = [$income->fresh(), $details->fresh(), $rule->fresh(), $step->fresh(), $group->fresh()];

        $this
            ->artisan('household:cli', ['fund' => $fund->id])
            ->expectsQuestion('Select action', '1')
            ->expectsOutputToContain('<= 30000, required')
            ->expectsQuestion('Select action', '3')
            ->expectsQuestion('Select template', '2')
            ->expectsConfirmation('Show individual additions?')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '4')
            ->expectsConfirmation('Apply the proposed changes?', 'yes')
            ->expectsQuestion('Select action', '5')
            ->expectsConfirmation('Enable household applications?', 'yes')
            ->expectsQuestion('Select action', 'q')
            ->assertSuccessful();

        foreach ($original as $model) {
            $this->assertSame($model->getAttributes(), $model->fresh()->getAttributes());
        }

        $this->assertTrue($fund->refresh()->usesHouseholdForm());
        $this->assertSame(1, $details->fund_criterion_rules()->count());

        $report = new HouseholdInspection($fund);
        $this->assertArrayNotHasKey('fund', $report->assignments['income_level'] ?? []);
        $this->assertArrayNotHasKey('fund', $report->assignments['income_details'] ?? []);

        $income->delete();
        $blocked = new HouseholdConfiguration(new HouseholdInspection($fund->fresh()), HouseholdConfiguration::ENABLE);
        $this->assertStringContainsString('income_details', implode("\n", $blocked->conflicts));
    }

    /**
     * @param Fund $fund
     * @return void
     */
    private function prepareWaitingFund(Fund $fund): void
    {
        $fund->update(['state' => Fund::STATE_WAITING]);
        $fund->fund_config->forceFill(['allow_fund_request_household_profiles' => false])->save();

        foreach ($fund->criteria as $criterion) {
            $criterion->fund_criterion_rules()->delete();
        }

        $fund->criteria()->delete();
        $fund->criteria_groups()->delete();
        $fund->criteria_steps()->delete();
        $fund->refresh();
    }
}
