<?php

namespace App\Services\FundRequest;

use App\Enums\RecordValidationKey;
use App\Helpers\RecordDate;
use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundCriterion;
use App\Models\FundCriterionRule;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\RecordType;
use App\Rules\ProfileRecordValueRule;
use App\Validation\RecordValidationRules;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class HouseholdFormDefinition
{
    public const string HAS_PARTNER = 'household_has_partner';
    public const string CHILDREN_COUNT = 'household_children_count';
    public const string HAS_DIFFERENT_MAILING_ADDRESS = 'has_different_mailing_address';
    public const string HAS_DIFFERENT_ADDRESS = 'has_different_address';

    public const array PERSONAL_FIELDS = [
        'given_name', 'initials', 'family_name', 'family_name_prefix', 'birth_date', 'gender',
    ];

    public const array ADDRESS_FIELDS = [
        'street', 'house_number', 'postal_code', 'city', 'house_letter', 'house_number_addition',
    ];

    public const array RESIDENCE_FIELDS = ['municipality_code', ...self::ADDRESS_FIELDS];
    public const array MEMBER_FIELDS = [...self::PERSONAL_FIELDS, ...self::RESIDENCE_FIELDS];

    public const array OPTIONAL_FIELDS = ['family_name_prefix', 'house_letter', 'house_number_addition', 'gender'];

    public const array CONTROLS = [
        self::HAS_PARTNER => RecordType::TYPE_BOOL,
        self::HAS_DIFFERENT_MAILING_ADDRESS => RecordType::TYPE_BOOL,
        self::CHILDREN_COUNT => RecordType::TYPE_SELECT_NUMBER,
    ];

    private const string MEMBER_PREFIX_PATTERN = '/^household_(partner|child_[1-9][0-9]*)_/';

    /** @var list<string> */
    public readonly array $memberSlots;

    /** @var list<string> */
    public readonly array $additionalQuestionKeys;

    /**
     * @param Fund $fund
     * @param Collection<string, FundCriterion> $criteria
     * @param string|null $municipalityCode
     */
    private function __construct(
        private readonly Fund $fund,
        public readonly Collection $criteria,
        public readonly ?string $municipalityCode,
    ) {
    }

    /**
     * Check whether the fund meets the requirements for household applications, even if the feature is disabled.
     *
     * @param Fund $fund
     * @return bool
     */
    public static function isSupportedFund(Fund $fund): bool
    {
        $config = $fund->fund_config;
        $sponsor = $fund->organization;

        return
            $sponsor->is_sponsor &&
            $sponsor->bsn_enabled &&
            $sponsor->allow_profiles &&
            $fund->start_date &&
            $fund->end_date &&
            $fund->start_date->lte($fund->end_date) &&
            !$fund->external &&
            !$config->usesExternalVouchers() &&
            $config->allow_fund_requests &&
            $config->outcome_type === FundConfig::OUTCOME_TYPE_VOUCHER &&
            !$fund->auto_requests_validation &&
            !$config->partner_deny &&
            !$fund->checksPartnerBackoffice() &&
            $fund->employees_validators()->exists();
    }

    /**
     * Detect household questions even when household applications are disabled.
     *
     * @param Collection<int, FundCriterion> $questions
     * @return bool
     */
    public static function containsHouseholdQuestions(Collection $questions): bool
    {
        return $questions->contains(static function (FundCriterion $question) {
            $key = $question->record_type_key;

            return in_array($key, [self::HAS_PARTNER, self::CHILDREN_COUNT], true) ||
                preg_match(self::MEMBER_PREFIX_PATTERN, $key);
        });
    }

    /**
     * Sponsors can add applicant questions outside the household, mailing and BSN fields.
     *
     * @param string $key
     * @param RecordValidationKey|null $preset
     * @return bool
     */
    public static function allowsAdditionalQuestion(string $key, ?RecordValidationKey $preset): bool
    {
        return !isset(self::CONTROLS[$key]) &&
            !in_array($key, self::MEMBER_FIELDS, true) &&
            !str_starts_with($key, 'household_') &&
            !str_starts_with($key, 'mailing_') &&
            !RecordType::isBsnKey($key) &&
            $preset !== RecordValidationKey::BSN;
    }

    /**
     * Check whether a household answer can be validated as the corresponding personal record.
     *
     * @param string $key
     * @param RecordType $type
     * @return bool
     */
    public static function mapsToMemberField(string $key, RecordType $type): bool
    {
        return in_array($type->key, self::MEMBER_FIELDS, true) &&
            preg_replace(self::MEMBER_PREFIX_PATTERN, '', $key) === $type->key;
    }

    /**
     * Lock the sponsor and prevent deleting or changing the record type of answered questions.
     *
     * @param Fund $fund
     * @param array $criteria
     * @throws ValidationException
     * @return void
     */
    public static function prepareCriteriaUpdate(Fund $fund, array $criteria): void
    {
        if (
            !$fund->usesHouseholdForm() &&
            !$fund->criteria()->where('record_type_key', self::CHILDREN_COUNT)->exists()
        ) {
            return;
        }

        $fund->organization()->lockForUpdate()->firstOrFail();
        $fund->refresh();

        if (!$fund->criteriaIsEditable()) {
            return;
        }

        $answered = $fund->criteria()->has('fund_request_record')->pluck('record_type_key', 'id');
        $submitted = Arr::pluck($criteria, 'record_type_key', 'id');

        if ($answered->diffAssoc($submitted)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'criteria' => trans('validation.fund_request.household_changed'),
            ]);
        }
    }

    /**
     * Check that the fund still supports household applications before reviewing the answers.
     *
     * @param Fund $fund
     * @param FundRequest|null $request
     * @throws ValidationException
     * @return self
     */
    public static function forReview(Fund $fund, ?FundRequest $request = null): self
    {
        if (!$fund->usesHouseholdForm()) {
            throw ValidationException::withMessages(['records' => trans('validation.fund_request.household_changed')]);
        }

        if (!self::isSupportedFund($fund)) {
            throw ValidationException::withMessages([
                'allow_fund_requests' => trans('validation.fund_request.household_fund'),
            ]);
        }

        self::validatePeriodOverlap($fund);

        return self::forFund($fund, $request);
    }

    /**
     * Block submission and review if another household fund for the same sponsor overlaps this period.
     *
     * @param Fund $fund
     * @throws ValidationException
     * @return void
     */
    public static function validatePeriodOverlap(Fund $fund): void
    {
        $overlap = $fund->organization->funds()
            ->whereKeyNot($fund->id)
            ->whereRelation('fund_config', 'allow_fund_request_household_profiles', true)
            ->whereDate('start_date', '<=', $fund->end_date)
            ->whereDate('end_date', '>=', $fund->start_date);

        if ($overlap->exists()) {
            throw ValidationException::withMessages([
                'start_date' => trans('validation.fund_request.household_overlap'),
            ]);
        }
    }

    /**
     * Use personal and residential criteria for the application fund and all criteria for other funds.
     *
     * @param Fund $fund
     * @throws ValidationException
     * @return Collection<int|string, FundCriterion>
     */
    public function individualCriteria(Fund $fund): Collection
    {
        if ($fund->organization_id !== $this->fund->organization_id) {
            throw ValidationException::withMessages(['fund' => trans('validation.fund_request.household_fund')]);
        }

        return $fund->is($this->fund)
            ? $this->criteria->whereIn('record_type_key', self::MEMBER_FIELDS)
            : $fund->awardCriteria();
    }

    /**
     * Get the record keys needed for individual awards and reject unsupported household fields.
     *
     * @param Fund $fund
     * @param Collection<int|string, FundCriterion> $criteria
     * @throws ValidationException
     * @return string[]
     */
    public static function awardRecordKeys(Fund $fund, Collection $criteria): array
    {
        $criteriaKeys = $criteria->flatMap(fn (FundCriterion $criterion) => $criterion->recordKeys());

        $formulaKeys = collect($fund->formulaRecordKeys())
            ->concat($fund->fund_limit_multipliers->pluck('record_type_key')->all())
            ->filter('filled');

        $keys = $criteriaKeys->concat($formulaKeys->all())->unique()->values();

        foreach ($keys as $key) {
            // Other funds may ask for a mailing address, but formulas cannot depend on it.
            $delivery = $key === self::HAS_DIFFERENT_MAILING_ADDRESS || str_starts_with($key, 'mailing_');

            if (str_starts_with($key, 'household_') || ($delivery && $formulaKeys->containsStrict($key))) {
                throw ValidationException::withMessages([
                    'criteria' => trans('validation.fund_request.household_question', compact('key')),
                ]);
            }
        }

        return $keys->all();
    }

    /**
     * The sponsor supplies a profile value without a question or input control.
     *
     * @param RecordType|null $type
     * @param string $code
     * @param int $organizationId
     * @return bool
     */
    public static function validMunicipalityCode(?RecordType $type, string $code, int $organizationId): bool
    {
        return $code === trim($code) &&
            $type?->profile_records &&
            in_array($type->organization_id, [null, $organizationId], true) &&
            in_array($type->type, [RecordType::TYPE_STRING, RecordType::TYPE_SELECT], true) &&
            Validator::make(['code' => $code], ['code' => ['required', new ProfileRecordValueRule($type)]])->passes();
    }

    /**
     * Existing applications keep the municipality code captured at submission.
     *
     * @param Fund $fund
     * @param FundRequest|null $request
     * @throws ValidationException
     * @return self
     */
    public static function forFund(Fund $fund, ?FundRequest $request = null): self
    {
        $questions = $fund->criteria;
        $criteria = $questions->keyBy('record_type_key');

        $code = $request
            ? $request->records->firstWhere('source', FundRequestRecord::SOURCE_SPONSOR)?->value
            : $fund->organization->municipality_code;

        $definition = new self($fund, $criteria, $code);

        if ($code !== null && !$request) {
            $type = RecordType::where('key', 'municipality_code')->first();

            if (!self::validMunicipalityCode($type, $code, $fund->organization_id)) {
                $definition->throwInvalidQuestion('municipality_code');
            }
        }

        if ($criteria->count() !== $questions->count()) {
            $duplicate = $questions->pluck('record_type_key')->duplicates()->first();
            $definition->throwInvalidQuestion($duplicate, 'household_duplicate');
        }

        $fund->loadMissing([
            'criteria_groups', 'criteria_steps',
            'criteria.record_type.translation', 'criteria.record_type.translations',
            'criteria.record_type.record_type_options.translations',
            'criteria.fund_criterion_rules' => static fn (HasMany $rules) => $rules->without('record_type'),
        ]);

        $checked = [];

        foreach ($criteria as $key => $criterion) {
            $type = $criterion->record_type;
            $isSelect = in_array($type?->type, [RecordType::TYPE_SELECT, RecordType::TYPE_SELECT_NUMBER], true);
            $stepId = $criterion->fund_criteria_step_id;
            $groupId = $criterion->fund_criteria_group_id;

            if (
                !$type ||
                !$type->criteria ||
                ($isSelect && $type->record_type_options->isEmpty()) ||
                ($type->organization_id !== null && $type->organization_id !== $fund->organization_id) ||
                $criterion->fill_type === FundCriterion::FILL_TYPE_PREFILL ||
                !in_array($criterion->operator, $type->getOperators(), true) ||
                !RecordValidationRules::supportsType($type->validation_key, $type->type) ||
                ($criterion->compare_as_completed_years && !$type->isTypeDate()) ||
                ($stepId && !$fund->criteria_steps->contains($stepId)) ||
                ($groupId && (!$stepId || !$fund->criteria_groups->contains($groupId)))
            ) {
                $definition->throwInvalidQuestion($key);
            }

            $criterion->setRelation('fund', $fund);
            $definition->validateDependencies($criterion, $checked);
        }

        $definition->validateQuestions();

        return $definition;
    }

    /**
     * The child count must include every option from zero to the last child.
     *
     * @param Collection<int, string> $counts
     * @return list<string>|null
     */
    public static function slotsForCounts(Collection $counts): ?array
    {
        if ($counts->isEmpty()) {
            return null;
        }

        $slots = ['applicant', 'partner'];

        foreach ($counts->sort(SORT_NUMERIC)->values() as $position => $value) {
            if ((string) $position !== (string) $value) {
                return null;
            }

            if ($position > 0) {
                $slots[] = "child_$position";
            }
        }

        return $slots;
    }

    /**
     * List the questions and dependencies for each person and the applicant's mailing address.
     *
     * @param list<string> $slots
     * @param string|null $municipalityCode
     * @return array<string, array{
     *     slot: string, field: string, type: string, rules: list<array{string, string, string}>
     * }>
     */
    public static function expectedQuestions(array $slots, ?string $municipalityCode = null): array
    {
        $questions = [];
        $yes = RecordType::TYPE_BOOL_OPTION_YES;

        foreach (self::CONTROLS as $field => $type) {
            $questions[$field] = ['slot' => 'applicant', 'field' => $field, 'type' => $type, 'rules' => []];
        }

        foreach ([...$slots, 'mailing'] as $slot) {
            $prefix = match ($slot) {
                'applicant' => '',
                'mailing' => 'mailing_',
                default => "household_{$slot}_",
            };

            $dependencies = match ($slot) {
                'applicant' => [],
                'mailing' => [[self::HAS_DIFFERENT_MAILING_ADDRESS, '=', $yes]],
                'partner' => [[self::HAS_PARTNER, '=', $yes]],
                default => [[self::CHILDREN_COUNT, '>=', substr($slot, 6)]],
            };

            $fields = match ($slot) {
                'applicant' => self::MEMBER_FIELDS,
                'mailing' => self::ADDRESS_FIELDS,
                default => ['bsn', self::HAS_DIFFERENT_ADDRESS, ...self::MEMBER_FIELDS],
            };

            foreach ($fields as $field) {
                if ($field === 'municipality_code' && $municipalityCode !== null) {
                    continue;
                }

                $rules = $dependencies;

                if (str_starts_with($prefix, 'household_') && in_array($field, self::RESIDENCE_FIELDS, true)) {
                    $rules[] = [$prefix . self::HAS_DIFFERENT_ADDRESS, '=', $yes];
                }

                $type = match ($field) {
                    'birth_date' => RecordType::TYPE_DATE,
                    'gender', 'municipality_code' => RecordType::TYPE_SELECT,
                    self::HAS_DIFFERENT_ADDRESS => RecordType::TYPE_BOOL,
                    default => RecordType::TYPE_STRING,
                };

                $questions[$prefix . $field] = compact('slot', 'field', 'type', 'rules');
            }
        }

        return $questions;
    }

    /**
     * A string profile field can also store codes from an existing municipality dropdown.
     *
     * @param array $question
     * @param RecordType|null $type
     * @param RecordType|null $base
     * @return string
     */
    public static function expectedType(array $question, ?RecordType $type, ?RecordType $base): string
    {
        if ($question['field'] === 'municipality_code' && $base?->type === RecordType::TYPE_STRING) {
            return $type?->type === RecordType::TYPE_SELECT ? RecordType::TYPE_SELECT : RecordType::TYPE_STRING;
        }

        return $question['type'];
    }

    /**
     * Check the direction and format of the age or calendar date limit.
     */
    public static function hasValidBirthDateBounds(FundCriterion $criterion, bool $child): bool
    {
        $completedYears = $criterion->compare_as_completed_years;
        $useUpperBound = $child ? $completedYears : !$completedYears;
        $bound = $useUpperBound ? $criterion->max : $criterion->min;
        $operators = $useUpperBound ? ['<', '<=', '='] : ['>', '>=', '='];

        if (in_array($criterion->operator, $operators, true)) {
            $bound = $criterion->value;
        }

        return $completedYears ? ctype_digit((string) $bound) : RecordDate::parse($bound) !== null;
    }

    /**
     * Reject missing questions and circular dependencies, regardless of the order of the questions.
     *
     * @param FundCriterion $criterion
     * @param array<string, true> $checked
     * @param array<string, true> $path
     * @throws ValidationException
     * @return void
     */
    private function validateDependencies(FundCriterion $criterion, array &$checked, array $path = []): void
    {
        $key = $criterion->record_type_key;

        if (isset($checked[$key])) {
            return;
        }

        $path[$key] = true;

        foreach ($criterion->fund_criterion_rules as $rule) {
            $source = $this->criteria->get($rule->record_type_key);

            if (!$source || isset($path[$rule->record_type_key])) {
                $this->throwInvalidQuestion($key);
            }

            $this->validateDependencies($source, $checked, $path);
            $rule->setRelation('record_type', $source->record_type);
        }

        $checked[$key] = true;
    }

    /**
     * Check the controls before using the child count to determine which questions must exist.
     *
     * @throws ValidationException
     * @return void
     */
    private function validateQuestions(): void
    {
        foreach (self::CONTROLS as $key => $type) {
            $this->validateQuestion($key, $type);
        }

        $options = $this->criteria->get(self::CHILDREN_COUNT)->record_type->record_type_options;
        $slots = self::slotsForCounts($options->pluck('value'));

        if ($slots === null) {
            $this->throwInvalidQuestion(self::CHILDREN_COUNT);
        }

        $this->memberSlots = $slots;
        $questions = self::expectedQuestions($slots, $this->municipalityCode);

        foreach (array_diff_key($questions, self::CONTROLS) as $key => $question) {
            $field = $question['field'];
            $type = $this->criteria->get($key)?->record_type;
            $base = $this->criteria->get($field)?->record_type;
            $expected = self::expectedType($question, $type, $base);

            $this->validateQuestion($key, $expected, $question['rules'], $field);

            if ($field === 'birth_date') {
                $child = str_starts_with($question['slot'], 'child_');

                if (!self::hasValidBirthDateBounds($this->criteria->get($key), $child)) {
                    $this->throwInvalidQuestion($key);
                }
            }
        }

        $this->additionalQuestionKeys = $this->criteria->keys()->diff(array_keys($questions))->values()->all();

        foreach ($this->additionalQuestionKeys as $key) {
            $type = $this->criteria->get($key)->record_type;

            if (!self::allowsAdditionalQuestion($key, $type->validation_key)) {
                $this->throwInvalidQuestion($key);
            }
        }
    }

    /**
     * Check the question's record type, requirements, control and dependencies.
     *
     * @param string $key
     * @param string $type
     * @param array $dependencies
     * @param string|null $field
     * @throws ValidationException
     * @return void
     */
    private function validateQuestion(string $key, string $type, array $dependencies = [], ?string $field = null): void
    {
        $criterion = $this->criteria->get($key);
        $optional = in_array($field, self::OPTIONAL_FIELDS, true);

        if (!$criterion) {
            if ($optional) {
                return;
            }

            $this->throwInvalidQuestion($key, 'household_missing');
        }

        $isControl = $type === RecordType::TYPE_BOOL || $key === self::CHILDREN_COUNT;
        $rules = $criterion->fund_criterion_rules;

        if (
            $criterion->record_type->type !== $type ||
            $rules->count() !== count($dependencies) ||
            ($isControl && !$criterion->optional) ||
            (!$isControl && !$optional && $criterion->optional) ||
            ($type === RecordType::TYPE_BOOL && (
                $criterion->record_type->control_type !== RecordType::CONTROL_TYPE_CHECKBOX ||
                $criterion->value !== RecordType::TYPE_BOOL_OPTION_YES
            )) ||
            ($isControl && $criterion->operator !== '*') ||
            (RecordType::isHouseholdBsnKey($key) && (
                $criterion->operator !== '*' || $criterion->record_type->validation_key !== RecordValidationKey::BSN
            ))
        ) {
            $this->throwInvalidQuestion($key);
        }

        foreach ($dependencies as [$source, $operator, $value]) {
            if (!$rules->contains(function (FundCriterionRule $rule) use ($source, $operator, $value) {
                return
                    $rule->record_type_key === $source &&
                    $rule->operator === $operator &&
                    (string) $rule->value === $value &&
                    !$rule->compare_as_completed_years;
            })) {
                $this->throwInvalidQuestion($key);
            }
        }
    }

    /**
     * Report which household question is missing or incorrectly configured.
     *
     * @param string $key
     * @param string $reason
     * @throws ValidationException
     * @return never
     */
    private function throwInvalidQuestion(string $key, string $reason = 'household_question'): never
    {
        throw ValidationException::withMessages([
            'criteria' => trans("validation.fund_request.$reason", compact('key')),
        ]);
    }
}
