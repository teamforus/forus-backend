<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductPaymentSource;
use App\Models\Fund;
use App\Models\FundProductLimit;
use App\Models\FundProductLimitProduct;
use App\Models\FundProviderProduct;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ProductSubQuery
{
    /**
     * Keep each voucher's allowance separate, even when several belong to the same fund.
     *
     * @param Product $product
     * @param int[] $voucherIds
     * @throws Exception
     * @return Builder<Product>
     */
    public static function reservationStatsForVouchers(Product $product, array $voucherIds): Builder
    {
        $vouchers = Voucher::query()
            ->whereKey($voucherIds)
            ->select('id as reservation_voucher_id');

        $products = Product::query()
            ->whereKey($product->id)
            ->crossJoinSub($vouchers, 'reservation_vouchers')
            ->select(['products.*', 'reservation_voucher_id']);

        return self::appendReservationStats([
            'voucher_id' => DB::raw('reservation_voucher_id'),
        ], $products);
    }

    /**
     * @param array $options
     * @param Builder<Product> $builder
     * @throws Exception
     * @return Builder<Product>
     */
    public static function appendReservationStats(array $options, Builder $builder): Builder
    {
        if (count(array_filter(Arr::only($options, ['identity_id', 'voucher_id', 'fund_id']))) == 0) {
            throw new Exception('At least one filter is required.');
        }

        $baseQuery = $builder->addSelect([
            'limit_multiplier' => self::limitMultiplierQuery($options),
            'limit_total' => self::limitTotalSubQuery($options),
            'limit_total_used' => self::limitTotalUsedSubQuery($options, true),
            'limit_per_identity' => self::limitPerIdentitySubQuery($options),
            'limit_per_identity_used' => self::limitTotalUsedSubQuery($options),
            'fund_quantity' => self::limitByFundAvailableSubQuery($options),
            'reservations_enabled' => Organization::query()
                ->whereColumn('id', 'organization_id')
                ->select('reservations_enabled'),
        ])->getQuery();

        $limits = Product::query()->fromSub($baseQuery, 'products')->selectRaw('*,
            CAST(IF(
                ISNULL(limit_total),
                GREATEST(limit_per_identity - limit_per_identity_used, 0),
                GREATEST(limit_total - limit_total_used, 0)
            ) AS SIGNED) AS limit_total_available,
            CAST(GREATEST(limit_per_identity - limit_per_identity_used, 0) AS SIGNED) AS limit_identity_available');

        $query = Product::query()->fromSub($limits, 'products')->selectRaw('*,
            CAST(CASE
                WHEN fund_quantity IS NULL THEN LEAST(limit_total_available, limit_identity_available)
                ELSE LEAST(fund_quantity, COALESCE(limit_total_available, fund_quantity),
                    COALESCE(limit_identity_available, fund_quantity))
            END AS SIGNED) AS limit_available');

        return Product::query()->fromSub($query, 'products');
    }

    /**
     * For variable prices the voucher debit is known only at checkout.
     *
     * @param int $productId
     * @return QBuilder
     */
    public static function remainingFundAmount(int $productId): QBuilder
    {
        $remaining = self::fundLimitsQuery()
            ->where('limit_by', FundProductLimit::LIMIT_BY_AMOUNT)
            ->selectRaw('MIN(GREATEST(`limit` - used, 0))');

        return DB::table('products')->where('id', $productId)->selectSub($remaining, 'remaining');
    }

    /**
     * @param array $options
     * @return Builder|Relation|Voucher
     */
    protected static function limitMultiplierQuery(array $options = []): Builder|Relation|Voucher
    {
        /** @var int|null $fund_id */
        $fund_id = Arr::get($options, 'fund_id');

        /** @var int|Expression|array|null $voucher_id */
        $voucher_id = Arr::get($options, 'voucher_id');

        /** @var string|null $identity_id */
        $identity_id = Arr::get($options, 'identity_id');

        return VoucherQuery::whereNotExpired(
            Voucher::query()->where(function (Builder $builder) use ($identity_id, $voucher_id) {
                $voucher_id && $builder->whereIn('vouchers.id', Arr::wrap($voucher_id));
                $identity_id && $builder->whereIn('vouchers.identity_id', (array) $identity_id);
            })->whereHas('fund', function (Builder $builder) use ($fund_id) {
                $fund_id && $builder->whereIn('funds.id', (array) $fund_id);
            })->whereNull('product_id')
                ->select([])->selectRaw('CAST(IFNULL(SUM(limit_multiplier), 1) as SIGNED)')
        );
    }

    /**
     * @param array $options
     * @return QBuilder
     */
    protected static function limitTotalSubQuery(array $options = []): QBuilder
    {
        $builder = self::queryFundProviderProduct($options)
            ->whereColumn('fund_provider_products.product_id', '=', 'products.id')
            ->select([])
            ->selectRaw('CAST(if(`limit_total_unlimited`, null, `limit_total`) as SIGNED) as `limit_total`')
            ->getQuery()
            ->whereNull('deleted_at');

        return DB::query()
            ->fromSub($builder, 'reservations')
            ->selectRaw('cast(sum(`limit_total`) as signed) as `limit_total`');
    }

    /**
     * @param array $options
     * @return QBuilder
     */
    protected static function limitPerIdentitySubQuery(array $options = []): QBuilder
    {
        $builder = self::queryFundProviderProduct($options)
            ->whereColumn('fund_provider_products.product_id', '=', 'products.id')
            ->select([])
            ->selectRaw('CAST(if(`limit_per_identity_unlimited`, null, `limit_per_identity` * `limit_multiplier`) AS SIGNED) as `limit`')
            ->getQuery()
            ->whereNull('deleted_at');

        return DB::query()
            ->fromSub($builder, 'reservations')
            ->selectRaw('cast(sum(`limit`) as signed) as `limit`');
    }

    /**
     * @param array $options
     * @return Builder|Relation|FundProviderProduct
     */
    protected static function queryFundProviderProduct(
        array $options = [],
    ): Builder|Relation|FundProviderProduct {
        /** @var int|null $fund_id */
        $fund_id = Arr::get($options, 'fund_id');

        /** @var int|Expression|array|null $voucher_id */
        $voucher_id = Arr::get($options, 'voucher_id');

        /** @var string|null $identity_id */
        $identity_id = Arr::get($options, 'identity_id');

        $funds = Fund::query()->selectSub(
            FundProviderProductQuery::latestApprovalIdForFund(DB::raw('funds.id')),
            'approval_id',
        );

        if ($fund_id) {
            $funds->whereIn('funds.id', (array) $fund_id);
        }

        if ($voucher_id || $identity_id) {
            $funds->whereHas('vouchers', function (Builder $query) use ($voucher_id, $identity_id) {
                $voucher_id && $query->whereIn('vouchers.id', Arr::wrap($voucher_id));
                $identity_id && $query->whereIn('vouchers.identity_id', (array) $identity_id);
            });
        }

        return FundProviderProduct::query()->whereIn('fund_provider_products.id', $funds);
    }

    /**
     * @param array $options
     * @param bool $total
     * @return QBuilder
     */
    protected static function limitTotalUsedSubQuery(array $options = [], bool $total = false): QBuilder
    {
        if ($total) {
            $options['fund_voucher_id'] = $options['voucher_id'] ?? null;

            unset($options['identity_id']);
            unset($options['voucher_id']);
        }

        $builder = Product::fromSub(Product::query(), 'product_tmp')
            ->whereColumn('product_tmp.id', '=', 'products.id');

        $builder = $builder->selectSub(function (QBuilder $builder) use ($options) {
            $builder->fromSub(function (QBuilder $builder) use ($options) {
                // voucher transactions
                $builder->selectSub(VoucherTransaction::query()
                    ->select([])
                    ->selectRaw('count(*)')
                    ->where('state', '!=', VoucherTransaction::STATE_CANCELED)
                    ->whereColumn('product_id', '=', 'products.id')
                    ->where(function (Builder $builder) use ($options) {
                        if ($options['voucher_id'] ?? false) {
                            $builder->where(function (Builder|VoucherTransaction $builder) use ($options) {
                                $builder->whereIn('voucher_id', Arr::wrap($options['voucher_id']));
                                $builder->orWhereRelation('voucher.product_reservation', function (Builder $builder) use ($options) {
                                    $builder->whereIn('voucher_id', Arr::wrap($options['voucher_id']));
                                });
                            });
                        }

                        $builder->whereHas('voucher', function (Builder $builder) use ($options) {
                            static::voucherQuery($builder, $options);
                        });
                    }), 'count_transactions');

                // product vouchers without transactions
                $builder->selectSub(Voucher::query()
                    ->select([])
                    ->selectRaw('count(*)')
                    ->whereDoesntHave('product_reservation')
                    ->whereDoesntHave('transactions')
                    // product voucher
                    ->whereColumn('vouchers.product_id', '=', 'products.id')
                    ->where(function (Builder $builder) use ($options) {
                        if ($options['voucher_id'] ?? false) {
                            $builder->whereIn('parent_id', Arr::wrap($options['voucher_id']));
                        } else {
                            $builder->whereNull('parent_id');
                        }

                        static::voucherQuery($builder, $options);
                    }), 'count_vouchers');

                // reservations without transactions and state: pending, accepted
                $builder->selectSub(ProductReservation::query()
                    ->select([])
                    ->selectRaw('count(*)')
                    ->whereNotIn('state', array_merge([
                        ProductReservation::STATE_REJECTED,
                    ], ProductReservation::STATES_CANCELED))
                    ->whereDoesntHave('voucher_transaction')
                    ->whereColumn('product_id', '=', 'products.id')
                    ->where(function (Builder $builder) use ($options) {
                        if ($options['voucher_id'] ?? false) {
                            $builder->whereIn('voucher_id', Arr::wrap($options['voucher_id']));
                        }

                        $builder->whereHas('voucher', function (Builder $builder) use ($options) {
                            static::voucherQuery($builder, $options);
                        });
                    }), 'count_reservations');
            }, 'reservations');

            $builder->selectRaw('CAST((`count_transactions` + `count_vouchers` + `count_reservations`) as SIGNED) as `used_total`');
        }, 'count_reservations');

        return DB::query()
            ->fromSub($builder, 'reservations')
            ->selectRaw('cast(sum(count_reservations) as signed) as count_reservations');
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @param array $options
     * @return Builder|Relation|FundProviderProduct
     */
    protected static function voucherQuery(
        Builder|Relation|Voucher $builder,
        array $options,
    ): Builder|Relation|FundProviderProduct {
        VoucherQuery::whereNotExpired($builder);

        /** @var string|null $identity_id */
        if ($identity_id = Arr::get($options, 'identity_id')) {
            $builder->whereRelation('identity', 'id', $identity_id);
        }

        /** @var string|null $fund_id */
        if ($fund_id = Arr::get($options, 'fund_id')) {
            $builder->where('fund_id', $fund_id);
        }

        return $builder->whereHas('fund', function (Builder $builder) use ($options) {
            /** @var int|Expression|null $fund_voucher_id */
            if ($fund_voucher_id = Arr::get($options, 'fund_voucher_id')) {
                $builder->whereHas('vouchers', function (Builder $builder) use ($fund_voucher_id) {
                    $builder->where('vouchers.id', $fund_voucher_id);
                });
            }
        });
    }

    /**
     * @param array $options
     * @return QBuilder
     */
    private static function limitByFundAvailableSubQuery(array $options): QBuilder
    {
        $limits = self::fundLimitsQuery()
            ->leftJoin('fund_provider_products as approval', function (JoinClause $join) {
                $approvalId = FundProviderProductQuery::latestApprovalIdForFund(DB::raw('vouchers.fund_id'));
                $join->where('approval.id', $approvalId);
            })
            ->selectRaw('limit_by, GREATEST(`limit` - used, 0) AS remaining')
            ->selectRaw('CASE
                WHEN approval.payment_source = ? THEN 0
                WHEN approval.payment_type = ? THEN GREATEST(products.price - COALESCE(approval.amount, 0), 0)
                ELSE products.price
            END AS voucher_price', [ProductPaymentSource::External->value, FundProviderProduct::PAYMENT_TYPE_SUBSIDY])
            ->selectSub(VoucherQuery::balanceSubQuery(), 'balance');

        // Only a shortfall on the voucher itself can lead to a split payment.
        $quantity = DB::query()->fromSub($limits, 'limits')->selectRaw('MIN(CASE
            WHEN limit_by = ? THEN IF(remaining = 0, 0, NULL)
            WHEN products.price_type != ? OR voucher_price = 0 OR balance = 0 THEN NULL
            WHEN balance < voucher_price THEN IF(balance > 0 AND balance <= remaining, 1, 0)
            ELSE remaining DIV voucher_price
        END)', [FundProductLimit::LIMIT_BY_PRODUCTS, Product::PRICE_TYPE_REGULAR]);

        $vouchers = self::limitByFundVouchersQuery($options);

        if (isset($options['voucher_id']) && !is_array($options['voucher_id'])) {
            return $vouchers->selectSub($quantity, 'fund_quantity')->toBase();
        }

        // Combine the fund and product allowances on each voucher before summing across vouchers.
        $vouchers->select(['vouchers.id', 'vouchers.limit_multiplier'])->selectSub($quantity, 'fund_quantity');
        $voucherOptions = ['voucher_id' => DB::raw('fund_limit_vouchers.id')];

        $allowances = DB::query()->fromSub($vouchers, 'fund_limit_vouchers')->select([
            'fund_quantity',
            'limit_per_voucher' => self::limitPerIdentitySubQuery($voucherOptions),
            'limit_per_voucher_used' => self::limitTotalUsedSubQuery($voucherOptions),
        ]);

        $remaining = DB::query()->fromSub($allowances, 'allowances')->selectRaw('
            fund_quantity, GREATEST(limit_per_voucher - limit_per_voucher_used, 0) AS product_quantity');

        $quantities = DB::query()->fromSub($remaining, 'remaining_limits')->selectRaw('fund_quantity,
            COALESCE(LEAST(fund_quantity, product_quantity), fund_quantity, product_quantity) AS quantity');

        return DB::query()->fromSub($quantities, 'voucher_quantities')
            ->selectRaw('IF(COUNT(*) = COUNT(quantity), SUM(quantity), NULL)')
            ->havingRaw('COUNT(fund_quantity) > 0');
    }

    /**
     * @param array $options
     * @return Builder|Voucher
     */
    private static function limitByFundVouchersQuery(array $options): Builder|Voucher
    {
        $fundId = Arr::get($options, 'fund_id');
        $voucherId = Arr::get($options, 'voucher_id');
        $identityId = Arr::get($options, 'identity_id');

        if ($voucherId) {
            return VoucherQuery::whereNotExpiredAndActive(
                Voucher::query()->whereIn('vouchers.id', Arr::wrap($voucherId))
            );
        }

        if ($fundId && $identityId) {
            return VoucherQuery::whereNotExpiredAndActive(Voucher::query()
                ->whereIn('vouchers.fund_id', (array) $fundId)
                ->whereIn('vouchers.identity_id', (array) $identityId)
                ->whereNull('vouchers.product_id'));
        }

        return Voucher::query()->whereRaw('FALSE');
    }

    /**
     * @return QBuilder
     */
    private static function fundLimitsQuery(): QBuilder
    {
        $limits = self::fundLimitUsageQuery(FundProductLimit::SCOPE_ONLY_SELECTED)
            ->unionAll(self::fundLimitUsageQuery(FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED));

        return DB::query()->fromSub($limits, 'fund_limits');
    }

    /**
     * @param string $scope
     * @return Builder<FundProductLimit>
     */
    private static function fundLimitUsageQuery(string $scope): Builder
    {
        $excludeSelected = $scope === FundProductLimit::SCOPE_ALL_EXCEPT_SELECTED;

        $selectedProducts = FundProductLimitProduct::query()
            ->select('product_id')
            ->whereColumn('fund_product_limit_id', 'fund_product_limits.id');

        $reservations = ProductReservation::query()
            ->selectRaw('product_id, COALESCE(amount_voucher, amount) AS voucher_debit')
            ->whereColumn('product_reservations.voucher_id', 'vouchers.id')
            ->whereNotIn('product_reservations.state', [
                ...ProductReservation::STATES_CANCELED,
                ProductReservation::STATE_REJECTED,
            ]);

        // Exclude child vouchers because the reservation already counts the redemption.
        $directPurchases = VoucherTransaction::query()
            ->selectRaw('product_id, COALESCE(amount_voucher, amount) AS voucher_debit')
            ->whereNull('vouchers.product_id')
            ->whereColumn('voucher_transactions.voucher_id', 'vouchers.id')
            ->whereNotNull('product_id')
            ->where('target', VoucherTransaction::TARGET_PROVIDER)
            ->where('state', '!=', VoucherTransaction::STATE_CANCELED);

        $purchases = $reservations->unionAll($directPurchases);

        // Repeated purchases share a distinct product slot, but each purchase counts toward the amount.
        $usage = DB::query()
            ->fromSub($purchases, 'purchases')
            ->whereIn('purchases.product_id', $selectedProducts, not: $excludeSelected)
            ->selectRaw('CASE WHEN fund_product_limits.limit_by = ?
                THEN COALESCE(SUM(purchases.voucher_debit), 0)
                ELSE COUNT(DISTINCT NULLIF(purchases.product_id, products.id))
            END', [FundProductLimit::LIMIT_BY_AMOUNT]);

        return FundProductLimit::query()
            ->whereColumn('fund_product_limits.fund_id', 'vouchers.fund_id')
            ->where('fund_product_limits.state', FundProductLimit::STATE_ACTIVE)
            ->where('fund_product_limits.type', $scope)
            ->whereIn('products.id', $selectedProducts, not: $excludeSelected)
            ->select(['limit_by', 'limit'])
            ->selectSub($usage, 'used');
    }
}
