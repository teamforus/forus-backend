<?php

namespace App\Searches;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\ProductReservationQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class ProductReservationsSearch extends BaseSearch
{
    /**
     * @param array $filters
     * @param Builder|Relation|ProductReservation $builder
     */
    public function __construct(array $filters, Builder|Relation|ProductReservation $builder)
    {
        parent::__construct($filters, $builder);
    }

    /**
     * @return Builder|Relation|ProductReservation
     */
    public function query(): Builder|Relation|ProductReservation
    {
        /** @var Builder|Relation|ProductReservation $builder */
        $builder = parent::query();

        $q = $this->getFilter('q');

        if ($q !== null && $q !== '') {
            $builder = ProductReservationQuery::whereQueryFilter($builder, $q, $this->getFilter('q_type'));
        }

        if ($this->hasFilter('state')) {
            switch ($this->getFilter('state')) {
                case 'expired':
                    ProductReservationQuery::whereExpired($builder);
                    $builder->where('state', ProductReservation::STATE_PENDING);
                    break;
                case ProductReservation::STATE_PENDING:
                    ProductReservationQuery::whereNotExpired($builder);
                    $builder->where('state', ProductReservation::STATE_PENDING);
                    break;
                default:
                    $builder->where('state', $this->getFilter('state'));
            }
        }

        if ($this->hasFilter('organization_id')) {
            $builder->whereHas('product', function (Builder $builder) {
                $builder->where('organization_id', $this->getFilter('organization_id'));
            });
        }

        if ($this->hasFilter('from')) {
            $builder->whereDate('created_at', '>=', $this->getFilter('from'));
        }

        if ($this->hasFilter('to')) {
            $builder->whereDate('created_at', '<=', $this->getFilter('to'));
        }

        if ($this->hasFilter('fund_id')) {
            $builder->whereHas('voucher', function (Builder $builder) {
                $builder->where('fund_id', $this->getFilter('fund_id'));
            });
        }

        if ($this->hasFilter('product_id')) {
            $builder->where('product_id', $this->getFilter('product_id'));
        }

        if ($this->hasFilter('voucher_id')) {
            $builder->where('voucher_id', $this->getFilter('voucher_id'));
        }

        if ($this->hasFilter('archived') && $this->getFilter('archived')) {
            $this->getFilter('is_webshop', false) ?
                ProductReservationQuery::whereArchived($builder) :
                $builder->where('archived', true);
        }

        if ($this->hasFilter('archived') && !$this->getFilter('archived')) {
            $this->getFilter('is_webshop', false) ?
                ProductReservationQuery::whereNotArchived($builder) :
                $builder->where('archived', false);
        }

        return $this->order($builder);
    }

    /**
     * @param Builder|Relation|ProductReservation $builder
     * @return Builder|Relation|ProductReservation
     */
    public function order(Builder|Relation|ProductReservation $builder): Builder|Relation|ProductReservation
    {
        $orderBy = $this->getFilter('order_by', 'created_at');
        $orderDir = $this->getFilter('order_dir', 'desc');

        $column = match ($orderBy) {
            'product' => Product::query()
                ->whereColumn('products.id', 'product_id')
                ->select('name')
                ->take(1),
            'transaction_id', 'transaction_state' => VoucherTransaction::query()
                ->whereColumn('voucher_transactions.id', 'voucher_transaction_id')
                ->select($orderBy === 'transaction_id' ? 'id' : 'state')
                ->take(1),
            'provider' => Organization::query()
                ->whereHas('products', function (Builder $builder) {
                    $builder->whereColumn('products.id', 'product_id');
                })
                ->select('name')
                ->take(1),
            'customer' => 'first_name',
            default => $orderBy,
        };

        return $builder->orderBy($column, $orderDir)->orderBy('product_reservations.id', $orderDir);
    }
}
