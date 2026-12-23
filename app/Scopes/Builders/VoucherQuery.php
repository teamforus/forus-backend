<?php

namespace App\Scopes\Builders;

use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\WebshopWalletMode;
use App\Models\Implementation;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Reimbursement;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QBuilder;
use Illuminate\Support\Facades\DB;

class VoucherQuery
{
    /**
     * @param Builder<Voucher> $query
     * @param Product $product
     * @return Builder<Voucher>
     */
    public static function whereReservationCandidate(Builder $query, Product $product): Builder
    {
        $funds = FundQuery::whereProductsAreApprovedAndActiveFilter(Implementation::activeFundsQuery(), $product);

        if (Implementation::activeKey() === Implementation::KEY_GENERAL) {
            $query->withExists([
                'fund as reservation_pass_required' => static function (Builder $fund) {
                    $fund->whereRelation(
                        'fund_config.implementation',
                        'webshop_reservation_mode',
                        WebshopWalletMode::PassesOnly,
                    );
                },
            ]);
        }

        return self::whereNotExpiredAndActive($query)
            ->whereIn('fund_id', $funds->select('funds.id'))
            ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
            ->whereNull('product_id')
            ->whereNull('product_reservation_id');
    }

    /**
     * @param Builder<Voucher> $query
     * @param int $productId
     * @return Builder<Voucher>
     */
    public static function withReservationActivity(Builder $query, int $productId): Builder
    {
        return $query->withExists([
            'product_reservations as has_unpaid_reservation' => static function (Builder $query) use ($productId) {
                ProductReservationQuery::whereWaitingForPayment($query->where('product_id', $productId));
            },
        ])->withCount([
            'product_reservations as pending_count' => static function (Builder $query) use ($productId) {
                $query->where('product_id', $productId)->where('state', ProductReservation::STATE_PENDING);
            },
            'product_reservations as recently_canceled_count' => static function (Builder $query) use ($productId) {
                ProductReservationQuery::whereRecentlyCanceledByClient($query->where('product_id', $productId));
            },
        ]);
    }

    /**
     * Limit product vouchers to those scannable through the legacy provider API.
     * Reservations use saved terms. Only discounts without a subsidy can be paid externally.
     *
     * @deprecated Used exclusively by the legacy provider API. Remove when the legacy provider endpoints are retired.
     * @param Builder|Relation|Voucher $builder
     * @param string $identity_address
     * @param int $fund_id
     * @param Builder|int|array|null $organization_id Provider organization id
     * @return Builder|Relation|Voucher
     */
    public static function whereProductVouchersScannableByLegacyProvider(
        Builder|Relation|Voucher $builder,
        string $identity_address,
        int $fund_id,
        Builder|int|array|null $organization_id,
    ): Builder|Relation|Voucher {
        $builder->whereHas('product', static function (Builder $builder) use (
            $fund_id,
            $identity_address,
            $organization_id
        ) {
            $builder->whereHas('organization', static function (Builder $builder) use (
                $fund_id,
                $identity_address,
                $organization_id
            ) {
                if ($organization_id !== null) {
                    if ($organization_id instanceof Builder) {
                        $builder->whereIn('organizations.id', $organization_id);
                    } else {
                        $builder->whereIn('organizations.id', (array) $organization_id);
                    }
                }

                OrganizationQuery::whereHasPermissions($builder, $identity_address, Permission::SCAN_VOUCHERS);

                $builder->whereHas('fund_providers', static function (Builder $builder) use ($fund_id) {
                    FundProviderQuery::whereApprovedForFundsFilter($builder, $fund_id, 'allow_products');
                });
            });

            ProductQuery::whereNotInformational($builder);
            ProductQuery::whereNotExpired($builder->whereNull('products.deleted_at'));
            ProductQuery::approvedForFundsFilter($builder, $fund_id, true);

            $builder->where(function (Builder $query) use ($fund_id) {
                $query->whereNotNull('vouchers.product_reservation_id');

                $query->orWhere(function (Builder $issued) use ($fund_id) {
                    $issued->where('products.sold_out', false);

                    self::whereLegacyIssuedPayment($issued, $fund_id);
                });
            });
        });

        self::whereNotExpiredAndActive($builder);

        return $builder->whereDoesntHave('transactions')->where(function (Builder $query) use ($fund_id) {
            $query->whereNull('vouchers.product_reservation_id');

            $query->orWhereHas('product_reservation', function (Builder $reservation) use ($fund_id) {
                $reservation->where('state', ProductReservation::STATE_PENDING);
                $reservation->whereNull('voucher_transaction_id');
                $reservation->whereColumn('product_reservations.product_id', 'vouchers.product_id');
                $reservation->whereColumn('product_reservations.voucher_id', 'vouchers.parent_id');

                $reservation->where(function (Builder $payment) use ($fund_id) {
                    $payment->where(function (Builder $voucher) {
                        $voucher->where('payment_source', ProductPaymentSource::Voucher);
                        $voucher->whereNotIn('price_type', Product::CHECKOUT_PRICE_TYPES);
                    });

                    $payment->orWhere(function (Builder $discount) use ($fund_id) {
                        self::whereLegacyDiscountReservation($discount, $fund_id);
                    });
                });
            });
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereNotExpired(Builder|Relation|Voucher $builder): Builder|Relation|Voucher
    {
        return $builder->where(static function (Builder $builder) {
            $builder->where('vouchers.expire_at', '>=', today());

            $builder->whereHas('fund', static function (Builder $builder) {
                $builder->whereDate('end_date', '>=', today());
            });
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereActive(Builder|Relation|Voucher $builder): Builder|Relation|Voucher
    {
        return $builder->where('state', Voucher::STATE_ACTIVE);
    }

    /**
     * @param Builder $builder
     * @return Builder
     */
    public static function whereNotActive(Builder $builder): Builder
    {
        return $builder->where('state', '!=', Voucher::STATE_ACTIVE);
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereDeactivated(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return $builder->where('state', Voucher::STATE_DEACTIVATED);
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereNotExpiredAndActive(
        Builder|Relation|Voucher $builder
    ): Builder|Relation|Voucher {
        return self::whereNotExpired(self::whereActive($builder));
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereExpired(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return $builder->where(static function (Builder $builder) {
            $builder->where('vouchers.expire_at', '<', today());

            $builder->orWhereHas('fund', static function (Builder $builder) {
                $builder->where('end_date', '<', today());
            });
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereExpiredButActive(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return static::whereActive(static::whereExpired($builder));
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereExpiredOrNotActive(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return $builder->where(function (Builder $builder) {
            $builder->where(fn (Builder $builder) => static::whereExpired($builder));
            $builder->orWhere(fn (Builder $builder) => static::whereNotActive($builder));
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereVisibleToSponsor(
        Builder|Relation|Voucher $builder
    ): Builder|Relation|Voucher {
        return $builder->where(static function (Builder $builder) {
            $builder->whereNotNull('employee_id');

            $builder->orWhere(static function (Builder $builder) {
                $builder->whereNull('employee_id');
                $builder->whereNull('product_id');
            });

            $builder->orWhere(static function (Builder $builder) {
                $builder->whereNull('employee_id');
                $builder->whereNotNull('product_id');
                $builder->whereNull('parent_id');
                $builder->where('returnable', false);
            });
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @param string $q
     * @return Builder|Relation|Voucher
     */
    public static function whereSearchSponsorQuery(
        Builder|Relation|Voucher $builder,
        string $q,
    ): Builder|Relation|Voucher {
        return $builder->where(static function ($builder) use ($q) {
            $builder->where('number', 'LIKE', '%' . ltrim($q, '#') . '%');
            $builder->orWhere('note', 'LIKE', "%$q%");
            $builder->orWhere('activation_code', 'LIKE', "%$q%");
            $builder->orWhere('client_uid', 'LIKE', "%$q%");

            $builder->orWhereHas('identity', function (Builder $builder) use ($q) {
                $builder->whereRelation('primary_email', 'email', 'LIKE', "%$q%");
                $builder->orWhereRelation('record_bsn', 'value', 'LIKE', "%$q%");
            });

            $builder->orWhereHas('voucher_relation', function (Builder $builder) use ($q) {
                $builder->where('bsn', 'LIKE', "%$q%");
            });

            $builder->orWhereHas('physical_cards', function (Builder $builder) use ($q) {
                $builder->where('code', 'LIKE', "%$q%");
            });

            $builder->orWhereHas('voucher_records', function (Builder $builder) use ($q) {
                $builder->where('value', 'LIKE', "%$q%");
            });

            if (ctype_digit($q)) {
                $builder->orWhere('id', '=', $q);
            }
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @param bool $inUse
     * @return Builder|Relation|Voucher
     */
    public static function whereInUseQuery(
        Builder|Relation|Voucher $builder,
        bool $inUse = true,
    ): Builder|Relation|Voucher {
        return $builder->where(static function (Builder $builder) use ($inUse) {
            if ($inUse) {
                $builder->whereHas('transactions');
                $builder->orWhereHas('product_vouchers');
            } else {
                $builder->whereDoesntHave('transactions');
                $builder->whereDoesntHave('product_vouchers');
            }
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @param Carbon|null $fromDate
     * @param Carbon|null $toDate
     * @return Builder|Relation|Voucher
     */
    public static function whereInUseDateQuery(
        Builder|Relation|Voucher $builder,
        Carbon $fromDate = null,
        Carbon $toDate = null,
    ): Builder|Relation|Voucher {
        if ($fromDate) {
            $builder->where('first_use_date', '>=', $fromDate);
        }

        if ($toDate) {
            $builder->where('first_use_date', '<=', $toDate);
        }

        return $builder;
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereIsProductVoucher(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return $builder->where(static function (Builder $builder) {
            $builder->whereNotNull('parent_id');

            $builder->where(static function (Builder $builder) {
                $builder->whereDoesntHave('product_reservation');
                $builder->orWhereHas('product_reservation', function (Builder $builder) {
                    $builder->whereIn('state', [
                        ProductReservation::STATE_WAITING,
                        ProductReservation::STATE_PENDING,
                        ProductReservation::STATE_ACCEPTED,
                    ]);
                });
            });
        });
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereIsProductVoucherWithoutTransactions(
        Builder|Relation|Voucher $builder
    ): Builder|Relation|Voucher {
        return self::whereIsProductVoucher($builder)->whereDoesntHave('transactions');
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereNotInUseQuery(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        return static::whereInUseQuery($builder, false);
    }

    /**
     * @param Builder|Relation|Voucher $query
     * @return Builder|Relation|Voucher
     */
    public static function whereHasBalance(
        Builder|Relation|Voucher $query
    ): Builder|Relation|Voucher {
        $selectQuery = Voucher::fromSub(self::addBalanceFields(Voucher::query()), 'vouchers');

        $selectQuery->where(function (Builder $builder) {
            $builder->where(fn (Builder $q) => static::whereIsProductVoucherWithoutTransactions($q));

            $builder->orWhere(function (Builder $builder) {
                $builder->whereNull('parent_id');
                $builder->where('balance', '>', 0);
            });
        });

        return $query->whereIn('id', $selectQuery->select('id'));
    }

    /**
     * @param Builder|Relation|Voucher $query
     * @return Builder|Relation|Voucher
     */
    public static function whereHasBalanceIsActiveAndNotExpired(
        Builder|Relation|Voucher $query,
    ): Builder|Relation|Voucher {
        return self::whereHasBalance(self::whereNotExpiredAndActive($query));
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @return Builder|Relation|Voucher
     */
    public static function whereEligibleForSponsorPayout(
        Builder|Relation|Voucher $builder,
    ): Builder|Relation|Voucher {
        $builder->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER);
        $builder->whereNotNull('identity_id');
        $builder->whereNull('product_id');
        $builder->whereNull('product_reservation_id');

        return self::whereHasBalanceIsActiveAndNotExpired($builder);
    }

    /**
     * @param Builder|Relation|Voucher $query
     * @return Builder|Relation|Voucher
     */
    public static function addBalanceFields(
        Builder|Relation|Voucher $query,
    ): Builder|Relation|Voucher {
        return $query->addSelect([
            'balance' => self::balanceSubQuery(),
        ]);
    }

    /**
     * @return QBuilder
     */
    public static function balanceSubQuery(): QBuilder
    {
        $selectQuery = DB::query()->select([
            'amount_total' => static::voucherTotalAmountSubQuery(),
            'amount_spent' => static::voucherAmountSpentSubQuery(),
        ]);

        return DB::query()
            ->fromSub($selectQuery, 'voucher_payouts')
            ->selectRaw('`voucher_payouts`.`amount_total` - `voucher_payouts`.`amount_spent`');
    }

    /**
     * @param Builder|Relation|Voucher $builder
     * @param Reimbursement|null $reimbursement
     * @return Builder|Relation|Voucher
     */
    public static function whereAllowReimbursements(
        Builder|Relation|Voucher $builder,
        ?Reimbursement $reimbursement = null,
    ): Builder|Relation|Voucher {
        return $builder->where(function (Builder $builder) use ($reimbursement) {
            $builder->where(function (Builder $builder) use ($reimbursement) {
                VoucherQuery::whereNotExpiredAndActive($builder);

                if ($reimbursement) {
                    $builder->orWhere('id', $reimbursement->voucher_id);
                }
            });

            $builder->whereNull('product_id');
            $builder->whereNull('product_reservation_id');
            $builder->whereRelation('fund.fund_config', 'allow_reimbursements', true);
        });
    }

    /**
     * @param Builder $product
     * @param int $fundId
     * @return void
     */
    private static function whereLegacyIssuedPayment(Builder $product, int $fundId): void
    {
        $product->where(function (Builder $query) use ($fundId) {
            ProductQuery::whereWithoutApproval($query, $fundId);

            $query->orWhereHas('fund_provider_products', function (Builder $approval) use ($fundId) {
                $latest = FundProviderProductQuery::latestApprovalIdForFund($fundId);

                $approval->where('fund_provider_products.id', $latest);

                $approval->where(function (Builder $source) {
                    $source->where('payment_source', ProductPaymentSource::Voucher);
                    $source->orWhereIn('products.price_type', Product::PRICE_DISCOUNT_TYPES);
                });

                FundProviderProductQuery::whereCompatibleWithoutCheckoutPrice($approval);
            });
        });

        $product->where(function (Builder $query) {
            $query->whereNotIn('products.price_type', Product::PRICE_DISCOUNT_TYPES);

            $query->orWhereExists(DB::table('funds')
                ->whereColumn('funds.id', 'vouchers.fund_id')
                ->where('funds.external_payment_min_voucher_balance', '<=', self::voucherTotalAmountSubQuery()));
        });
    }

    /**
     * @param Builder $reservation
     * @param int $fundId
     * @return void
     */
    private static function whereLegacyDiscountReservation(Builder $reservation, int $fundId): void
    {
        $reservation->whereIn('price_type', Product::PRICE_DISCOUNT_TYPES);
        $reservation->where('payment_source', ProductPaymentSource::External);
        $reservation->where('vouchers.amount', 0);
        $reservation->where('amount', 0);
        $reservation->whereRaw('COALESCE(amount_voucher, 0) = 0');
        $reservation->whereRaw('COALESCE(amount_extra, 0) = 0');
        $reservation->where('amount_external', 0);

        $reservation->where(function (Builder $terms) use ($fundId) {
            $terms->whereNull('fund_provider_product_id');

            $terms->orWhereHas('fund_provider_product_with_trashed', function (Builder $approval) use ($fundId) {
                $approval->whereColumn('fund_provider_products.product_id', 'product_reservations.product_id');

                $approval->whereHas('fund_provider', function (Builder $provider) use ($fundId) {
                    $provider->where('fund_id', $fundId);

                    $provider->whereExists(DB::table('products')
                        ->whereColumn('products.id', 'product_reservations.product_id')
                        ->whereColumn('products.organization_id', 'fund_providers.organization_id'));
                });

                FundProviderProductQuery::whereNoSubsidyDue($approval);
            });
        });
    }

    /**
     * @return Builder|VoucherTransaction
     */
    private static function voucherTotalAmountSubQuery(): Builder|VoucherTransaction
    {
        return VoucherTransaction::query()
            ->where(fn ($builder) => VoucherTransactionQuery::whereIncoming($builder))
            ->whereColumn('vouchers.id', 'voucher_transactions.voucher_id')
            ->selectRaw('IFNULL(sum(voucher_transactions.amount), 0) + `vouchers`.`amount`');
    }

    /**
     * @return QBuilder
     */
    private static function voucherAmountSpentSubQuery(): QBuilder
    {
        $selectQuery = DB::query()->select([
            'transactions_amount' => VoucherTransaction::query()
                ->where(fn ($builder) => VoucherTransactionQuery::whereOutgoing($builder))
                ->whereColumn('vouchers.id', 'voucher_transactions.voucher_id')
                ->selectRaw('IFNULL(sum(IFNULL(voucher_transactions.amount_voucher, voucher_transactions.amount)), 0)'),
            'vouchers_amount' => VoucherSubQuery::getReservationOrProductVoucherSubQuery()
                ->selectRaw('IFNULL(sum(product_vouchers.amount), 0)'),
            'reimbursements_pending_amount' => Reimbursement::query()
                ->whereColumn('reimbursements.voucher_id', 'vouchers.id')
                ->where('reimbursements.state', Reimbursement::STATE_PENDING)
                ->selectRaw('IFNULL(sum(reimbursements.amount), 0)'),
        ]);

        return DB::query()
            ->fromSub($selectQuery, 'voucher_payouts')
            ->selectRaw('`transactions_amount` + `vouchers_amount` + `reimbursements_pending_amount`');
    }
}
