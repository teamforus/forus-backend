<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Http\Requests\Api\Platform\Funds\Requests\StoreFundRequestRequest;
use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Rules\FundRequests\BaseFundRequestRule;
use Illuminate\Support\Arr;

class FundRequestRecordValueRule extends BaseFundRequestRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param BaseFormRequest|StoreFundRequestRequest|null $request
     * @param array $submittedRecords
     * @param array $submittedRawRecords
     * @param bool $isValidationRequest
     * @param bool $forPrevalidationRequestsCSV
     */
    public function __construct(
        protected ?Fund $fund,
        protected BaseFormRequest|StoreFundRequestRequest|null $request,
        protected array $submittedRecords,
        protected array $submittedRawRecords,
        protected bool $isValidationRequest = false,
        protected bool $forPrevalidationRequestsCSV = false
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

        // validate prefills not modified
        if (!$this->forPrevalidationRequestsCSV && ($fundPrefills = $this->request->getIConnectPrefills($criterion->fund))) {
            if (is_array($fundPrefills['error'])) {
                return $this->reject(Arr::get($fundPrefills, 'error.message'));
            }

            $prefills = Arr::keyBy(Arr::get($fundPrefills, 'person', []), 'record_type_key');

            if (
                Arr::has($prefills, $criterion->record_type_key) &&
                $criterion->fill_type === $criterion::FILL_TYPE_PREFILL &&
                !static::valuesIsEqual(Arr::get($prefills, "$criterion->record_type_key.value"), $value)
            ) {
                return $this->reject(__('validation.fund_request.invalid_prefill_value', ['attribute' => $label]));
            }
        }

        $requiredRecordTypes = $criterion->fund_criterion_rules->pluck('record_type_key')->toArray();

        $existingRecordValues = !$this->forPrevalidationRequestsCSV
            ? $this->fund->getTrustedRecordOfTypes($this->request->identity(), $requiredRecordTypes)
            : [];

        $allRecordValues = array_merge($existingRecordValues, $submittedRecordValues);

        if ($criterion->isExcludedByRules($allRecordValues, $this->isValidationRequest)) {
            return $this->reject(__('validation.fund_request.invalid_record', compact('attribute')));
        }

        $rule = static::recordTypeRuleFor($criterion, $label);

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
