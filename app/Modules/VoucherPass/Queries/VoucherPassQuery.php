<?php

namespace App\Modules\VoucherPass\Queries;

use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoucherPassQuery
{
    /**
     * @param HasMany $query
     * @param string[] $extraKeys
     * @return void
     */
    public static function loadOwnerProfileRecords(HasMany $query, array $extraKeys = []): void
    {
        $query->whereNull('deleted_at')->whereHas('record_type', static function (Builder $query) use ($extraKeys) {
            $query->whereIn('key', [
                'given_name', 'family_name_prefix', 'family_name', 'birth_date', 'municipality_code',
                ...$extraKeys,
            ]);
        })->with('record_type');
    }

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
            ->whereExists(self::coveringPassesQuery()->whereKey($pass->id));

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
     * @param Builder<Voucher> $vouchers
     * @param int $identityId
     * @return Builder<Voucher>
     */
    public static function whereVouchersSharedWith(Builder $vouchers, int $identityId): Builder
    {
        $passes = self::coveringPassesQuery()->where('target_identity_id', $identityId);

        self::whereEffectiveState($passes, VoucherPass::STATE_ACTIVE);

        return $vouchers->whereExists($passes);
    }

    /**
     * @return Builder<VoucherPass>
     */
    private static function coveringPassesQuery(): Builder
    {
        $matchingFund = static function (Builder $query) {
            $query->whereColumn('funds.id', 'vouchers.fund_id');
            $query->whereColumn('funds.organization_id', 'voucher_passes.organization_id');
        };

        return VoucherPass::query()
            ->whereColumn('voucher_passes.owner_identity_id', 'vouchers.identity_id')
            ->where(function (Builder $query) use ($matchingFund) {
                $query->whereHas('explicit_funds', $matchingFund);

                $query->orWhere(function (Builder $query) use ($matchingFund) {
                    $query->whereDoesntHave('explicit_funds');

                    $query->whereHas('type', function (Builder $query) use ($matchingFund) {
                        $query->whereColumn('voucher_pass_types.organization_id', 'voucher_passes.organization_id');
                        $query->whereHas('funds', $matchingFund);
                    });
                });
            });
    }
}
