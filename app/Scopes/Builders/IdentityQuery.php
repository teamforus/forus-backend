<?php

namespace App\Scopes\Builders;

use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\IdentityEmail;
use App\Models\Profile;
use App\Models\Reimbursement;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

class IdentityQuery
{
    /**
     * @param Builder|Relation|Identity $builder
     * @param Fund $fund
     * @param bool $withReservations
     * @return Builder|Relation|Identity
     */
    public static function appendVouchersCountFields(
        Builder|Relation|Identity $builder,
        Fund $fund,
        bool $withReservations = false,
    ): Builder|Relation|Identity {
        $vouchersQuery = $fund
            ->vouchers()
            ->selectRaw('count(*)')
            ->whereColumn('vouchers.identity_id', 'identities.id');

        if (!$withReservations) {
            $vouchersQuery->whereNull('product_reservation_id');
        }

        return $builder->addSelect([
            'count_vouchers' => clone $vouchersQuery,
            'count_vouchers_active' => VoucherQuery::whereNotExpiredAndActive(clone $vouchersQuery),
            'count_vouchers_active_with_balance' => VoucherQuery::whereHasBalanceIsActiveAndNotExpired(clone $vouchersQuery),
        ]);
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @param int $organizationId
     * @param int|null $fundId
     * @return Builder|Relation|Identity
     */
    public static function appendOrganizationCountFields(
        Builder|Relation|Identity $builder,
        int $organizationId,
        ?int $fundId = null,
    ): Builder|Relation|Identity {
        $whereFund = function (Builder $builder) use ($organizationId, $fundId) {
            $builder->where('organization_id', $organizationId);

            if ($fundId) {
                $builder->where('id', $fundId);
            }
        };

        return $builder->afterQuery(fn (Collection $identities) => $identities->loadCount([
            'vouchers as count_vouchers' => fn (Builder $builder) => VoucherQuery::whereVisibleToSponsor($builder)
                ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
                ->whereHas('fund', $whereFund),
            'reimbursements as count_reimbursements' => fn (Builder $builder) => $builder
                ->where('reimbursements.state', '!=', Reimbursement::STATE_DRAFT)
                ->whereHas('voucher.fund', $whereFund),
        ]));
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @return Builder|Relation|Identity
     */
    public static function appendEmailField(
        Builder|Relation|Identity $builder,
    ): Builder|Relation|Identity {
        return $builder->addSelect([
            'email' => IdentityEmail::query()
                ->whereColumn('identities.address', 'identity_emails.identity_address')
                ->where('primary', true)
                ->select('email'),
        ]);
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @param string $bsn
     * @return Builder|Relation|Identity
     */
    public static function whereBsnLike(
        Builder|Relation|Identity $builder,
        string $bsn,
    ): Builder|Relation|Identity {
        return $builder->whereHas('records', function (Builder $builder) use ($bsn) {
            $builder->where('value', 'LIKE', "%$bsn%");
            $builder->whereRelation('record_type', 'record_types.key', '=', 'bsn');
        });
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @param array|int $organizationId
     * @param array|int|null $fundId
     * @return Builder|Relation|Identity
     */
    public static function relatedToOrganization(
        Builder|Relation|Identity $builder,
        array|int $organizationId,
        array|int $fundId = null,
    ): Builder|Relation|Identity {
        return $builder->where(function (Builder|Relation|Identity $builder) use ($organizationId, $fundId) {
            $builder->whereHas('vouchers.fund', function (Builder $builder) use ($organizationId, $fundId) {
                $builder->whereIn('organization_id', (array) $organizationId);

                if ($fundId) {
                    $builder->whereIn('id', (array) $fundId);
                }
            });

            $builder->orWhereHas('fund_requests.fund', function (Builder $builder) use ($organizationId, $fundId) {
                $builder->whereIn('organization_id', (array) $organizationId);

                if ($fundId) {
                    $builder->whereIn('id', (array) $fundId);
                }
            });

            $builder->orWhere(function (Builder $builder) use ($organizationId) {
                $builder->where('type', Identity::TYPE_PROFILE);
                $builder->where('creator_organization_id', (array) $organizationId);
            });

            if (!$fundId) {
                $builder->orWhereHas(
                    'identity_provider_requester_membership.connection',
                    fn (Builder $builder) => $builder->whereIn('organization_id', (array) $organizationId),
                );

                $builder->orWhereHas('profiles', fn (Builder|Profile $query) => $query
                    ->whereIn('organization_id', (array) $organizationId)
                    ->whereHas('identity.identity_provider_managed_membership.connection', fn (Builder $query) => $query
                        ->whereColumn('identity_provider_connections.organization_id', 'profiles.organization_id')));

                $builder->orWhereHas('profiles', fn (Builder|Profile $query) => $query
                    ->whereIn('organization_id', (array) $organizationId)
                    ->whereHas('requester_import_rows', fn (Builder $query) => $query
                        ->whereColumn('requester_import_rows.organization_id', 'profiles.organization_id')));
            }
        });
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @param Identity $identity
     * @param Fund $fund
     * @return Builder|Relation|Identity
     */
    public static function whereHasPartnerBsnRecord(
        Builder|Relation|Identity $builder,
        Identity $identity,
        Fund $fund,
    ): Builder|Relation|Identity {
        return $builder->whereHas('records', function (Builder $builder) use ($identity, $fund) {
            $builder->where(function (Builder $builder) use ($identity, $fund) {
                $builder->whereRelation('record_type', 'record_types.key', '=', 'partner_bsn');
                $builder->whereIn('value', array_filter([$identity?->bsn]));

                $builder->whereHas('validations', function (Builder $query) use ($fund) {
                    $startDate = $fund->fund_config?->record_validity_start_date;
                    $trustedDays = $fund->getTrustedDays('partner_bsn');

                    RecordValidationQuery::whereStillTrustedQuery($query, $trustedDays, $startDate);
                    RecordValidationQuery::whereTrustedByQuery($query, $fund);
                });
            });

            $builder->orWhere(function (Builder $builder) use ($identity, $fund) {
                $builder->whereRelation('record_type', 'record_types.key', '=', 'bsn');
                $builder->whereIn('value', array_filter([
                    $fund->getTrustedRecordOfType($identity, 'partner_bsn')?->value,
                ]));
            });
        });
    }

    /**
     * @param Builder|Relation|Identity $builder
     * @param Identity $identity
     * @param Fund $fund
     * @return Builder|Relation|Identity
     */
    public static function whereHasPendingFundRequestPartnerBsnRecord(
        Builder|Relation|Identity $builder,
        Identity $identity,
        Fund $fund,
    ): Builder|Relation|Identity {
        return $builder->whereHas('fund_requests', function (Builder $builder) use ($identity, $fund) {
            $builder->where('fund_id', $fund->id);
            $builder->where('state', FundRequest::STATE_PENDING);

            $builder->whereHas('records', function (Builder $builder) use ($identity) {
                $builder->where('record_type_key', 'partner_bsn');
                $builder->whereIn('value', array_filter([$identity->bsn]));
            });
        });
    }
}
