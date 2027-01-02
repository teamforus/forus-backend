<?php

namespace App\Rules\FundRequests;

use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Models\Identity;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRecordCriterionIdRule;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRecordFilesRule;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRecordValueRule;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRequiredGroupRule;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRequiredRecordsRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

readonly class FundRequestRecordRules
{
    private array $values;

    /**
     * @param Fund $fund
     * @param array $records
     * @param CarbonImmutable $referenceDate
     */
    public function __construct(
        private Fund $fund,
        private array $records,
        private CarbonImmutable $referenceDate,
    ) {
        $this->values = Arr::pluck($records, 'value', 'fund_criterion_id');
    }

    /**
     * @param BaseFormRequest $request
     * @param bool $isStep
     * @param bool $household
     * @param array $prefillValues
     * @param string|null $prefillError
     * @return array
     */
    public function forSubmission(
        BaseFormRequest $request,
        bool $isStep,
        bool $household = false,
        array $prefillValues = [],
        ?string $prefillError = null,
    ): array {
        $checks = $this->criteriaChecks(
            requester: $household ? null : $request->identity(),
            isStep: $isStep,
            household: $household,
            prefillValues: $prefillValues,
            prefillError: $prefillError,
        );

        return $this->inputRules($checks, [
            'records.*.files' => [
                'present',
                ...($household ? ['array', 'list'] : []),
                new FundRequestRecordFilesRule($this->fund, $request, $this->values, $this->records, $household),
            ],
            ...($household ? ['records.*.files.*' => ['required', 'string']] : []),
        ]);
    }

    /**
     * @return array
     */
    public function forStandalone(): array
    {
        return $this->inputRules($this->criteriaChecks());
    }

    /**
     * @return array
     */
    public function forHouseholdReview(): array
    {
        $checks = $this->criteriaChecks(household: true);

        return [
            'records' => ['required', $checks['required']],
            'records.*.value' => [$checks['value']],
            'criteria_groups.*' => [$checks['group']],
        ];
    }

    /**
     * @param array $checks
     * @param array $files
     * @return array
     */
    private function inputRules(array $checks, array $files = []): array
    {
        return [
            'records' => ['present', 'array', 'min:1', $checks['required']],
            'criteria_groups' => ['present', 'array'],
            'criteria_groups.*' => ['required', $checks['group']],
            'records.*' => 'required|array',
            'records.*.value' => ['present', $checks['value']],
            ...$files,
            'records.*.fund_criterion_id' => ['present', 'numeric', new FundRequestRecordCriterionIdRule($this->fund)],
        ];
    }

    /**
     * @param Identity|null $requester
     * @param bool $isStep
     * @param bool $household
     * @param array $prefillValues
     * @param string|null $prefillError
     * @return array
     */
    private function criteriaChecks(
        ?Identity $requester = null,
        bool $isStep = false,
        bool $household = false,
        array $prefillValues = [],
        ?string $prefillError = null,
    ): array {
        return [
            'required' => new FundRequestRequiredRecordsRule(
                $this->fund,
                $requester,
                $this->values,
                $isStep,
                $this->referenceDate,
            ),
            'group' => new FundRequestRequiredGroupRule($this->fund, null, $this->values),
            'value' => new FundRequestRecordValueRule(
                $this->fund,
                $requester,
                $this->values,
                $this->records,
                $isStep,
                $this->referenceDate,
                $prefillValues,
                $prefillError,
                $household,
            ),
        ];
    }
}
