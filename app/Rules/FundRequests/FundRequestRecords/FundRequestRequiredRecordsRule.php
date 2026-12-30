<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Models\Fund;
use App\Models\Identity;
use App\Rules\FundRequests\BaseFundRequestRule;
use Carbon\CarbonImmutable;

class FundRequestRequiredRecordsRule extends BaseFundRequestRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param Identity|null $requester
     * @param array $submittedRecords
     * @param bool $isValidationRequest
     * @param CarbonImmutable|null $referenceDate
     */
    public function __construct(
        protected ?Fund $fund,
        private readonly ?Identity $requester,
        protected array $submittedRecords,
        protected bool $isValidationRequest = false,
        protected ?CarbonImmutable $referenceDate = null,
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
        // Skip full validation if in single-record validation mode
        if ($this->isValidationRequest) {
            return true;
        }

        // Map submitted records by criterion ID
        $submittedCriteriaById = collect($value)->keyBy('fund_criterion_id')->toArray();
        $submittedRecordValues = $this->mapRecordValues($this->submittedRecords);

        // Track allowed criterion IDs (required and not excluded)
        $expectedCriterionIds = [];

        foreach ($this->fund->criteria as $criterion) {
            $requiredRecordTypes = $criterion
                ->fund_criterion_rules
                ->pluck('record_type_key')
                ->toArray();

            $existingRecordValues = $this->requester
                ? $this->fund->getTrustedRecordOfTypes($this->requester, $requiredRecordTypes)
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
                if ($this->requester && $criterion->record_type?->isTypeDate()) {
                    $date = $this->fund->getTrustedRecordOfType($this->requester, $criterion->record_type_key)?->value;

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
