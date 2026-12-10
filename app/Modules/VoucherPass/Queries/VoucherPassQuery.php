<?php

namespace App\Modules\VoucherPass\Queries;

use App\Models\Fund;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Database\Eloquent\Builder;

class VoucherPassQuery
{
    /**
     * @param int $identityId
     * @return Builder<VoucherPass>
     */
    public static function forIdentity(int $identityId): Builder
    {
        return VoucherPass::query()->where(function (Builder $query) use ($identityId) {
            $query->where('owner_identity_id', $identityId);
            $query->orWhere('target_identity_id', $identityId);
        });
    }

    /**
     * @param Builder<VoucherPass> $query
     * @param string $state
     * @return Builder<VoucherPass>
     */
    public static function whereEffectiveState(Builder $query, string $state): Builder
    {
        if ($state === VoucherPass::STATE_DEACTIVATED) {
            return $query->where(function (Builder $query) {
                $query->where('state', VoucherPass::STATE_DEACTIVATED);
                $query->orWhere('deactivated_by_owner', true);
            });
        }

        return $query->where('state', $state)->where('deactivated_by_owner', false);
    }

    /**
     * @param VoucherPass $pass
     * @param bool $includeReservations
     * @return Builder<Voucher>
     */
    public static function vouchers(VoucherPass $pass, bool $includeReservations = false): Builder
    {
        $query = Voucher::query()
            ->where('identity_id', $pass->owner_identity_id)
            ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
            ->whereIn('fund_id', self::fundsQuery($pass)->select('funds.id'));

        if (!$includeReservations) {
            $query->whereDoesntHave('product_reservation');
        }

        return $query;
    }

    /**
     * @param VoucherPass $pass
     * @return Builder<ProductReservation>
     */
    public static function reservations(VoucherPass $pass): Builder
    {
        return ProductReservation::query()->whereIn('voucher_id', self::vouchers($pass)->select('vouchers.id'));
    }

    /**
     * @param VoucherPass $pass
     * @return Builder<VoucherTransaction>
     */
    public static function transactions(VoucherPass $pass): Builder
    {
        return VoucherTransaction::query()->whereIn(
            'voucher_id',
            self::vouchers($pass, includeReservations: true)->select('id'),
        );
    }

    /**
     * @param VoucherPass $pass
     * @return Builder<Fund>
     */
    private static function fundsQuery(VoucherPass $pass): Builder
    {
        $explicitFunds = $pass->explicit_funds()->select('funds.id')->getQuery();

        return Fund::query()
            ->where('funds.organization_id', $pass->organization_id)
            ->where(function (Builder $query) use ($explicitFunds, $pass) {
                $query->whereIn('funds.id', $explicitFunds);

                $query->orWhere(function (Builder $query) use ($explicitFunds, $pass) {
                    $query->whereNotExists($explicitFunds);

                    $query->whereHas('voucher_pass_types', function (Builder $query) use ($pass) {
                        $query->where('voucher_pass_types.organization_id', $pass->organization_id);
                        $query->whereKey($pass->voucher_pass_type_id);
                    });
                });
            });
    }
}
