<?php

namespace App\Searches;

use App\Models\Enums\ProductPaymentSource;
use App\Models\Implementation;
use App\Models\Product;
use App\Scopes\Builders\FundProviderProductQuery;
use App\Scopes\Builders\OfficeQuery;
use App\Scopes\Builders\ProductQuery;
use App\Scopes\Builders\TrashedQuery;
use App\Services\MollieService\Models\MollieConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProductSearch extends BaseSearch
{
    /**
     * @param array $filters
     * @param Builder|Relation|Product $builder
     */
    public function __construct(array $filters, Builder|Relation|Product $builder)
    {
        parent::__construct($filters, $builder);
    }

    /**
     * @return Builder|Relation|Product
     */
    public function query(): Builder|Relation|Product
    {
        /** @var Builder|Relation|Product $builder */
        $builder = parent::query();

        $q = $this->getFilter('q');
        $fundsIds = $this->getFilter('fund_ids', []);

        // filter by unlimited stock
        if ($this->hasFilter('unlimited_stock')) {
            ProductQuery::unlimitedStockFilter($builder, filter_bool($this->getFilter('unlimited_stock')));
        }

        if ($this->hasFilter('sold_out')) {
            $builder->where('sold_out', filter_bool($this->getFilter('sold_out')));
        }

        if ($this->hasFilter('expired')) {
            if (filter_bool($this->getFilter('expired'))) {
                ProductQuery::whereExpired($builder);
            } else {
                ProductQuery::whereNotExpired($builder);
            }
        }

        if ($this->hasFilter('price_types')) {
            $builder->whereIn('price_type', $this->getFilter('price_types'));
        }

        // filter by string query
        if ($q !== null && $q !== '') {
            ProductQuery::queryDeepFilter($builder, $q, searchById: true);
        }

        if ($this->getFilter('state') === 'approved') {
            $builder = ProductQuery::approvedForFundsFilter($builder, $fundsIds);
        }

        if ($this->getFilter('state') === 'pending') {
            $builder = ProductQuery::notApprovedForFundsFilter($builder, $fundsIds);
        }

        // filter by string query
        if ($this->hasFilter('source') && !empty($source = $this->getFilter('source'))) {
            if ($source === 'sponsor') {
                $builder->whereNotNull('sponsor_organization_id');
            } elseif ($source === 'provider') {
                $builder->whereNull('sponsor_organization_id');
            } elseif ($source === 'archive') {
                $builder = TrashedQuery::onlyTrashed($builder);
            }
        }

        if ($this->hasFilter('price_min')) {
            $builder->where('price', '>=', $this->getFilter('price_min'));
        }

        if ($fundId = $this->getFilter('fund_id')) {
            $builder = ProductQuery::approvedForFundsFilter($builder, $fundId);
        }

        if ($this->hasFilter('price_max')) {
            $builder->where('price', '<=', $this->getFilter('price_max'));
        }

        if ($updated_from = $this->getFilter('updated_from')) {
            $builder->whereHas('logs_last_monitored_field_changed', function (Builder $builder) use ($updated_from) {
                $builder->where('created_at', '>=', Carbon::parse($updated_from)->startOfDay());
            });
        }

        if ($updated_to = $this->getFilter('updated_to')) {
            $builder->whereHas('logs_last_monitored_field_changed', function (Builder $builder) use ($updated_to) {
                $builder->where('created_at', '<=', Carbon::parse($updated_to)->startOfDay());
            });
        }

        if ($from = $this->getFilter('from')) {
            $builder->where('created_at', '>=', Carbon::parse($from)->startOfDay());
        }

        if ($to = $this->getFilter('to')) {
            $builder->where('created_at', '<=', Carbon::parse($to)->endOfDay());
        }

        if ($this->hasFilter('has_reservations')) {
            $has_reservations = $this->getFilter('has_reservations');

            if ($has_reservations) {
                $builder->whereHas('product_reservations');
            }

            if (!is_null($has_reservations) && !$has_reservations) {
                $builder->whereDoesntHave('product_reservations');
            }
        }

        return $this->order(
            $builder,
            $this->getFilter('order_by', 'created_at'),
            $this->getFilter('order_dir', 'desc'),
        );
    }

    /**
     * @return Builder|Relation|Product
     */
    public function queryWebshopSearch(): Builder|Relation|Product
    {
        /** @var Builder|Relation|Product $builder */
        $builder = parent::query();
        $activeFunds = Implementation::activeFundsForWebshop();

        foreach (['fund_id', 'fund_ids'] as $filter) {
            if ($fundIds = $this->getFilter($filter)) {
                $activeFunds = array_intersect($activeFunds, (array) $fundIds);
            }
        }

        ProductQuery::approvedForFundsFilter(
            ProductQuery::inStockAndActiveFilter($builder),
            $activeFunds,
            filterExcludedProviders: true,
            providerFilter: $this->whereProviderFeatures(...),
        );

        $builder->withCount('voucher_transactions');

        if ($product_category_id = $this->getFilter('product_category_id')) {
            $builder = ProductQuery::productCategoriesFilter($builder, $product_category_id);
        }

        if ($product_category_ids = $this->getFilter('product_category_ids')) {
            $builder = ProductQuery::productCategoriesFilter($builder, $product_category_ids);
        }

        if ($this->getFilter('payout')) {
            $builder->where('id', Implementation::active()->voucher_payout_informational_product_id);
        }

        if ($price_type = $this->getFilter('price_type')) {
            $builder = $builder->where('price_type', $price_type);
        }

        if (filter_bool($this->getFilter('unlimited_stock'))) {
            ProductQuery::unlimitedStockFilter($builder, $this->getFilter('unlimited_stock'));
        }

        if ($organization_id = $this->getFilter('organization_id')) {
            $builder = $builder->where('organization_id', $organization_id);
        }

        $builder = ProductQuery::addPriceMinAndMaxColumn($builder);

        if ($q = $this->getFilter('q')) {
            ProductQuery::queryDeepFilter($builder, $q);
        }

        if ($this->getFilter('postcode') && $this->getFilter('distance')) {
            $geocodeService = resolve('geocode_api');
            $location = $geocodeService->getLocation($this->getFilter('postcode') . ', Netherlands');
            $distance = (int) $this->getFilter('distance');

            $builder->whereHas('organization.offices', static function (Builder $builder) use ($location, $distance) {
                OfficeQuery::whereDistance($builder, $distance, [
                    'lat' => $location ? $location['lat'] : config('forus.office.default_lat'),
                    'lng' => $location ? $location['lng'] : config('forus.office.default_lng'),
                ]);
            });
        }

        $this->wherePriceType($builder);

        $order = $this->getFilter('order_by', 'created_at');
        $orderBy = match ($order) {
            'most_popular' => 'voucher_transactions_count',
            'price' => 'price_min',
            default => $order,
        };
        $orderDir = $this->getFilter('order_dir', 'desc');

        if ($orderBy === 'randomized') {
            return $builder->inRandomOrder();
        }

        return $builder
            ->orderBy($orderBy, $orderDir)
            ->orderBy('price_type')
            ->orderBy('price_discount')
            ->latest();
    }

    /**
     * @param Builder|Relation|Product $builder
     * @return Builder|Relation|Product
     */
    protected function wherePriceType(Builder|Relation|Product $builder): Relation|Builder|Product
    {
        $includeMap = [
            'free' => Product::PRICE_TYPE_FREE,
            'regular' => Product::PRICE_TYPE_REGULAR,
            'informational' => Product::PRICE_TYPE_INFORMATIONAL,
            'discount_fixed' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'discount_percentage' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
        ];

        $includeTypes = array_values(
            array_filter(
                $includeMap,
                fn ($type, $key) => !empty($this->getFilter($key)),
                ARRAY_FILTER_USE_BOTH
            )
        );

        if ($includeTypes) {
            $builder->whereIn('price_type', $includeTypes);
        }

        return $builder;
    }

    /**
     * @param Builder|Relation|Product $builder
     * @param string $orderBy
     * @param string $orderDir
     * @return Builder|Relation|Product
     */
    protected function order(Builder|Relation|Product $builder, string $orderBy, string $orderDir): Builder|Relation|Product
    {
        if ($orderBy === 'discount') {
            $discount = 'CASE WHEN products.price_discounted = 1 AND products.price_type = ? ' .
                'THEN (products.price_original - products.price) / NULLIF(products.price_original, 0) * 100 END';
            $direction = strtolower($orderDir) === 'asc' ? 'asc' : 'desc';

            return Product::query()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->fromSub($builder, 'products')
                ->orderByRaw("($discount) IS NULL", [Product::PRICE_TYPE_REGULAR])
                ->orderByRaw("$discount $direction", [Product::PRICE_TYPE_REGULAR])
                ->orderBy('products.id');
        }

        if ($orderBy === 'stock_amount') {
            $builder = ProductQuery::stockAmountSubQuery($builder);
        }

        if ($orderBy === 'last_monitored_change_at') {
            $builder->whereHas('logs_monitored_field_changed');
            ProductQuery::addSelectLastMonitoredChangedDate($builder);
        }

        return Product::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->fromSub($builder, 'products')
            ->orderBy($orderBy, $orderDir)
            ->latest('created_at');
    }

    /**
     * Apply the requested features to the same provider and fund as the product approval.
     *
     * @param Builder $provider
     * @return void
     */
    private function whereProviderFeatures(Builder $provider): void
    {
        $qr = (bool) $this->getFilter('qr');
        $extra = (bool) $this->getFilter('extra_payment');
        $reservation = $this->getFilter('reservation') || $extra;

        if (!$qr && !$reservation) {
            return;
        }

        if ($payoutProductId = Implementation::active()?->voucher_payout_informational_product_id) {
            $provider->where('products.id', '!=', $payoutProductId);
        }

        if ($qr) {
            $provider->where('products.qr_enabled', true)->where('allow_budget', true);
        }

        if ($reservation) {
            $provider->where('products.reservation_enabled', true);
            $provider->whereRelation('organization', 'reservations_enabled', true);
            $provider->whereRelation('fund.fund_config', 'allow_reservations', true);
        }

        if ($extra) {
            $provider->whereNotIn('products.price_type', Product::CHECKOUT_PRICE_TYPES);

            $this->whereExtraPayment($provider);
        }

        $current = static fn (Builder $query) => FundProviderProductQuery::whereCurrentForProduct(
            $query,
            DB::raw('products.id'),
        );

        $provider->where(function (Builder $query) use ($current, $qr, $extra) {
            $query->where(function (Builder $global) use ($current, $extra) {
                $global
                    ->where('allow_products', true)
                    ->whereDoesntHave('fund_provider_products', $current);

                if ($extra) {
                    $global->whereNotIn('products.price_type', Product::DEFAULT_EXTERNAL_PRICE_TYPES);
                }
            });

            $query->orWhereHas('fund_provider_products', function (Builder $approval) use (
                $current,
                $qr,
                $extra,
            ) {
                $current($approval);

                if ($qr) {
                    $approval->where('allow_scanning', true);
                }

                $this->wherePaymentSource($approval, $extra);
            });
        });
    }

    /**
     * @param Builder $approval
     * @param bool $extra
     * @return void
     */
    private function wherePaymentSource(Builder $approval, bool $extra): void
    {
        $approval->where(function (Builder $source) use ($extra) {
            $source->where('payment_source', ProductPaymentSource::Voucher);

            if ($extra) {
                return;
            }

            $source->orWhereIn('products.price_type', Product::DEFAULT_EXTERNAL_PRICE_TYPES);
            $source->orWhereRelation('fund_provider.fund.fund_config', 'show_payment_source', true);
        });
    }

    /**
     * @param Builder $provider
     * @return void
     */
    private function whereExtraPayment(Builder $provider): void
    {
        $provider->where('allow_extra_payments', true);

        $provider->whereRelation(
            'organization.mollie_connection',
            'onboarding_state',
            MollieConnection::ONBOARDING_STATE_COMPLETED,
        );

        $provider->where(function (Builder $query) {
            $query->where('products.reservation_extra_payments', Product::RESERVATION_EXTRA_PAYMENT_YES);

            $query->orWhere(function (Builder $query) {
                $query->where('products.reservation_extra_payments', Product::RESERVATION_EXTRA_PAYMENT_GLOBAL);
                $query->whereRelation('organization', 'reservation_allow_extra_payments', true);
            });
        });
    }
}
