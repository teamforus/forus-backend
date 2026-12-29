<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductCheckoutChannel;
use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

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
     * @param Builder|Relation $query
     * @return Builder|Relation
     */
    public static function whereLatestVersion(Builder|Relation $query): Builder|Relation
    {
        $latest = DB::table('fund_provider_products as version')
            ->select('version.id')
            ->whereColumn('version.product_id', 'fund_provider_products.product_id')
            ->whereColumn('version.fund_provider_id', 'fund_provider_products.fund_provider_id')
            ->whereNull('version.deleted_at')
            ->latest('version.created_at')
            ->latest('version.id')
            ->limit(1);

        return $query->where('fund_provider_products.id', $latest);
    }

    /**
     * @param Builder|Relation $query
     * @return Builder|Relation
     */
    public static function whereExpired(Builder|Relation $query): Builder|Relation
    {
        return self::whereLatestVersion($query)->where('fund_provider_products.expire_at', '<', now());
    }

    /**
     * @param Builder $query
     * @param int|Expression $productId
     * @return Builder
     */
    public static function whereCurrentForProduct(Builder $query, int|Expression $productId): Builder
    {
        return self::whereLatestVersion($query)
            ->where('fund_provider_products.product_id', $productId)
            ->where(function (Builder $query) {
                $query->whereNull('fund_provider_products.expire_at');
                $query->orWhere('fund_provider_products.expire_at', '>=', now());
            });
    }

    /**
     * @param Builder $query
     * @param int $fundId
     * @param string $balance
     * @param ProductCheckoutChannel $channel
     * @param string[] $externalPriceTypes
     * @param float|null $maxExternalAmount
     * @return Builder
     */
    public static function whereAvailableForVoucher(
        Builder $query,
        int $fundId,
        string $balance,
        ProductCheckoutChannel $channel,
        array $externalPriceTypes,
        ?float $maxExternalAmount,
    ): Builder {
        $query->where('fund_provider_products.id', self::latestApprovalIdForFund($fundId));
        $allowExtraCash = $channel === ProductCheckoutChannel::ProviderApp;

        if ($channel !== ProductCheckoutChannel::ProviderApp) {
            self::whereCompatibleWithoutCheckoutPrice($query);
        }

        return $query->where(function (Builder $query) use (
            $balance,
            $allowExtraCash,
            $externalPriceTypes,
            $maxExternalAmount,
        ) {
            $query->where(function (Builder $voucher) use ($balance, $allowExtraCash) {
                $voucher->where('payment_source', ProductPaymentSource::Voucher);

                $voucher->where(function (Builder $types) use ($balance, $allowExtraCash) {
                    $types->where(function (Builder $budget) use ($balance, $allowExtraCash) {
                        $budget->where('payment_type', FundProviderProduct::PAYMENT_TYPE_BUDGET);

                        ProductQuery::wherePriceWithinPaymentLimit(
                            $budget,
                            'products.price',
                            $balance,
                            $allowExtraCash,
                        );
                    });

                    $types->orWhere(function (Builder $subsidy) use ($balance, $allowExtraCash) {
                        $subsidy->where('payment_type', FundProviderProduct::PAYMENT_TYPE_SUBSIDY);

                        ProductQuery::wherePriceWithinPaymentLimit(
                            $subsidy,
                            'GREATEST(0, products.price - COALESCE(fund_provider_products.amount, 0))',
                            $balance,
                            $allowExtraCash,
                        );
                    });
                });
            });

            if ($externalPriceTypes) {
                $query->orWhere(function (Builder $external) use ($externalPriceTypes, $maxExternalAmount) {
                    $external->where('payment_source', ProductPaymentSource::External);
                    $external->whereIn('products.price_type', $externalPriceTypes);

                    if ($maxExternalAmount !== null) {
                        $external->whereRaw(
                            'products.price <= CAST(? AS DECIMAL(8,2)) + IF(fund_provider_products.payment_type = ?, '
                            . 'COALESCE(fund_provider_products.amount, 0), 0)',
                            [$maxExternalAmount, FundProviderProduct::PAYMENT_TYPE_SUBSIDY],
                        );
                    }
                });
            }
        });
    }

    /**
     * @param Builder $query
     * @return Builder
     */
    public static function whereCompatibleWithoutCheckoutPrice(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNotIn('products.price_type', Product::CHECKOUT_PRICE_TYPES);

            $query->orWhere(function (Builder $discount) {
                $discount->whereIn('products.price_type', Product::PRICE_DISCOUNT_TYPES);
                $discount->where('payment_source', ProductPaymentSource::External);

                self::whereNoSubsidyDue($discount);
            });
        });
    }

    /**
     * @param Builder $query
     * @return Builder
     */
    public static function whereNoSubsidyDue(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->where('payment_type', '!=', FundProviderProduct::PAYMENT_TYPE_SUBSIDY);
            $query->orWhereNull('amount');
            $query->orWhere('amount', 0);
        });
    }

    /**
     * @param int|Expression $fundId
     * @return Builder
     */
    public static function latestApprovalIdForFund(int|Expression $fundId): Builder
    {
        return FundProviderProduct::query()
            // evaluate expiry on the winning version so an older deal cannot take its place
            ->selectRaw('CASE WHEN expire_at < ? THEN NULL ELSE id END', [now()])
            ->whereColumn('fund_provider_products.product_id', 'products.id')
            ->whereHas('fund_provider', function (Builder $query) use ($fundId) {
                $query->where('fund_id', $fundId);
                $query->whereColumn('fund_providers.organization_id', 'products.organization_id');
            })
            ->latest()
            ->latest('id')
            ->limit(1);
    }
}
