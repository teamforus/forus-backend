<?php

namespace App\Services\FundRequest;

use App\Models\Data\FundVoucherCalculation;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundCriterion;
use App\Models\FundRequest;
use App\Models\FundRequestMember;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Policies\FundPolicy;
use App\Scopes\Builders\FundQuery;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use LogicException;
use Throwable;

class HouseholdAwards
{
    /**
     * Preview vouchers using existing trusted records and answers each fund accepts from the validator.
     *
     * @param FundRequest $request
     * @param HouseholdFormDefinition $definition
     * @param array<string, Identity|null> $identitiesBySlot
     * @param array<string, array<string, FundRequestRecord>> $proposed
     * @throws ValidationException
     * @throws JsonException
     * @return array{funds: Collection<int, Fund>, outcomes: array<string, array<int, array>>, version: string}
     */
    public function preview(
        FundRequest $request,
        HouseholdFormDefinition $definition,
        array $identitiesBySlot,
        array $proposed,
    ): array {
        $funds = $this->candidateFunds($request->fund);
        $plan = $this->calculateAwards($funds, $definition, $identitiesBySlot, $request->employee, $proposed);

        return ['funds' => $funds, 'outcomes' => $plan['outcomes'], 'version' => $plan['version']];
    }

    /**
     * Recalculate awards using trusted records and issue vouchers only if the awards match the preview.
     *
     * @param FundRequest $request
     * @param HouseholdFormDefinition $definition
     * @param array<string, Identity> $identitiesBySlot
     * @param Collection<int, Fund> $funds
     * @param string $reviewedVersion
     * @throws Throwable
     * @return array<string, list<array>>
     */
    public function issue(
        FundRequest $request,
        HouseholdFormDefinition $definition,
        array $identitiesBySlot,
        Collection $funds,
        string $reviewedVersion,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Household issuance requires an active transaction.');
        }

        $members = $request->members->keyBy('slot');
        $plan = $this->calculateAwards($funds, $definition, $identitiesBySlot);

        HouseholdReviewVersion::verify($plan['version'], $reviewedVersion);

        $employee = $request->employee;

        if ($plan['calculations']) {
            $employee->loadMissing('roles.translations');
        }

        foreach ($identitiesBySlot as $slot => $identity) {
            $member = $members->get($slot);
            $fundRequestId = $slot === 'applicant' ? $request->id : null;

            foreach ($plan['calculations'][$slot] ?? [] as $fundId => $calculation) {
                $fund = $funds->get($fundId);
                $fund->makeHouseholdVouchers($identity, $calculation, $member, $employee, $fundRequestId);

                $plan['outcomes'][$slot][$fundId]['status'] = FundRequestMember::STATUS_CREATED;
            }
        }

        return array_map('array_values', $plan['outcomes']);
    }

    /**
     * Calculate all awards before issuing vouchers so one member's award cannot affect another's eligibility.
     *
     * @param Collection<int, Fund> $funds
     * @param HouseholdFormDefinition $definition
     * @param array<string, Identity|null> $identitiesBySlot
     * @param Employee|null $validator
     * @param array<string, array<string, FundRequestRecord>> $proposed
     * @throws ValidationException
     * @throws JsonException
     * @return array{
     *     version: string,
     *     outcomes: array<string, array<int, array>>,
     *     calculations: array<string, array<int, FundVoucherCalculation>>
     * }
     */
    private function calculateAwards(
        Collection $funds,
        HouseholdFormDefinition $definition,
        array $identitiesBySlot,
        ?Employee $validator = null,
        array $proposed = [],
    ): array {
        $policy = resolve(FundPolicy::class);
        $outcomes = [];
        $calculations = [];

        foreach ($funds as $fund) {
            $criteria = $definition->individualCriteria($fund);
            $keys = HouseholdFormDefinition::awardRecordKeys($fund, $criteria);
            $restrictions = $policy->householdAwardRestrictions($fund, $identitiesBySlot);
            $referenceDate = $fund->effectiveReferenceDate();
            $valuesBySlot = $fund->trustedRecordValues($identitiesBySlot, $keys, $validator, $proposed);
            $productNames = $fund->fund_formula_products->pluck('product.name', 'product_id')->all();

            foreach ($valuesBySlot as $slot => $values) {
                $result = $restrictions[$slot];

                if ($result === true) {
                    $matches = fn (FundCriterion $criterion) => $criterion->isSatisfiedBy($values, $referenceDate);

                    $result = $criteria->every($matches)
                        ? $fund->calculateHouseholdVouchers($values, $referenceDate)
                        : Response::deny(__('fund.unmet_criteria'), FundRequestMember::REASON_UNMET_CRITERIA);
                }

                $reason = $this->skipReason($result);
                $status = $reason === null ? FundRequestMember::STATUS_ELIGIBLE : FundRequestMember::STATUS_SKIPPED;
                $details = [];

                if ($result instanceof FundVoucherCalculation && $reason === null) {
                    $calculations[$slot][$fund->id] = $result;
                    $details = $this->voucherBreakdown($result, $productNames);
                }

                $outcomes[$slot][$fund->id] = [
                    'fund_id' => $fund->id,
                    'fund_name' => $fund->name,
                    'reference_date' => $referenceDate->toDateString(),
                    'status' => $status,
                    'reason' => $reason,
                    ...$details,
                ];
            }
        }

        $version = HouseholdReviewVersion::digest($outcomes);

        return compact('outcomes', 'calculations', 'version');
    }

    /**
     * Get the sponsor's active internal voucher funds for individual eligibility checks.
     *
     * @param Fund $applicationFund
     * @throws ValidationException
     * @return Collection<int, Fund>
     */
    private function candidateFunds(Fund $applicationFund): Collection
    {
        $sponsor = $applicationFund->organization;

        $funds = $sponsor->funds()
            ->where(static fn (Builder $query) => FundQuery::whereIsInternalConfiguredAndActive($query))
            ->where(static fn (Builder $query) => FundQuery::whereUsesInternalVouchers($query))
            ->whereRelation('fund_config', 'outcome_type', FundConfig::OUTCOME_TYPE_VOUCHER)
            ->with([
                'fund_config', 'fund_config_records', 'fund_limit_multipliers',
                'criteria.record_type.translations', 'criteria.record_type.record_type_options.translations',
                'criteria.fund_criterion_rules.record_type.record_type_options.translations',
                'fund_formulas', 'fund_formula_products.product',
            ])
            ->orderBy('funds.id')
            ->get()
            ->keyBy('id');

        if (!$funds->has($applicationFund->id)) {
            throw ValidationException::withMessages(['fund' => trans('validation.fund_request.household_changed')]);
        }

        foreach ($funds as $fund) {
            $fund->setRelation('organization', $sponsor);
        }

        return $funds;
    }

    /**
     * Determine why a household member will not receive a voucher from this fund.
     *
     * @param FundVoucherCalculation|Response|false $result
     * @throws ValidationException
     * @return string|null
     */
    private function skipReason(FundVoucherCalculation|Response|false $result): ?string
    {
        if ($result === false) {
            return FundRequestMember::REASON_CANNOT_RECEIVE;
        }

        if ($result instanceof Response) {
            return match ($result->code()) {
                FundRequestMember::REASON_EXISTING_VOUCHER,
                FundRequestMember::REASON_UNMET_CRITERIA => $result->code(),
                default => throw ValidationException::withMessages([
                    'fund' => trans('validation.fund_request.household_fund'),
                ]),
            };
        }

        if (!$result->hasBudgetFormulas && !$result->products) {
            return FundRequestMember::REASON_NO_MATCHING_FORMULA;
        }

        return $result->voucherCount() === 0 ? FundRequestMember::REASON_NO_UNITS : null;
    }

    /**
     * Prepare voucher amounts, products and expiration dates for the preview and approval history.
     *
     * @param FundVoucherCalculation $calculation
     * @param array<int, string> $productNames
     * @return array
     */
    private function voucherBreakdown(FundVoucherCalculation $calculation, array $productNames): array
    {
        $products = [];

        foreach ($calculation->products as $product) {
            $products[] = [
                ...$product,
                'product_name' => $productNames[$product['product_id']],
                'expire_at' => $product['expire_at']->toDateTimeString(),
            ];
        }

        return [
            'amount' => $calculation->amount,
            'limit_multiplier' => $calculation->limitMultiplier,
            'expire_at' => $calculation->expireAt->toDateTimeString(),
            'multiple_vouchers' => $calculation->multipleVouchers,
            'products' => $products,
        ];
    }
}
