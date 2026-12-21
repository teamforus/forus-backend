<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductCheckoutChannel;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\FundProviderProduct;
use App\Models\FundProviderProductExclusion;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Voucher;
use App\Services\EventLogService\Models\EventLog;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

class ProductQuery
{
    /**
     * @param Builder|Relation|Product $query
     * @param array|int $fund_id
     * @param bool $filterExcludedProviders
     * @param Closure|null $providerFilter
     * @return Builder|Relation|Product
     */
    public static function approvedForFundsFilter(
        Builder|Relation|Product $query,
        array|int $fund_id,
        bool $filterExcludedProviders = false,
        ?Closure $providerFilter = null,
    ): Builder|Relation|Product {
        return $query->whereHas('organization.fund_providers', static function (Builder $provider) use (
            $fund_id,
            $filterExcludedProviders,
            $providerFilter,
        ) {
            $provider->whereIn('fund_id', (array) $fund_id);
            $provider->where(function (Builder $query) {
                $query->whereNull('products.sponsor_organization_id');
                $query->orWhereRelation('fund', 'funds.organization_id', DB::raw('products.sponsor_organization_id'));
            });

            if ($filterExcludedProviders) {
                $provider->where('excluded', false);
            }

            FundProviderQuery::whereProductApproved($provider, DB::raw('products.id'));

            if ($providerFilter) {
                $providerFilter($provider);
            }
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param Builder|array|int $fund_id
     * @return Builder|Relation|Product
     */
    public static function hasPendingOrAcceptedProviderForFund(
        Builder|Relation|Product $query,
        Builder|array|int $fund_id,
    ): Builder|Relation|Product {
        return $query->whereHas('organization.fund_providers', static function (Builder $builder) use ($fund_id) {
            $builder->whereIn('fund_id', is_numeric($fund_id) ? [$fund_id] : $fund_id);
            $builder->whereIn('state', [
                FundProvider::STATE_PENDING,
                FundProvider::STATE_ACCEPTED,
            ]);
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param array|int $fund_id
     * @return Builder|Relation|Product
     */
    public static function notApprovedForFundsFilter(
        Builder|Relation|Product $query,
        array|int $fund_id
    ): Builder|Relation|Product {
        return $query->whereNotIn('id', self::approvedForFundsFilter(clone $query, $fund_id)->select('id'));
    }

    /**
     * @param Builder|Relation|Product $builder
     * @param int|array $fund_id
     * @return Builder|Relation|Product
     */
    public static function whereFundNotExcluded(
        Builder|Relation|Product $builder,
        int|array $fund_id,
    ): Builder|Relation|Product {
        $relevantFundsQuery = Fund::query()->whereHas('fund_providers', function (Builder $builder) use ($fund_id) {
            $builder->whereColumn('fund_providers.organization_id', 'products.organization_id');
            $builder->whereIn('fund_providers.fund_id', (array) $fund_id);
        })
            ->whereIn('id', (array) $fund_id);

        $builder->where(function (Builder $builder) use ($fund_id) {
            $builder->whereNull('sponsor_organization_id');
            $builder->orWhereHas('sponsor_organization', function (Builder|Organization $builder) use ($fund_id) {
                $builder->whereHas('funds', function (Builder|Fund $builder) use ($fund_id) {
                    $builder->whereIn('id', (array) $fund_id);
                });
            });
        });

        $builder->whereHas('product_exclusions', function (Builder|FundProviderProductExclusion $builder) use ($fund_id) {
            $builder->whereHas('fund_provider', function (Builder|FundProvider $builder) use ($fund_id) {
                $builder->whereIn('fund_id', (array) $fund_id);
            });
        }, '<', $relevantFundsQuery->selectRaw('count(*)'));

        return $builder;
    }

    /**
     * @param Builder|Relation|Product $query
     * @param int|array $fund_id
     * @return Builder|Relation|Product
     */
    public static function whereHasFundApprovalHistory(
        Builder|Relation|Product $query,
        int|array $fund_id,
    ): Builder|Relation|Product {
        return $query->whereHas('fund_provider_products', function (Builder $builder) use ($fund_id) {
            TrashedQuery::withTrashed($builder);

            $builder->whereHas('fund_provider', static function (Builder $builder) use ($fund_id) {
                $builder->whereIn('fund_id', (array) $fund_id);
            });
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param int|array $fund_id
     * @return Builder|Relation|Product
     */
    public static function whereFundNotExcludedOrHasHistory(
        Builder|Relation|Product $query,
        int|array $fund_id,
    ): Builder|Relation|Product {
        return $query->where(static function (Builder $builder) use ($fund_id) {
            $builder->where(static function (Builder $builder) use ($fund_id) {
                self::whereFundNotExcluded($builder, $fund_id);
            });

            $builder->orWhere(static function (Builder $builder) use ($fund_id) {
                self::whereHasFundApprovalHistory($builder, $fund_id);
            });
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param int|array $productCategoryId
     * @param bool $withChildes
     * @return Builder|Relation|Product
     */
    public static function productCategoriesFilter(
        Builder|Relation|Product $query,
        int|array $productCategoryId,
        bool $withChildes = true,
    ): Builder|Relation|Product {
        $query->whereHas('product_category', function (Builder $builder) use ($productCategoryId, $withChildes) {
            $categoriesQuery = $builder->whereIn('id', (array) $productCategoryId);

            if ($withChildes) {
                $categoriesQuery->orWhereHas('ancestors', function (Builder $builder) use ($productCategoryId) {
                    $builder->whereIn('id', (array) $productCategoryId);
                });
            }
        });

        return $query;
    }

    /**
     * @param Builder|Relation|Product $query
     * @param string $q
     * @return Builder|Relation|Product
     */
    public static function queryFilter(
        Builder|Relation|Product $query,
        string $q = '',
    ): Builder|Relation|Product {
        return $query->where(static function (Builder $query) use ($q) {
            $query->where('products.name', 'LIKE', "%$q%");
            $query->orWhere('products.description', 'LIKE', "%$q%");
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param string $q
     * @param bool $searchById
     * @return Builder|Relation|Product
     */
    public static function queryDeepFilter(
        Builder|Relation|Product $query,
        string $q = '',
        bool $searchById = false,
    ): Builder|Relation|Product {
        return $query->where(static function (Builder $query) use ($q, $searchById) {
            $query->where('products.name', 'LIKE', "%$q%");
            $query->orWhere('products.description_text', 'LIKE', "%$q%");

            $query->orWhereRelation('organization', 'name', 'LIKE', "%$q%");

            if (strlen($q) >= 3) {
                $query->orWhereHas('product_category.translations', static function (Builder $builder) use ($q) {
                    $builder->where('name', 'LIKE', "%$q%");
                    $builder->where('locale', Lang::locale());
                });
            }

            if ($searchById && ctype_digit($q)) {
                $query->orWhere('products.id', '=', $q);
            }
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param bool $unlimited_stock
     * @return Builder|Relation|Product
     */
    public static function unlimitedStockFilter(
        Builder|Relation|Product $query,
        bool $unlimited_stock,
    ): Builder|Relation|Product {
        return $query->where('unlimited_stock', $unlimited_stock);
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function inStockAndActiveFilter(
        Builder|Relation|Product $query,
    ): Builder|Relation|Product {
        return $query->where(static function (Builder $builder) {
            self::whereNotExpired($builder->where(function (Builder $builder) {
                $builder->where('sold_out', false);
                $builder->orWhere('price_type', Product::PRICE_TYPE_INFORMATIONAL);
            }));
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function whereExpired(
        Builder|Relation|Product $query,
    ): Builder|Relation|Product {
        return $query->where('products.expire_at', '<', today());
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function whereNotExpired(
        Builder|Relation|Product $query,
    ): Builder|Relation|Product {
        return $query->where(static function (Builder $builder) {
            $builder->whereNull('products.expire_at');
            $builder->orWhere('products.expire_at', '>=', today());
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param int|array $fund_id
     * @return Builder|Relation|Product
     */
    public static function approvedForFundsAndActiveFilter(
        Builder|Relation|Product $query,
        int|array $fund_id,
    ): Builder|Relation|Product {
        return self::approvedForFundsFilter(self::inStockAndActiveFilter($query), $fund_id, true);
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function whereNotInformational(
        Builder|Relation|Product $query,
    ): Builder|Relation|Product {
        return $query->where('price_type', '!=', Product::PRICE_TYPE_INFORMATIONAL);
    }

    /**
     * Correlated with the catalog's products table.
     *
     * @param Builder<Fund> $funds
     * @return Builder<FundProviderProduct>
     */
    public static function catalogSubsidies(Builder $funds): Builder
    {
        $eligibleFunds = FundQuery::whereActiveFilter(clone $funds)
            ->where(function (Builder $query) {
                $query->whereNull('products.sponsor_organization_id');
                $query->orWhereColumn('funds.organization_id', 'products.sponsor_organization_id');
            })
            ->whereDoesntHave('providers.product_exclusions', function (Builder $query) {
                $query->whereColumn('product_id', 'products.id');
            })
            ->where(function (Builder $query) {
                $query->where('fund_provider_products.payment_source', ProductPaymentSource::Voucher);
                $query->orWhereIn('products.price_type', Product::DEFAULT_EXTERNAL_PRICE_TYPES);
                $query->orWhereRelation('fund_config', 'show_payment_source', true);
            });

        $latestApproval = FundProviderProductQuery::latestApprovalIdForFund(DB::raw('provider.fund_id'));

        return FundProviderProduct::query()
            ->join('fund_providers as provider', 'provider.id', 'fund_provider_products.fund_provider_id')
            ->whereColumn('fund_provider_products.product_id', 'products.id')
            ->whereColumn('provider.organization_id', 'products.organization_id')
            ->whereIn('provider.fund_id', $eligibleFunds->select('funds.id'))
            ->where('provider.state', FundProvider::STATE_ACCEPTED)
            ->where('provider.excluded', false)
            ->where('fund_provider_products.id', $latestApproval)
            ->where('fund_provider_products.payment_type', FundProviderProduct::PAYMENT_TYPE_SUBSIDY);
    }

    /**
     * Add minimum and maximum prices for the active funds.
     * Has to be used as the last query builder operation (unless you have reasons not to).
     *
     * @param Builder|Relation|Product $builder
     * @return Builder|Relation|Product
     */
    public static function addPriceMinAndMaxColumn(
        Builder|Relation|Product $builder,
    ): Builder|Relation|Product {
        $subsidies = self::catalogSubsidies(Implementation::activeFundsQuery());

        $builder->addSelect([
            'sponsor_amount_min' => (clone $subsidies)->selectRaw('MIN(fund_provider_products.amount)'),
            'sponsor_amount_max' => (clone $subsidies)->selectRaw('MAX(fund_provider_products.amount)'),
        ]);

        /** @var Builder $query */
        $query = Product::fromSub($builder->getQuery(), 'products');

        $query->selectRaw(
            '*, ' .
            '(CASE WHEN `sponsor_amount_max` IS NULL THEN `price` ELSE ' .
            '(CASE WHEN `price` - `sponsor_amount_max` < 0 THEN 0 ELSE ' .
            '`price` - `sponsor_amount_max` END) END) as `price_min`, ' .

            '(CASE WHEN `sponsor_amount_min` IS NULL THEN `price` ELSE ' .
            '(CASE WHEN `price` - `sponsor_amount_min` < 0 THEN 0 ELSE ' .
            '`price` - `sponsor_amount_min` END) END) as `price_max`'
        );

        return $query;
    }

    /**
     * @param Builder|Relation|Product $builder
     * @param Voucher $voucher
     * @param int|array|Builder|null $organization_id
     * @param bool $checkReservationFlags
     * @param ProductCheckoutChannel $channel
     * @param float|null $maxExternalAmount
     * @throws Exception
     * @return Builder
     */
    public static function whereAvailableForVoucher(
        Builder|Relation|Product $builder,
        Voucher $voucher,
        null|int|array|Builder $organization_id = null,
        bool $checkReservationFlags = true,
        ProductCheckoutChannel $channel = ProductCheckoutChannel::LegacyProvider,
        ?float $maxExternalAmount = null,
    ): Builder {
        $balance = $voucher->amount_available;
        $allowExtraCash = $channel === ProductCheckoutChannel::ProviderApp;
        $externalPriceTypes = $channel->externalPriceTypes();

        if ($externalPriceTypes && !$voucher->fund->allowsExternalPayments()) {
            $externalPriceTypes = array_intersect($externalPriceTypes, Product::DEFAULT_EXTERNAL_PRICE_TYPES);
        }

        if ($externalPriceTypes && !$voucher->hasMinimumBalanceForExternalPayment($balance)) {
            $externalPriceTypes = [];
        }

        $fundId = $voucher->fund_id;

        $builder->where(function (Builder $query) use (
            $fundId,
            $balance,
            $channel,
            $allowExtraCash,
            $externalPriceTypes,
            $maxExternalAmount,
        ) {
            $query->where(function (Builder $global) use ($fundId, $balance, $allowExtraCash, $externalPriceTypes) {
                self::whereWithoutApproval($global, $fundId);

                $blockedDefaults = array_diff(Product::DEFAULT_EXTERNAL_PRICE_TYPES, $externalPriceTypes);
                $global->whereNotIn('products.price_type', $blockedDefaults);

                self::wherePriceWithinPaymentLimit($global, 'products.price', $balance, $allowExtraCash);
            });

            $query->orWhereHas('fund_provider_products', static function (Builder $approval) use (
                $fundId,
                $balance,
                $channel,
                $externalPriceTypes,
                $maxExternalAmount,
            ) {
                FundProviderProductQuery::whereAvailableForVoucher(
                    $approval,
                    $fundId,
                    $balance,
                    $channel,
                    $externalPriceTypes,
                    $maxExternalAmount,
                );
            });
        });

        if ($channel !== ProductCheckoutChannel::ProviderApp) {
            self::whereNotInformational($builder);
        }

        self::approvedForFundsAndActiveFilter($builder, $voucher->fund_id);

        if ($channel !== ProductCheckoutChannel::ProviderApp || $voucher->isBudgetType()) {
            self::whereInLimitsFilter($builder, $voucher, $channel);
        }

        if ($voucher->product_id) {
            $builder->where('id', $voucher->product_id);
        }

        if ($organization_id) {
            if (is_numeric($organization_id) || is_array($organization_id)) {
                $builder->whereIn('organization_id', (array) $organization_id);
            }

            if ($organization_id instanceof Builder) {
                $builder->whereIn('organization_id', $organization_id);
            }
        }

        if ($checkReservationFlags) {
            self::whereReservationEnabled($builder);

            if (!$voucher->fund->fund_config->allow_reservations) {
                $builder->whereIn('id', []);
            }
        }

        return $builder;
    }

    /**
     * @param Builder $query
     * @param int $fundId
     * @return void
     */
    public static function whereWithoutApproval(Builder $query, int $fundId): void
    {
        $query->whereDoesntHave('fund_provider_products', function (Builder $query) use ($fundId) {
            $query->where('fund_provider_products.id', FundProviderProductQuery::latestApprovalIdForFund($fundId));
        });
    }

    /**
     * @param Builder|Relation|Product $builder
     * @return Builder|Relation|Product
     */
    public static function whereReservationEnabled(
        Builder|Relation|Product $builder,
    ): Builder|Relation|Product {
        $builder->where(function (Builder $builder) {
            $builder->where('reservation_enabled', true);

            $builder->whereHas('organization', function (Builder $builder) {
                $builder->where('reservations_enabled', true);
            });
        });

        return $builder;
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function stockAmountSubQuery(
        Builder|Relation|Product $query,
    ): Builder|Relation|Product {
        $query->withCount(['product_reservations_pending', 'voucher_transactions_sold']);

        return Product::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->fromSub($query, 'products')
            ->select('products.*')
            ->selectRaw('IF(unlimited_stock, NULL,
                total_amount - (product_reservations_pending_count + voucher_transactions_sold_count)) AS stock_amount');
    }

    /**
     * @param Builder|Relation|Product $query
     * @return Builder|Relation|Product
     */
    public static function addSelectLastMonitoredChangedDate(
        Builder|Relation|Product $query
    ): Builder|Relation|Product {
        $subQuery = EventLog::query()
            ->where([
                'loggable_type' => 'product',
                'event' => Product::EVENT_MONITORED_FIELDS_UPDATED,
            ])
            ->whereColumn([
                'loggable_id' => 'products.id',
            ])
            ->select('event_logs.created_at')
            ->limit(1);

        return $query->addSelect([
            'last_monitored_change_at' => $subQuery,
        ]);
    }

    /**
     * @param Builder $query
     * @param string $priceExpression
     * @param string $balance
     * @param bool $allowExtraCash
     * @return void
     */
    public static function wherePriceWithinPaymentLimit(
        Builder $query,
        string $priceExpression,
        string $balance,
        bool $allowExtraCash,
    ): void {
        $query->where(function (Builder $query) use ($priceExpression, $balance, $allowExtraCash) {
            $query->whereRaw("$priceExpression <= ?", [$balance]);

            if ($allowExtraCash && bccomp($balance, '0.02', 2) >= 0) {
                $extraCashLimit = currency_format(Config::get('forus.transactions.max_amount_extra_cash'));

                $query->orWhereRaw("$priceExpression BETWEEN ? AND ?", [
                    bcadd($balance, '0.02', 2),
                    bcadd($balance, $extraCashLimit, 2),
                ]);
            }
        });
    }

    /**
     * @param Builder|Relation|Product $query
     * @param Voucher $voucher
     * @param ProductCheckoutChannel $channel
     * @throws Exception
     * @return void
     */
    private static function whereInLimitsFilter(
        Builder|Relation|Product $query,
        Voucher $voucher,
        ProductCheckoutChannel $channel,
    ): void {
        $limits = ProductSubQuery::appendReservationStats(['voucher_id' => $voucher->id], Product::query());
        $limits->where(function (Builder $query) {
            $query->whereNull('limit_available')->orWhere('limit_available', '>', 0);
        });

        $limits->where(function (Builder $query) use ($channel) {
            $query->whereNull('limit_total_available')->orWhere('limit_total_available', '>', 0);

            if ($channel !== ProductCheckoutChannel::ProviderApp) {
                $query->orWhereNotIn('products.price_type', Product::PRICE_DISCOUNT_TYPES);
            }
        });

        $query->whereIn('products.id', $limits->select('id'));
    }
}
