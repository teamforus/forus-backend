<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class FundProviderProductQuery
{
    /**
     * @param Builder|Relation|FundProviderProduct $builder
     * @return Builder|Relation|FundProviderProduct
     */
    public static function withTrashed(
        Builder|Relation|FundProviderProduct $builder
    ): Builder|Relation|FundProviderProduct {
        return $builder->withTrashed();
    }

    /**
     * @param Builder|Relation|FundProviderProduct $query
     * @param Voucher $voucher
     * @param null|int|array|Builder $organizationId
     * @param bool $validateLimits
     * @param bool $allowExternalReservations
     * @return Builder|Relation|FundProviderProduct
     */
    public static function whereAvailableForVoucher(
        Builder|Relation|FundProviderProduct $query,
        Voucher $voucher,
        null|int|array|Builder $organizationId = null,
        bool $validateLimits = true,
        bool $allowExternalReservations = false,
    ): Builder|Relation|FundProviderProduct {
        $query->where(function (Builder $builder) use ($voucher, $organizationId, $allowExternalReservations) {
            $builder->whereHas('fund_provider', function (Builder $builder) use ($voucher, $organizationId) {
                $builder->where('fund_id', $voucher->fund_id);

                if ($organizationId) {
                    if (is_numeric($organizationId) || is_array($organizationId)) {
                        $builder->whereIn('organization_id', (array) $organizationId);
                    }

                    if ($organizationId instanceof Builder) {
                        $builder->whereIn('organization_id', $organizationId);
                    }
                }
            });

            $builder->where(function (Builder $builder) use ($voucher, $allowExternalReservations) {
                $builder->where(function (Builder $builder) use ($voucher) {
                    $builder->where('payment_source', ProductPaymentSource::Voucher);

                    $builder->where(function (Builder $builder) use ($voucher) {
                        $builder->where(function (Builder $builder) use ($voucher) {
                            $builder->where('payment_type', FundProviderProduct::PAYMENT_TYPE_BUDGET);
                            $builder->whereRelation('product', 'price', '<=', $voucher->amount_available);
                        });

                        $builder->orWhere(function (Builder $builder) use ($voucher) {
                            $builder->where('payment_type', FundProviderProduct::PAYMENT_TYPE_SUBSIDY);
                            $builder->whereHas('product', function (Builder $query) use ($voucher) {
                                $query->whereRaw(
                                    'GREATEST(0, products.price - COALESCE(fund_provider_products.amount, 0)) <= ?',
                                    [$voucher->amount_available],
                                );
                            });
                        });
                    });
                });

                if ($allowExternalReservations && $voucher->hasMinimumBalanceForExternalPayment()) {
                    $builder->orWhere(function (Builder $builder) {
                        $builder->where('payment_source', ProductPaymentSource::External);

                        $builder->whereHas('product', function (Builder $builder) {
                            $builder->whereIn('price_type', [Product::PRICE_TYPE_REGULAR, Product::PRICE_TYPE_FREE]);
                        });
                    });
                }
            });
        });

        return $validateLimits ? self::whereInLimitsFilter($query, $voucher) : $query;
    }

    /**
     * @param Builder|Relation|FundProviderProduct $builder
     * @param Voucher $voucher
     * @return Builder|Relation|FundProviderProduct
     */
    public static function whereInLimitsFilter(
        Builder|Relation|FundProviderProduct $builder,
        Voucher $voucher,
    ): Builder|Relation|FundProviderProduct {
        return $builder->whereHas('product', function (Builder $builder) use ($voucher) {
            $query = ProductSubQuery::appendReservationStats([
                'voucher_id' => $voucher->id,
            ], (clone $builder));

            $query->where(function (Builder $builder) use ($voucher) {
                $builder->where('limit_available', '>', 0);
                $builder->orWhereNull('limit_available');
            });

            $builder->whereIn('id', $query->select('id'));
        });
    }
}
