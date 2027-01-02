<?php

namespace App\Console\Commands\Household;

use App\Enums\RecordValidationKey as Preset;
use App\Helpers\RecordDate;
use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundCriterion;
use App\Models\FundCriterionRule;
use App\Models\FundRequestRecord;
use App\Models\Prevalidation;
use App\Models\RecordGroup;
use App\Models\RecordType;
use App\Modules\VoucherPass\Services\VoucherPassService;
use App\Scopes\Builders\FundQuery;
use App\Services\FundRequest\HouseholdFormDefinition as Form;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class HouseholdInspection
{
    public array $formErrors = [];
    public array $activationErrors = [];
    public array $usageWarnings = [];
    public int $ruleCount;
    public array $warnings = [];
    public array $missing = [];
    public array $additional = [];
    public array $passes = [];
    public int $ungrouped = 0;
    public ?int $capacity = null;
    public array $questions;
    public array $missingRules = [];
    public array $invalidSources = [];
    public array $typeCorrections = [];
    public array $criterionCorrections = [];
    public array $assignments = [];
    public array $positions = [];

    /** @var Collection<string, FundCriterion> */
    public Collection $criteria;

    /** @var Collection<string, RecordType> */
    public Collection $types;

    /** @var Collection<int, RecordGroup> */
    public Collection $validatorGroups;

    /**
     * Inspect the current configuration without resolving an applicant or issuing awards.
     *
     * @param Fund $fund
     * @param bool $individual
     */
    public function __construct(public readonly Fund $fund, bool $individual = false)
    {
        $fund->loadMissing([
            'organization', 'fund_config.implementation', 'criteria_steps', 'criteria_groups',
            'criteria.fund_criterion_rules' => static fn (HasMany $rules) => $rules->without('record_type'),
        ]);

        $this->criteria = $fund->criteria->keyBy('record_type_key');
        $this->ruleCount = $fund->criteria->sum(fn (FundCriterion $item) => $item->fund_criterion_rules->count());
        $this->checkUsage($fund);

        if ($individual) {
            $this->validatorGroups = collect();

            $fields = array_diff(Form::MEMBER_FIELDS, ['gender']);
            $questions = Form::expectedQuestions(['applicant'], $fund->organization?->municipality_code);
            $this->questions = Arr::only($questions, $fields);
            $this->loadTypes();

            foreach ($this->questions as $key => $question) {
                if (!$this->criteria->has($key)) {
                    $this->inspectType($key, $question, false, false);
                }
            }

            return;
        }

        $this->inspectQuestions();
        $this->inspectValidatorGroups();

        if (!$this->formErrors && !$this->missing) {
            try {
                Form::forFund($fund);
            } catch (ValidationException $error) {
                $this->formErrors['Household questions'][] = collect($error->errors())->flatten()->first();
            }
        }

        $this->inspectFund();

        if ($fund->organization) {
            $this->inspectAllocation();
        }

        foreach ($this->usageWarnings as $warning) {
            $this->warnings['Fund settings'][] = $warning;
        }

        if (!$this->activationErrors && !Form::isSupportedFund($fund)) {
            $this->activationErrors['Fund settings'][] = 'The fund does not support household applications.';
        }
    }

    /**
     * Warn staff before changing a fund that has opened or already has activity.
     *
     * @param Fund $fund
     * @return void
     */
    private function checkUsage(Fund $fund): void
    {
        if (!$fund->isWaiting()) {
            $this->usageWarnings[] = "The fund state is $fund->state.";
        }

        if (!$fund->criteriaIsEditable()) {
            $this->usageWarnings[] = 'The dashboard does not allow criteria changes in this state.';
        }

        if (
            $fund->fund_requests()->exists() ||
            FundRequestRecord::whereIn('fund_criterion_id', $fund->criteria->modelKeys())->exists()
        ) {
            $this->usageWarnings[] = 'Existing applications or answers reference this fund.';
        }

        if (
            $fund->vouchers()->exists() ||
            $fund->prevalidation_requests()->exists() ||
            Prevalidation::withTrashed()->where('fund_id', $fund->id)->exists()
        ) {
            $this->usageWarnings[] = 'The fund already has vouchers or prevalidations.';
        }
    }

    /**
     * Check the entry fund before it opens, including any overlap with an existing household fund.
     *
     * @return void
     */
    private function inspectFund(): void
    {
        $fund = $this->fund;
        $sponsor = $fund->organization;
        $config = $fund->fund_config;

        if (!$sponsor) {
            $this->activationErrors['Sponsor settings'][] = 'The fund has no sponsor.';
        } else {
            foreach (['is_sponsor', 'bsn_enabled', 'allow_profiles'] as $key) {
                if (!$sponsor->$key) {
                    $this->activationErrors['Sponsor settings'][] = "Enable $key for the sponsor.";
                }
            }

            $validators = $fund->employees_validators()->pluck('employees.id');
            $default = $fund->default_validator_employee_id;

            if ($validators->isEmpty()) {
                $this->activationErrors['Sponsor settings'][] = 'Assign at least one validator.';
            } elseif ($default && !$validators->contains($default)) {
                $this->warnings['Sponsor settings'][] = 'The default employee cannot validate this fund.';
            }
        }

        if (!$config) {
            $this->activationErrors['Fund settings'][] = 'The fund configuration is missing.';

            return;
        }

        if (!$fund->start_date || !$fund->end_date || $fund->start_date->gt($fund->end_date)) {
            $this->activationErrors['Fund settings'][] = 'Set a valid application period.';
        } elseif ($sponsor) {
            $ids = $sponsor
                ->funds()
                ->whereKeyNot($fund->id)
                ->whereRelation('fund_config', 'allow_fund_request_household_profiles', true)
                ->whereDate('start_date', '<=', $fund->end_date)
                ->whereDate('end_date', '>=', $fund->start_date)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $overlap = $ids->implode(', #');
                $this->activationErrors['Fund settings'][] = "Household funds #$overlap overlap this period.";
            }
        }

        $requirements = [
            'Mark the fund as configured.' => $fund->isConfigured(),
            'Enable allow_fund_requests.' => $config->allow_fund_requests,
            'Enable allow_direct_requests.' => $config->allow_direct_requests,
            'Link the fund to a webshop.' => $config->implementation,
            'Use an internal fund.' => !$fund->external,
            'Disable automatic approval.' => !$fund->auto_requests_validation,
            'Disable partner denial.' => !$config->partner_deny,
            'Disable the backoffice partner check.' => !$sponsor || !$fund->checksPartnerBackoffice(),
            'Use voucher outcomes.' => $config->outcome_type === FundConfig::OUTCOME_TYPE_VOUCHER,
            'Use internal vouchers.' => $config->vouchers_type === FundConfig::VOUCHERS_TYPE_INTERNAL,
        ];

        foreach ($requirements as $message => $valid) {
            if (!$valid) {
                $this->activationErrors['Fund settings'][] = $message;
            }
        }

        if (!$config->reference_date) {
            $this->warnings['Fund settings'][] = 'Age checks use the current date. No fixed reference date is set.';
        }

        if (!$fund->usesHouseholdForm() && $fund->blocksOrdinaryApplication()) {
            $this->warnings['Fund settings'][] = 'Household questions block ordinary applications.';
        }
    }

    /**
     * @return void
     */
    private function loadTypes(): void
    {
        $this->types = RecordType::query()
            ->whereIn('key', ['municipality_code', ...array_keys($this->questions), ...$this->criteria->keys()])
            ->with(['record_type_options', 'translations'])
            ->get()
            ->keyBy('key');
    }

    /**
     * Derive the expected questions from the catalog, even when the form is empty.
     *
     * @return void
     */
    private function inspectQuestions(): void
    {
        $fund = $this->fund;

        $byKey = $fund->criteria->groupBy('record_type_key');
        $slots = HouseholdRecordTypes::memberSlots($fund);

        if ($slots === null) {
            $this->formErrors['Record types'][] = Form::CHILDREN_COUNT . ' needs consecutive options starting at 0.';
            $slots = ['applicant', 'partner'];

            foreach ($byKey->keys() as $key) {
                if (preg_match('/^household_(child_[1-9]\d*)_/', $key, $match)) {
                    $slots[] = $match[1];
                }
            }
        } else {
            $this->capacity = count($slots) - 2;
        }

        $code = $fund->organization?->municipality_code;
        $this->questions = Form::expectedQuestions(array_values(array_unique($slots)), $code);
        $this->loadTypes();

        $municipality = $this->types->get('municipality_code');

        if ($code !== null && !Form::validMunicipalityCode($municipality, $code, $fund->organization_id)) {
            $this->formErrors['Record types'][] = 'Check the sponsor code and municipality_code settings.';
        }

        $gender = $byKey->keys()->contains(fn (string $key) => ($this->questions[$key]['field'] ?? '') === 'gender');

        foreach ($byKey as $key => $entries) {
            $criterion = $this->criteria->get($key);
            $step = $fund->criteria_steps->find($criterion->fund_criteria_step_id);
            $group = $fund->criteria_groups->find($criterion->fund_criteria_group_id);

            $criterion->setRelation('record_type', $this->types->get($key));
            $this->positions[$key] = [$step?->order ?? 1000, $group?->order, $criterion->order];

            if ($entries->count() > 1) {
                $ids = $entries->pluck('id')->implode(', #');
                $this->formErrors['Household questions'][] = "Duplicate $key questions #$ids.";
            }

            if (
                ($criterion->fund_criteria_step_id && !$step) ||
                ($criterion->fund_criteria_group_id && (!$step || !$group))
            ) {
                $this->formErrors['Household questions'][] = "Check the step and group for $key.";
            }
        }

        $this->additional = array_diff_key($this->criteria->all(), $this->questions);

        foreach ($this->questions as $key => $question) {
            ['field' => $field, 'slot' => $slot] = $question;
            $optional = in_array($field, Form::OPTIONAL_FIELDS, true);
            $criterion = $this->criteria->get($key);

            if (!$criterion && $this->capacity === null && str_starts_with($slot, 'child_')) {
                continue;
            }

            $destination = $slot === 'mailing' || in_array($key, Form::MEMBER_FIELDS, true);
            $mapped = $destination && ($field !== 'gender' || $gender);

            if ($field === 'gender' && !$criterion && !$mapped) {
                continue;
            }

            $this->inspectType($key, $question, !$criterion && $optional, $mapped);

            if (!$criterion && !$optional) {
                $this->missing['Household questions'][] = "Missing question $key.";
            }
        }

        $municipalityKeys = [];

        foreach ($this->criteria as $key => $criterion) {
            $question = $this->questions[$key] ?? null;

            if (!$question) {
                if ($code !== null && preg_match('/^(household_(partner|child_\d+)_)?municipality_code$/', $key)) {
                    $municipalityKeys[] = $key;

                    continue;
                }

                $this->inspectType($key, null, false, false);
            }

            $this->inspectCriterion($criterion, $question);
            $this->inspectRules($criterion, $question['rules'] ?? null);

            if ($byKey->get($key)->count() > 1) {
                unset($this->criterionCorrections[$key]);
            }
        }

        if (!$municipalityKeys) {
            return;
        }

        $answered = $fund->criteria()
            ->whereIn('record_type_key', $municipalityKeys)
            ->has('fund_request_record')
            ->exists();

        if ($answered || !$fund->criteriaIsEditable()) {
            $reason = $answered
                ? 'You cannot remove municipality questions that already have answers.'
                : 'The fund criteria are locked.';

            $this->formErrors['Household questions'][] = "$reason Clear the sponsor’s municipality code " .
                'to keep manual entry or contact support.';

            return;
        }

        foreach ($municipalityKeys as $key) {
            $this->formErrors['Household questions'][] = "Remove $key. The sponsor supplies this code.";
        }
    }

    /**
     * Some optional questions still need a profile field to clear a previous address or name.
     *
     * @param string $key
     * @param array|null $question
     * @param bool $unused
     * @param bool $destination
     * @return void
     */
    private function inspectType(string $key, ?array $question, bool $unused, bool $destination): void
    {
        $type = $this->types->get($key);
        $field = $question['field'] ?? null;
        $base = $this->types->get($field);
        $expected = $question ? Form::expectedType($question, $type, $base) : $type?->type;
        $raw = $type?->getRawOriginal('validation_key');
        $actual = $raw === null ? null : Preset::tryFrom($raw);

        $problem = !$question && !Form::allowsAdditionalQuestion($key, $actual)
            ? 'Reserved household or BSN field'
            : HouseholdRecordTypes::typeProblem($type, $expected, $this->fund->organization_id);

        $invalidDestination = $destination && ($problem || !$type->profile_records);
        $control = $question ? HouseholdRecordTypes::controlFor($expected) : null;
        $preset = $question ? HouseholdRecordTypes::presetFor($field) : null;

        if (!$problem && $question && $type->criteria) {
            if (blank($type->translate('nl')?->getAttribute('name'))) {
                $group = $this->criteria->has($key) || filled($type->name) ? 'recommended' : 'required';
                $name = HouseholdRecordTypes::nameFor($field, $question['slot']);
                $this->typeCorrections[$key][$group]['name_nl'] = $name;
                $this->warnings['Record types'][] = "$key - Missing Dutch name. Use action 3 to add it.";
            }

            if ($actual === null && $preset) {
                $group = $preset === Preset::BSN ? 'required' : 'recommended';
                $this->typeCorrections[$key][$group]['validation_key'] = $preset->value;
            }

            if ($type->control_type !== $control) {
                $group = $control === RecordType::CONTROL_TYPE_CHECKBOX ? 'required' : 'recommended';
                $this->typeCorrections[$key][$group]['control_type'] = $control;
            }
        }

        $problem ??= HouseholdRecordTypes::questionProblem($type, $field, $base);

        if ($invalidDestination || (!$unused && $problem)) {
            $this->formErrors['Record types'][] = "$key - " . ($problem ?? 'Enable profile storage');
        }

        if ($problem) {
            $this->invalidSources[$key] = "$key - $problem";
        }

        if ($problem || !$question || $unused) {
            return;
        }

        if ($actual !== $preset) {
            $this->warnings['Record types'][] = "$key - Expected preset " . ($preset?->value ?? 'none') .
                ', found ' . ($raw ?? 'none') . '.';
        }

        if ($type->control_type !== $control) {
            $this->warnings['Record types'][] = "$key - Expected $control, found $type->control_type.";
        }
    }

    /**
     * Check saved questions without imposing template settings on the sponsor's own questions.
     *
     * @param FundCriterion $criterion
     * @param array|null $question
     * @return void
     */
    private function inspectCriterion(FundCriterion $criterion, ?array $question): void
    {
        $type = $criterion->record_type;

        if (!$type) {
            return;
        }

        $field = $question['field'] ?? null;
        $optional = !$question || in_array($field, Form::OPTIONAL_FIELDS, true);
        $key = $criterion->record_type_key;
        $checkbox = ($question['type'] ?? null) === RecordType::TYPE_BOOL;
        $control = $checkbox || $key === Form::CHILDREN_COUNT;
        $years = $criterion->compare_as_completed_years;
        $errors = [];

        if (!$optional && $criterion->optional !== $control) {
            $errors[] = $control ? 'Make the answer optional' : 'Require an answer';

            if (!isset($this->invalidSources[$key]) || isset($this->typeCorrections[$key])) {
                $this->criterionCorrections[$key] = $control;
            }
        }

        if ($criterion->fill_type === FundCriterion::FILL_TYPE_PREFILL) {
            $errors[] = 'Disable BRP prefill';
        }

        if (!in_array($criterion->operator, $type->getOperators(), true)) {
            $errors[] = 'Operator ' . implode(', ', $type->getOperators());
        }

        if (($control || $field === 'bsn') && $criterion->operator !== '*') {
            $errors[] = 'Use operator *';
        }

        if ($checkbox && $criterion->value !== RecordType::TYPE_BOOL_OPTION_YES) {
            $errors[] = 'Use checkbox value ' . RecordType::TYPE_BOOL_OPTION_YES;
        }

        if ($field === 'birth_date') {
            $child = str_starts_with($question['slot'], 'child_');

            if (!Form::hasValidBirthDateBounds($criterion, $child) || !$this->validRange($criterion)) {
                $errors[] = $child ? 'Valid upper age bound' : 'Valid lower age bound';
            }
        } elseif ($years && !$type->isTypeDate()) {
            $errors[] = 'Completed years only for dates';
        } elseif ($type->isTypeDate() || $type->type === RecordType::TYPE_NUMBER) {
            if (!$this->validRange($criterion)) {
                $errors[] = 'Valid comparison and range';
            }
        } elseif ($criterion->operator !== '*') {
            if (blank($criterion->value)) {
                $errors[] = 'Operand required';
            } elseif (
                in_array($type->type, [RecordType::TYPE_SELECT, RecordType::TYPE_SELECT_NUMBER], true) &&
                !$type->record_type_options->containsStrict('value', $criterion->value)
            ) {
                $errors[] = 'Existing select option';
            }
        }

        if ($errors) {
            $section = $question ? 'Household questions' : 'Additional questions';
            $this->formErrors[$section][] = "$key - " . implode(', ', $errors);
        }
    }

    /**
     * Reject impossible ranges, including a strict comparison at the only permitted value.
     *
     * @param FundCriterion $criterion
     * @return bool
     */
    private function validRange(FundCriterion $criterion): bool
    {
        $bounds = [];

        foreach (['min', 'max', 'value'] as $name) {
            $raw = $criterion->$name;

            if (($name === 'value' && $criterion->operator === '*') || blank($raw)) {
                continue;
            }

            $bounds[$name] = match (true) {
                $criterion->compare_as_completed_years => ctype_digit((string) $raw) ? (int) $raw : null,
                $criterion->record_type->isTypeDate() => RecordDate::parse($raw)?->format('Ymd'),
                default => is_numeric($raw) ? (float) $raw : null,
            };

            if ($bounds[$name] === null) {
                return false;
            }
        }

        $min = $bounds['min'] ?? ($criterion->compare_as_completed_years ? 0 : -INF);
        $max = $bounds['max'] ?? INF;
        $value = $bounds['value'] ?? null;

        return $min <= $max && match ($criterion->operator) {
            '*' => true,
            '=' => $value !== null && $min <= $value && $value <= $max,
            '<', '<=' => $value !== null && ($criterion->operator === '<' ? $min < $value : $min <= $value),
            '>', '>=' => $value !== null && ($criterion->operator === '>' ? $max > $value : $max >= $value),
            default => false,
        };
    }

    /**
     * Only missing template rules can be added. Leave sponsor conditions unchanged.
     *
     * @param FundCriterion $criterion
     * @param array|null $rules
     * @return void
     */
    private function inspectRules(FundCriterion $criterion, ?array $rules): void
    {
        $key = $criterion->record_type_key;
        $expected = array_column($rules ?? [], null, 0);
        $actual = $criterion->fund_criterion_rules->groupBy('record_type_key');

        foreach ($actual as $source => $entries) {
            foreach ($entries as $rule) {
                $tuple = [$source, $rule->operator, $rule->value];

                $valid = $rules === null
                    ? $source !== $key && $this->validApplicantRule($rule)
                    : $entries->count() === 1 && !$rule->compare_as_completed_years &&
                        ($expected[$source] ?? null) === $tuple;

                if (!$valid) {
                    $reason = match (true) {
                        $rules === null => 'Invalid condition',
                        $entries->count() > 1 => 'Duplicate condition',
                        isset($expected[$source]) => 'Expected ' . implode(' ', $expected[$source]),
                        default => 'Unexpected condition',
                    };

                    $found = implode(' ', $tuple);
                    $this->formErrors['Dependencies'][] = "$key rule #$rule->id - $reason, found $found.";
                }
            }

            if (!$this->criteria->has($source)) {
                $this->missing['Dependencies'][] = "$key needs the question $source.";
            } elseif ($this->positions[$source] >= $this->positions[$key]) {
                $this->warnings['Dependencies'][] = "Place $source before $key.";
            }
        }

        foreach (array_diff_key($expected, $actual->all()) as $rule) {
            $this->missingRules[$key][] = $rule;
            $this->missing['Dependencies'][] = "Missing rule on $key - " . implode(' ', $rule);
        }
    }

    /**
     * Check the condition against the source question without prescribing a particular value.
     *
     * @param FundCriterionRule $rule
     * @return bool
     */
    private function validApplicantRule(FundCriterionRule $rule): bool
    {
        $type = $this->types->get($rule->record_type_key);

        if (!$type) {
            return false;
        }

        $ordered = $type->isTypeNumeric() || $type->isTypeDate();
        $operators = $ordered ? ['=', '!=', '<', '<=', '>', '>='] : ['=', '!='];

        if (!in_array($rule->operator, $operators, true)) {
            return false;
        }

        $value = $rule->value;

        return match (true) {
            $rule->compare_as_completed_years => $type->isTypeDate() && ctype_digit($value),
            $type->isTypeDate() => RecordDate::parse($value) !== null,
            $type->isTypeNumeric() => is_numeric($value),
            $type->type === RecordType::TYPE_SELECT => $type->record_type_options->containsStrict('value', $value),
            $type->type === RecordType::TYPE_BOOL => in_array($value, array_column($type->getOptions(), 'value'), true),
            default => true,
        };
    }

    /**
     * Exclude inherited assignments and sponsor questions from the fields the CLI can group.
     *
     * @return void
     */
    private function inspectValidatorGroups(): void
    {
        $fund = $this->fund;

        $this->validatorGroups = RecordGroup::query()
            ->where(['organization_id' => null, 'fund_id' => null])
            ->orWhere(['organization_id' => $fund->organization_id, 'fund_id' => null])
            ->orWhere(['organization_id' => $fund->organization_id, 'fund_id' => $fund->id])
            ->with('record_group_record_types')
            ->orderBy('id')
            ->get();

        foreach ($this->validatorGroups as $group) {
            $scope = $group->fund_id ? 'fund' : ($group->organization_id ? 'sponsor' : 'global');

            foreach ($group->record_group_record_types as $entry) {
                $this->assignments[$entry->record_type_key][$scope][] = $group->id;
            }
        }

        $this->ungrouped = count(array_diff_key($this->criteria->all(), $this->assignments, $this->additional));
    }

    /**
     * Check approval blockers and show only pass triggers that can apply when the entry fund opens.
     *
     * @return void
     */
    private function inspectAllocation(): void
    {
        $fund = $this->fund;
        $sponsor = $fund->organization;
        $query = FundQuery::whereIsInternalConfiguredAndActive($sponsor->funds());

        /** @var ModelCollection<int, Fund> $candidates */
        $candidates = FundQuery::whereUsesInternalVouchers($query)
            ->whereRelation('fund_config', 'outcome_type', FundConfig::OUTCOME_TYPE_VOUCHER)
            ->with('fund_config')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if (
            $fund->isWaiting() && $fund->isConfigured() && !$fund->external &&
            $fund->fund_config->vouchers_type === FundConfig::VOUCHERS_TYPE_INTERNAL &&
            $fund->fund_config->outcome_type === FundConfig::OUTCOME_TYPE_VOUCHER
        ) {
            $candidates->put($fund->id, $fund);
        }

        $candidates->loadMissing([
            'criteria.fund_criterion_rules' => static fn (HasMany $rules) => $rules->without('record_type'),
            'fund_formulas', 'fund_formula_products', 'fund_limit_multipliers',
        ]);

        foreach ($candidates as $candidate) {
            $candidate->setRelation('organization', $sponsor);

            $name = "#$candidate->id $candidate->name";

            $criteria = $candidate->is($fund)
                ? $candidate->criteria->whereIn('record_type_key', Form::MEMBER_FIELDS)
                : $candidate->criteria;

            if (
                !$candidate->is($fund) &&
                ($candidate->fund_config->partner_deny || $candidate->checksPartnerBackoffice())
            ) {
                $this->activationErrors['Fund settings'][] = "$name - Partner check enabled.";
            }

            try {
                Form::awardRecordKeys($candidate, $criteria);
            } catch (ValidationException $error) {
                $this->activationErrors['Fund settings'][] = "$name - " . collect($error->errors())->flatten()->first();
            }

            foreach ($candidate->fund_formulas->toBase()->concat($candidate->fund_formula_products) as $formula) {
                if (in_array(null, $formula->conditionRecordKeys(), true)) {
                    $this->activationErrors['Fund settings'][] = "$name - Missing type for formula #$formula->id.";
                }
            }
        }

        $service = resolve(VoucherPassService::class);
        $types = $service->allocationTypes($sponsor);

        foreach ($service->matchingTypes($types, $candidates->modelKeys()) as $id => $type) {
            $triggers = $candidates->only($type['triggers'])->map(fn (Fund $item) => "#$item->id $item->name");
            $this->passes["#$id " . $type['name']] = $triggers->implode(', ');
        }

        if ($this->passes && !$sponsor->allow_voucher_passes) {
            $this->activationErrors['Pass allocation'][] = 'Enable sponsor passes or remove allocation triggers.';
        }
    }
}
