<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Rules\FundRequests\BaseFundRequestRule;
use Carbon\CarbonImmutable;

class FundRequestRecordValueRule extends BaseFundRequestRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param BaseFormRequest|null $request
     * @param array $submittedRecords
     * @param array $submittedRawRecords
     * @param bool $isValidationRequest
     * @param bool $forPrevalidationRequestsCSV
     * @param CarbonImmutable|null $referenceDate
     * @param array $prefillValues
     * @param string|null $prefillError
     */
    public function __construct(
        protected ?Fund $fund,
        protected ?BaseFormRequest $request,
        protected array $submittedRecords,
        protected array $submittedRawRecords,
        protected bool $isValidationRequest = false,
        protected bool $forPrevalidationRequestsCSV = false,
        protected ?CarbonImmutable $referenceDate = null,
        private readonly array $prefillValues = [],
        private readonly ?string $prefillError = null,
    ) {
        parent::__construct($this->fund, $this->request);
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
        $submittedRecordValues = $this->mapRecordValues($this->submittedRecords);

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

        if (
            $criterion->fill_type === $criterion::FILL_TYPE_PREFILL &&
            array_key_exists($criterion->record_type_key, $this->prefillValues) &&
            !in_array($value, [null, ''], true) &&
            !static::valuesIsEqual($this->prefillValues[$criterion->record_type_key], $value)
        ) {
            return $this->reject(__('validation.fund_request.invalid_prefill_value', ['attribute' => $label]));
        }

        $requiredRecordTypes = $criterion->fund_criterion_rules->pluck('record_type_key')->toArray();

        $requester = $this->forPrevalidationRequestsCSV ? null : $this->request->identity();

        $existingRecordValues = $requester
            ? $this->fund->getTrustedRecordOfTypes($requester, $requiredRecordTypes)
            : [];

        $allRecordValues = array_merge($existingRecordValues, $submittedRecordValues);

        if ($criterion->isExcludedByRules($allRecordValues, $this->isValidationRequest, $this->referenceDate)) {
            return $this->reject(__('validation.fund_request.invalid_record', compact('attribute')));
        }

        if ($requester && $criterion->optional && ($value === null || $value === '')) {
            $value = $this->fund->getTrustedRecordOfType($requester, $criterion->record_type_key)?->value;
        }

        $rule = static::recordTypeRuleFor($criterion, $label, $this->referenceDate);

        if (!$rule->passes($attribute, $value)) {
            return $this->reject(trans($rule->message()));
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
