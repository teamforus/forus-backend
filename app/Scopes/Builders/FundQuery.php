<?php

namespace App\Scopes\Builders;

use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundProvider;
use App\Models\Implementation;
use App\Models\Product;
use App\Models\Voucher;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class FundQuery
{
    /**
     * @param Builder|Relation|Fund $query
     * @param int|null $identityId
     * @return Builder|Relation|Fund
     */
    public static function whereInWallet(Builder|Relation|Fund $query, ?int $identityId): Builder|Relation|Fund
    {
        if ($identityId === null) {
            return $query->whereIn('funds.id', []);
        }

        $vouchers = VoucherQuery::whereNotExpiredAndActive(Voucher::query())
            ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
            ->whereDoesntHave('product_reservation')
            ->select('vouchers.fund_id');

        $owned = (clone $vouchers)->where('identity_id', $identityId);
        $shared = VoucherPassQuery::whereVouchersSharedWith($vouchers, $identityId);

        return $query->where(function (Builder $query) use ($owned, $shared) {
            $query->whereIn('funds.id', $owned);
            $query->orWhereIn('funds.id', $shared);
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereVoucherCreationFromProfilesFilter(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return $query
            ->where('external', false)
            ->whereDate('end_date', '>=', today())
            ->whereHas('fund_config', function (Builder $query) {
                $query->where('is_configured', true);
                $query->where('outcome_type', '!=', FundConfig::OUTCOME_TYPE_PAYOUT);
            })
            ->where(function (Builder $query) {
                $query->where('state', Fund::STATE_ACTIVE);

                $query->orWhere(function (Builder $query) {
                    $query->where('state', Fund::STATE_PAUSED);
                    $query->whereDate('start_date', '>', today());
                });
            });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereActiveFilter(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return $query
            ->where('state', Fund::STATE_ACTIVE)
            ->whereDate('end_date', '>=', today());
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereNotActiveFilter(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return $query->where(function (Builder $builder) {
            $builder->where('state', '!=', Fund::STATE_ACTIVE);
            $builder->orWhereDate('end_date', '<', today());
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param bool $includeArchived
     * @param bool $includeExternal
     * @return Builder|Relation|Fund
     */
    public static function whereActiveOrClosedFilter(
        Builder|Relation|Fund $query,
        bool $includeArchived = true,
        bool $includeExternal = true,
    ): Builder|Relation|Fund {
        return $query->whereIn('state', [
            Fund::STATE_ACTIVE, Fund::STATE_CLOSED,
        ])->where(function (Builder $builder) use ($includeArchived, $includeExternal) {
            if (!$includeArchived) {
                $builder->where('archived', false);
            }

            if (!$includeExternal) {
                $builder->where('external', false);
            }
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param Product $product
     * @return Builder|Relation|Fund
     * @noinspection PhpUnused
     */
    public static function whereProductsAreApprovedFilter(
        Builder|Relation|Fund $query,
        Product $product,
    ): Builder|Relation|Fund {
        if ($product->sponsor_organization_id) {
            $query->where('organization_id', $product->sponsor_organization_id);
        }

        return $query->whereHas('providers', static function (Builder $query) use ($product) {
            $query->where('organization_id', $product->organization_id);
            $query->where('excluded', false);

            FundProviderQuery::whereProductApproved($query, $product->id);
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param Product $product
     * @return Builder|Relation|Fund
     */
    public static function whereProductsAreApprovedAndActiveFilter(
        Builder|Relation|Fund $query,
        Product $product,
    ): Builder|Relation|Fund {
        return self::whereProductsAreApprovedFilter(self::whereActiveFilter($query), $product);
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param int|array $organization_id
     * @return Builder|Relation|Fund
     */
    public static function whereHasProviderFilter(
        Builder|Relation|Fund $query,
        int|array $organization_id,
    ): Builder|Relation|Fund {
        return $query->whereHas('providers.organization', static function (
            Builder $builder
        ) use ($organization_id) {
            $builder->whereIn('organizations.id', (array) $organization_id);
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param string $q
     * @return Builder|Relation|Fund
     */
    public static function whereQueryFilter(
        Builder|Relation|Fund $query,
        string $q,
    ): Builder|Relation|Fund {
        return $query->where(function (Builder $builder) use ($q) {
            $builder->where('name', 'LIKE', "%$q%");
            $builder->orWhere('description_text', 'LIKE', "%$q%");
            $builder->orWhere('description_short', 'LIKE', "%$q%");
            $builder->orWhereRelation('organization', 'organizations.name', 'LIKE', "%$q%");
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param array $states
     * @return Builder|Relation|Fund
     */
    public static function sortByState(
        Builder|Relation|Fund $query,
        array $states,
    ): Builder|Relation|Fund {
        foreach ($states as $state) {
            $query->orderByRaw('`funds`.`state` = ? DESC', [$state]);
        }

        return $query;
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereIsConfiguredByForus(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return $query->whereHas('fund_config', static function (Builder $query) {
            return $query->where('is_configured', true);
        });
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereIsInternal(Builder|Relation|Fund $query): Builder|Relation|Fund
    {
        return $query->where('external', false);
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereUsesInternalVouchers(Builder|Relation|Fund $query): Builder|Relation|Fund
    {
        return $query->whereRelation('fund_config', 'vouchers_type', FundConfig::VOUCHERS_TYPE_INTERNAL);
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereExpired(Builder|Relation|Fund $query): Builder|Relation|Fund
    {
        return $query->where('end_date', '<', now()->format('Y-m-d'));
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereIsInternalConfiguredAndActive(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return self::whereActiveFilter(self::whereIsInternalAndConfigured($query));
    }

    /**
     * @param Builder<Fund> $query
     * @param Implementation $implementation
     * @return Builder<Fund>
     */
    public static function whereAcceptsDirectRequests(Builder $query, Implementation $implementation): Builder
    {
        return self::whereActiveFilter(self::whereIsInternal($query))
            ->where('archived', false)
            ->whereRelation('fund_config', [
                'implementation_id' => $implementation->id,
                'is_configured' => true,
                'allow_direct_requests' => true,
                'allow_fund_requests' => true,
            ]);
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereIsInternalAndConfigured(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return self::whereIsInternal(self::whereIsConfiguredByForus($query));
    }

    /**
     * @param Builder|Relation|Fund $query
     * @return Builder|Relation|Fund
     */
    public static function whereIsInternalConfiguredAndNotClosed(
        Builder|Relation|Fund $query,
    ): Builder|Relation|Fund {
        return self::whereIsInternalAndConfigured($query)
            ->where('state', '!=', Fund::STATE_CLOSED);
    }

    /**
     * @param Builder|Relation|Fund $query
     * @param int|int[] $organizationId
     * @return Relation|Builder|Fund
     */
    public static function whereProviderProductsRequired(
        Builder|Relation|Fund $query,
        int | array $organizationId,
    ): Relation|Builder|Fund {
        return $query
            ->where('archived', false)
            ->whereRelation('fund_config', 'provider_products_required', true)
            ->whereHas('fund_providers', function (Builder $builder) use ($organizationId) {
                $builder->where('state', '!=', FundProvider::STATE_REJECTED);
                $builder->whereIn('organization_id', (array) $organizationId);
                $builder->doesntHave('organization.products');
            });
    }
}
