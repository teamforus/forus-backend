<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Rules\FundRequests\BaseFundRequestRule;
use Carbon\CarbonImmutable;

class FundRequestRequiredRecordsRule extends BaseFundRequestRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param BaseFormRequest|null $request
     * @param array $submittedRecords
     * @param bool $isValidationRequest
     * @param CarbonImmutable|null $referenceDate
     * @param bool $useTrustedRecords
     */
    public function __construct(
        protected ?Fund $fund,
        protected ?BaseFormRequest $request,
        protected array $submittedRecords,
        protected bool $isValidationRequest = false,
        protected ?CarbonImmutable $referenceDate = null,
        private bool $useTrustedRecords = true,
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
        // Skip full validation if in single-record validation mode
        if ($this->isValidationRequest) {
            return true;
        }

        // Map submitted records by criterion ID
        $submittedCriteriaById = collect($value)->keyBy('fund_criterion_id')->toArray();
        $submittedRecordValues = $this->mapRecordValues($this->submittedRecords);

        // Track allowed criterion IDs (required and not excluded)
        $expectedCriterionIds = [];
        $requester = $this->useTrustedRecords ? $this->request->identity() : null;

        foreach ($this->fund->criteria as $criterion) {
            $requiredRecordTypes = $criterion
                ->fund_criterion_rules
                ->pluck('record_type_key')
                ->toArray();

            $existingRecordValues = $requester
                ? $this->fund->getTrustedRecordOfTypes($requester, $requiredRecordTypes)
                : [];

            $allRecordValues = array_merge($existingRecordValues, $submittedRecordValues);

            if ($criterion->isExcludedByRules($allRecordValues, referenceDate: $this->referenceDate)) {
                // Excluded: must not be submitted
                if (array_key_exists($criterion->id, $submittedCriteriaById)) {
                    return $this->reject(__('validation.fund_request.invalid_record', [
                        'attribute' => $criterion->record_type_key,
                    ]));
                }
                continue;
            }

            $expectedCriterionIds[] = $criterion->id;

            if (!array_key_exists($criterion->id, $submittedCriteriaById)) {
                if ($requester && $criterion->record_type?->isTypeDate()) {
                    $date = $this->fund->getTrustedRecordOfType($requester, $criterion->record_type_key)?->value;

                    if (filled($date) && static::validateRecordValue(
                        $criterion,
                        $date,
                        referenceDate: $this->referenceDate,
                    )->passes()) {
                        continue;
                    }
                }

                return $this->reject(__('validation.fund_request.required_record', [
                    'attribute' => $criterion->record_type_key,
                ]));
            }
        }

        // Disallow submission of criteria not in the allowed list
        $submittedCriterionIds = array_keys($submittedCriteriaById);
        $unexpectedIds = array_diff($submittedCriterionIds, $expectedCriterionIds);

        if (!empty($unexpectedIds)) {
            return $this->reject(__('validation.fund_request.extra_records'));
        }

        return true;
    }
}
