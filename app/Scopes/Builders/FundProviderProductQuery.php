<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;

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
     * @param bool $validateLimits
     * @param bool $allowExtraCash
     * @param array $externalPriceTypes
     * @return Builder|Relation|FundProviderProduct
     */
    public static function whereAvailableForVoucher(
        Builder|Relation|FundProviderProduct $query,
        Voucher $voucher,
        bool $validateLimits = true,
        bool $allowExtraCash = false,
        array $externalPriceTypes = [],
    ): Builder|Relation|FundProviderProduct {
        $query->where('fund_provider_products.id', self::latestApprovalIdForFund($voucher->fund_id))
            ->where(function (Builder $builder) use ($voucher, $allowExtraCash, $externalPriceTypes) {
                $builder->where(function (Builder $builder) use ($voucher, $allowExtraCash) {
                    $builder->where('payment_source', ProductPaymentSource::Voucher);

                    $builder->where(function (Builder $builder) use ($voucher, $allowExtraCash) {
                        $builder->where(function (Builder $builder) use ($voucher, $allowExtraCash) {
                            $builder->where('payment_type', FundProviderProduct::PAYMENT_TYPE_BUDGET);
                            $builder->whereHas('product', function (Builder $query) use ($voucher, $allowExtraCash) {
                                ProductQuery::wherePriceWithinPaymentLimit(
                                    $query,
                                    'products.price',
                                    $voucher->amount_available,
                                    $allowExtraCash,
                                );
                            });
                        });

                        $builder->orWhere(function (Builder $builder) use ($voucher, $allowExtraCash) {
                            $builder->where('payment_type', FundProviderProduct::PAYMENT_TYPE_SUBSIDY);
                            $builder->whereHas('product', function (Builder $query) use ($voucher, $allowExtraCash) {
                                ProductQuery::wherePriceWithinPaymentLimit(
                                    $query,
                                    'GREATEST(0, products.price - COALESCE(fund_provider_products.amount, 0))',
                                    $voucher->amount_available,
                                    $allowExtraCash,
                                );
                            });
                        });
                    });
                });

                if ($externalPriceTypes &&
                    $voucher->fund->allowsExternalPayments() &&
                    $voucher->hasMinimumBalanceForExternalPayment()) {
                    $builder->orWhere(function (Builder $builder) use ($externalPriceTypes) {
                        $builder->where('payment_source', ProductPaymentSource::External);

                        $builder->whereHas('product', function (Builder $builder) use ($externalPriceTypes) {
                            $builder->whereIn('price_type', $externalPriceTypes);
                        });
                    });
                }
            });

        return $validateLimits ? self::whereInLimitsFilter($query, $voucher) : $query;
    }

    /**
     * @param int|Expression $fundId
     * @return Builder
     */
    public static function latestApprovalIdForFund(int|Expression $fundId): Builder
    {
        return FundProviderProduct::query()
            ->select('id')
            ->whereColumn('fund_provider_products.product_id', 'products.id')
            ->whereHas('fund_provider', function (Builder $query) use ($fundId) {
                $query->where('fund_id', $fundId);
                $query->whereColumn('fund_providers.organization_id', 'products.organization_id');
            })
            ->latest()
            ->latest('id')
            ->limit(1);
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
