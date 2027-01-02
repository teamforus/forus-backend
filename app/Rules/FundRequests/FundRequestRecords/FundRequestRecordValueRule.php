<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Models\Fund;
use App\Models\Identity;
use App\Rules\FundRequests\BaseFundRequestRule;
use Carbon\CarbonImmutable;

class FundRequestRecordValueRule extends BaseFundRequestRule
{
    private ?array $submittedRecordValues = null;

    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param Identity|null $requester
     * @param array $submittedRecords
     * @param array $submittedRawRecords
     * @param bool $isValidationRequest
     * @param CarbonImmutable|null $referenceDate
     * @param array $prefillValues
     * @param string|null $prefillError
     * @param bool $household
     */
    public function __construct(
        protected ?Fund $fund,
        private readonly ?Identity $requester,
        protected array $submittedRecords,
        protected array $submittedRawRecords,
        protected bool $isValidationRequest = false,
        protected ?CarbonImmutable $referenceDate = null,
        private readonly array $prefillValues = [],
        private readonly ?string $prefillError = null,
        private readonly bool $household = false,
    ) {
        parent::__construct($fund);
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, mixed $value): bool
    {
        $criterion = $this->findCriterion($attribute, $this->submittedRawRecords);
        $this->submittedRecordValues ??= $this->mapRecordValues($this->submittedRecords);

        if (!$criterion) {
            return $this->reject(__('validation.in', compact('attribute')));
        }

        $label = $criterion->record_type->translation->name
            ?? $criterion->label
            ?? $criterion->title
            ?? trans('validation.attributes.value');

        if ($this->prefillError !== null) {
            return $this->reject($this->prefillError);
        }

        $key = $criterion->record_type_key;
        $hasValue = $value !== null && $value !== '';
        $prefilled = $criterion->fill_type === $criterion::FILL_TYPE_PREFILL &&
            array_key_exists($key, $this->prefillValues);

        if ($prefilled && $hasValue && !static::valuesIsEqual($this->prefillValues[$key], $value)) {
            return $this->reject(__('validation.fund_request.invalid_prefill_value', ['attribute' => $label]));
        }

        $allRecordValues = $this->submittedRecordValues;

        if ($this->requester) {
            $keys = $criterion->fund_criterion_rules->pluck('record_type_key')->all();
            $trusted = $this->fund->getTrustedRecordOfTypes($this->requester, $keys);
            $allRecordValues = array_merge($trusted, $allRecordValues);
        }

        if ($criterion->isExcludedByRules($allRecordValues, $this->isValidationRequest, $this->referenceDate)) {
            return $this->reject(__('validation.fund_request.invalid_record', compact('attribute')));
        }

        if ($this->requester && $criterion->optional && !$hasValue) {
            $value = $this->fund->getTrustedRecordOfType($this->requester, $key)?->value;
        }

        $rule = static::recordTypeRuleFor($criterion, $label, $this->referenceDate);

        if (!$rule->passes($attribute, $value)) {
            return $this->reject(trans($rule->message()));
        }

        $manualAnswer = $this->requester && $hasValue && !$prefilled;

        if ($this->household || ($manualAnswer && $criterion->record_type->validation_key)) {
            return $this->passesProfileRules($criterion->record_type, $value);
        }

        return true;
    }

    /**
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    protected static function valuesIsEqual(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }
}
