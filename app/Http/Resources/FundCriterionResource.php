<?php

namespace App\Http\Resources;

use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Models\FundCriterion;
use App\Models\FundCriterionRule;
use App\Models\Identity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @property FundCriterion $resource
 */
class FundCriterionResource extends BaseJsonResource
{
    public const array LOAD = [
        'fund',
        'fund_criterion_rules',
        'record_type.translation',
        'record_type.record_type_options.translations',
    ];

    private ?CarbonImmutable $referenceDate = null;

    /**
     * @param Fund $fund
     * @param CarbonImmutable $referenceDate
     * @return AnonymousResourceCollection
     */
    public static function forFund(Fund $fund, CarbonImmutable $referenceDate): AnonymousResourceCollection
    {
        $collection = self::collection($fund->criteria);

        $collection->collection->each(function (self $item) use ($fund, $referenceDate) {
            $item->resource->setRelation('fund', $fund);
            $item->referenceDate = $referenceDate;
        });

        return $collection;
    }

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $identity = BaseFormRequest::createFrom($request)->identity();
        $criterion = $this->resource;

        return [
            ...$criterion->only([
                'id', 'record_type_key', 'operator', 'compare_as_completed_years', 'show_attachment', 'order',
                'title', 'description', 'description_html', 'record_type', 'label',
                'min', 'max', 'optional', 'value', 'fund_criteria_step_id',
                'extra_description', 'extra_description_html', 'fund_criteria_group_id', 'fill_type',
            ]),
            ...$criterion->translateColumns($criterion->only([
                'title',  'description_html', 'label', 'extra_description_html',
            ])),
            'rules' => $criterion->fund_criterion_rules->map(function (FundCriterionRule $rule) {
                return $rule->only([
                    'record_type_key', 'operator', 'value', 'compare_as_completed_years',
                ]);
            })->all(),
            'record_type' => [
                ...$criterion->record_type?->only([
                    'name', 'key', 'type', 'control_type',
                ]) ?? [],
                'name' => $criterion->record_type?->name ?: $criterion->record_type?->key,
                'options' => $criterion->record_type?->getOptions(),
            ],
            'is_valid' => $this->isValid($request, $criterion->fund, $identity),
            'has_record' => $this->hasTrustedRecord($request, $criterion->fund, $identity),
        ];
    }

    /**
     * @param Request $request
     * @param Fund $fund
     * @param Identity|null $identity
     * @return bool|null
     */
    private function isValid(Request $request, Fund $fund, ?Identity $identity): ?bool
    {
        $checkCriteria = $request->get('check_criteria', false);

        if ($checkCriteria && $identity && !$fund->usesHouseholdForm()) {
            return $fund->checkFundCriteria($identity, $this->resource, $this->referenceDate);
        }

        return $checkCriteria ? false : null;
    }

    /**
     * @param Request $request
     * @param Fund $fund
     * @param Identity|null $identity
     * @return bool|null
     */
    private function hasTrustedRecord(Request $request, Fund $fund, ?Identity $identity): ?bool
    {
        $checkCriteria = $request->get('check_criteria', false);

        if ($checkCriteria && $identity && !$fund->usesHouseholdForm()) {
            return !empty($fund->getTrustedRecordOfType($identity, $this->resource->record_type_key));
        }

        return $checkCriteria ? false : null;
    }
}
