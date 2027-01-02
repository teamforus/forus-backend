<?php

namespace App\Scopes\Builders;

use App\Models\Fund;
use App\Models\Prevalidation;
use App\Models\Record;
use App\Models\RecordValidation;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class RecordValidationQuery
{
    /**
     * Use the same validation timestamps as the lookup for a single record.
     * The subqueries must fail if more than one validation qualifies for the same record.
     *
     * @param Builder<Record> $records
     * @param Fund $fund
     * @param int $trustedDays
     * @param string[] $validators
     * @param CarbonImmutable $now
     * @return Builder<Record>
     */
    public static function trustedRecords(
        Builder $records,
        Fund $fund,
        int $trustedDays,
        array $validators,
        CarbonImmutable $now,
    ): Builder {
        $startDate = $fund->fund_config?->record_validity_start_date;

        $trusted = static function (Builder $query) use ($fund, $trustedDays, $startDate, $validators, $now) {
            self::whereStillTrustedQuery($query, $trustedDays, $startDate, $now);
            self::whereTrustedByQuery($query, $fund, $validators);
        };

        $validation = RecordValidation::query()->whereColumn('records.id', 'record_validations.record_id');
        $trusted($validation);

        $records->whereHas('validations', $trusted)->addSelect([
            'validated_at_validation' => (clone $validation)->select('created_at'),
            'validated_at_prevalidation' => (clone $validation)->select([
                'validated_at_prevalidation' => Prevalidation::whereColumn(
                    'prevalidations.id',
                    'record_validations.prevalidation_id',
                )->select('prevalidations.validated_at'),
            ]),
        ]);

        return Record::fromSub($records, 'records')
            ->select('records.*')
            ->selectRaw(
                'IF(validated_at_prevalidation, validated_at_prevalidation, validated_at_validation) as validated_at',
            )
            ->orderByDesc('validated_at')
            ->orderByDesc('id');
    }

    /**
     * @param Builder|Relation|RecordValidation $builder
     * @param int $trustedDays
     * @param Carbon|null $startDate
     * @param CarbonImmutable|null $now
     * @return Builder|Relation|RecordValidation
     */
    public static function whereStillTrustedQuery(
        Builder|Relation|RecordValidation $builder,
        int $trustedDays,
        ?Carbon $startDate,
        ?CarbonImmutable $now = null,
    ): Builder|Relation|RecordValidation {
        $cutoff = ($now ?? CarbonImmutable::now())->subDays($trustedDays);

        return $builder->where(function (Builder $builder) use ($cutoff, $startDate) {
            $builder->where(static function (Builder $builder) use ($cutoff, $startDate) {
                $builder->whereNotNull('prevalidation_id');
                $builder->whereHas('prevalidation', static function (Builder $builder) use ($cutoff, $startDate) {
                    $builder->where('validated_at', '>=', $cutoff);

                    if ($startDate) {
                        $builder->where('validated_at', '>=', $startDate);
                    }
                });
            });

            $builder->orWhere(static function (Builder $builder) use ($cutoff, $startDate) {
                $builder->whereNull('prevalidation_id');
                $builder->where('created_at', '>=', $cutoff);

                if ($startDate) {
                    $builder->where('created_at', '>=', $startDate->format('Y-m-d'));
                }
            });
        });
    }

    /**
     * @param Builder|Relation|RecordValidation $builder
     * @param Fund $fund
     * @param string[]|null $validators
     * @return Builder|Relation|RecordValidation
     */
    public static function whereTrustedByQuery(
        Builder|Relation|RecordValidation $builder,
        Fund $fund,
        ?array $validators = null,
    ): Builder|Relation|RecordValidation {
        return $builder->where(function (Builder $builder) use ($fund, $validators) {
            $builder->where(function (Builder $builder) use ($fund, $validators) {
                $builder->whereNull('prevalidation_id');
                $builder->whereIn('identity_address', $validators ?? $fund->validatorEmployees());

                $builder->where(function (Builder $builder) use ($fund) {
                    $builder->whereNull('organization_id');
                    $builder->orWhere('organization_id', $fund->organization_id);
                });
            });

            $builder->orWhereHas('prevalidation', function (Builder $builder) use ($fund) {
                $builder->where('organization_id', $fund->organization_id);
            });
        });
    }
}
