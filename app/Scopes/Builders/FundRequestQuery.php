<?php

namespace App\Scopes\Builders;

use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\Organization;
use App\Models\Permission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class FundRequestQuery
{
    /**
     * @param Builder|Relation|FundRequest $builder
     * @param array|int $identityIds
     * @return Builder|Relation|FundRequest
     */
    public static function whereApprovedAndVoucherIsActive(
        Builder|Relation|FundRequest $builder,
        array|int $identityIds,
    ): Builder|Relation|FundRequest {
        return $builder->where(function (Builder $builder) use ($identityIds) {
            $builder
                ->whereHas('fund.vouchers', static function (Builder $builder) {
                    $builder->whereColumn('vouchers.identity_id', 'fund_requests.identity_id');
                    VoucherQuery::whereNotExpired($builder);
                })
                ->where('state', FundRequest::STATE_APPROVED)
                ->whereIn('identity_id', (array) $identityIds);
        });
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param array|int $identityIds
     * @return Builder|Relation|FundRequest
     */
    public static function whereIsPending(
        Builder|Relation|FundRequest $builder,
        array|int $identityIds,
    ): Builder|Relation|FundRequest {
        return $builder
            ->where('state', FundRequest::STATE_PENDING)
            ->whereIn('identity_id', (array) $identityIds);
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param array|int $identityIds
     * @return Builder|Relation|FundRequest
     */
    public static function wherePendingOrApprovedAndVoucherIsActive(
        Builder|Relation|FundRequest $builder,
        array|int $identityIds,
    ): Builder|Relation|FundRequest {
        return $builder->where(function (Builder $builder) use ($identityIds) {
            $builder->where(fn (Builder $builder) => static::whereApprovedAndVoucherIsActive($builder, $identityIds));
            $builder->orWhere(fn (Builder $builder) => static::whereIsPending($builder, $identityIds));
        });
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param Organization $organization
     * @return Builder|Relation|FundRequest
     */
    public static function whereHasPayoutBankAccountRecordsForOrganization(
        Builder|Relation|FundRequest $builder,
        Organization $organization,
    ): Builder|Relation|FundRequest {
        $builder = $builder
            ->where('state', FundRequest::STATE_APPROVED)
            ->whereRelation('fund', 'organization_id', $organization->id)
            ->whereHas('vouchers', fn (Builder $builder) => VoucherQuery::whereNotExpiredAndActive($builder));

        return static::whereHasPayoutBankAccountRecords($builder);
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereHasPayoutBankAccountRecords(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return $builder
            ->whereHas('records', function (Builder $builder) {
                $builder
                    ->whereNotNull('fund_request_records.value')
                    ->where('fund_request_records.value', '!=', '')
                    ->join('fund_configs', 'fund_configs.fund_id', '=', 'fund_requests.fund_id')
                    ->whereColumn(
                        'fund_request_records.record_type_key',
                        'fund_configs.iban_record_key',
                    );
            })
            ->whereHas('records', function (Builder $builder) {
                $builder
                    ->whereNotNull('fund_request_records.value')
                    ->where('fund_request_records.value', '!=', '')
                    ->join('fund_configs', 'fund_configs.fund_id', '=', 'fund_requests.fund_id')
                    ->whereColumn(
                        'fund_request_records.record_type_key',
                        'fund_configs.iban_name_record_key',
                    );
            });
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param int $organizationId
     * @return Builder|Relation|FundRequest
     */
    public static function whereEligibleAsSponsorProfileBankAccountSource(
        Builder|Relation|FundRequest $builder,
        int $organizationId,
    ): Builder|Relation|FundRequest {
        return $builder
            ->where('state', FundRequest::STATE_APPROVED)
            ->whereRelation('fund', 'organization_id', $organizationId)
            ->whereHas('fund.vouchers', function (Builder $builder) {
                $builder->whereColumn('vouchers.identity_id', 'fund_requests.identity_id');
                VoucherQuery::whereNotExpiredAndActive($builder);
            })
            ->whereHas('records', function (Builder $builder) {
                FundRequestRecordQuery::whereIsFirstOfType($builder)
                    ->where('value', '!=', '')
                    ->whereHas('fund_request.fund.fund_config', function (Builder $builder) {
                        $builder->whereColumn('iban_record_key', 'fund_request_records.record_type_key');
                    });
            })
            ->whereHas('records', function (Builder $builder) {
                FundRequestRecordQuery::whereIsFirstOfType($builder)
                    ->where('value', '!=', '')
                    ->whereHas('fund_request.fund.fund_config', function (Builder $builder) {
                        $builder->whereColumn('iban_name_record_key', 'fund_request_records.record_type_key');
                    });
            });
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param string $q
     * @param bool $searchBsn
     * @return Builder|Relation|FundRequest
     */
    public static function whereQueryFilter(
        Builder|Relation|FundRequest $builder,
        string $q,
        bool $searchBsn,
    ): Builder|Relation|FundRequest {
        return $builder->where(function (Builder $query) use ($q, $searchBsn) {
            $query->whereHas('fund', static function (Builder $builder) use ($q) {
                $builder->where('name', 'LIKE', "%$q%");
            });

            $query->orWhereHas('identity.primary_email', static function (Builder $builder) use ($q) {
                $builder->where('email', 'LIKE', "%$q%");
            });

            if ($searchBsn) {
                $query->orWhereHas('identity', static function (Builder $builder) use ($q) {
                    IdentityQuery::whereBsnLike($builder, $q);
                });
            }

            if (ctype_digit($q)) {
                $query->orWhere('id', '=', $q);
            }
        });
    }

    /**
     * @param Builder|Relation|FundRequest $query
     * @param Employee $employee
     * @return Builder|Relation|FundRequest
     */
    public static function whereEmployeeIsValidatorOrSupervisor(
        Builder|Relation|FundRequest $query,
        Employee $employee,
    ): Builder|Relation|FundRequest {
        return $query->where(static function (Builder $builder) use ($employee) {
            // validator
            $builder->where(fn (Builder $q) => static::whereEmployeeCanBeValidator($q, $employee));

            // supervisor
            $builder->orWhere(fn (Builder $q) => static::whereEmployeeIsValidatorsSupervisor($q, $employee));
        });
    }

    /**
     * @param Builder|Relation|FundRequest $query
     * @param Employee $employee
     * @return Builder|Relation|FundRequest
     */
    public static function whereEmployeeCanBeValidator(
        Builder|Relation|FundRequest $query,
        Employee $employee,
    ): Builder|Relation|FundRequest {
        return $query->where(fn (Builder $q) => static::whereSponsorEmployeeHasPermission($q, $employee, [
            Permission::VALIDATE_RECORDS,
        ]));
    }

    /**
     * @param Builder|Relation|FundRequest $query
     * @param Employee $employee
     * @return Builder|Relation|FundRequest
     */
    public static function whereEmployeeIsValidatorsSupervisor(
        Builder|Relation|FundRequest $query,
        Employee $employee,
    ): Builder|Relation|FundRequest {
        return $query->where(fn (Builder $q) => static::whereSponsorEmployeeHasPermission($q, $employee, [
            Permission::MANAGE_VALIDATORS,
        ]));
    }

    /**
     * @param Builder|Relation|FundRequest $query
     * @param Employee $employee
     * @param array|string $permission
     * @return Builder|Relation|FundRequest
     */
    public static function whereSponsorEmployeeHasPermission(
        Builder|Relation|FundRequest $query,
        Employee $employee,
        array|string $permission,
    ): Builder|Relation|FundRequest {
        $funds = Fund::query()
            ->whereHas('organization', function (Builder $q) use ($employee, $permission) {
                $q->where('id', $employee->organization_id);
                OrganizationQuery::whereHasPermissions($q, $employee->identity_address, $permission);
            })
            ->select('id');

        return $query->whereIn('fund_id', $funds);
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereGroupStatePending(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return self::whereNotExpired($builder->where('state', FundRequest::STATE_PENDING)->whereNull('employee_id'));
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereGroupStateAssigned(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return self::whereNotExpired($builder->where('state', FundRequest::STATE_PENDING)->whereNotNull('employee_id'));
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereGroupStateResolved(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return self::whereNotExpired($builder->whereIn('fund_requests.state', FundRequest::STATES_RESOLVED));
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereGroupStateExpired(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return self::whereExpired($builder);
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @return Builder|Relation|FundRequest
     */
    public static function whereExpired(
        Builder|Relation|FundRequest $builder,
    ): Builder|Relation|FundRequest {
        return $builder->where(function (Builder $builder) {
            $builder->where('fund_requests.expire_at', '<', today());

            $builder->orWhereHas('fund', function (Builder $builder) {
                $builder->where('end_date', '<', today());
            });
        });
    }

    /**
     * @param Builder|Relation|FundRequest $query
     * @return Builder|Relation|FundRequest
     */
    public static function whereNotExpired(
        Builder|Relation|FundRequest $query,
    ): Builder|Relation|FundRequest {
        return $query->where(function (Builder $builder) {
            $builder->where(function (Builder $builder) {
                $builder->whereNull('fund_requests.expire_at');
                $builder->orWhere('fund_requests.expire_at', '>=', today());
            });

            $builder->whereHas('fund', function (Builder $builder) {
                $builder->whereDate('end_date', '>=', today());
            });
        });
    }

    /**
     * @param Builder|Relation|FundRequest $builder
     * @param string|null $stateGroup
     * @return Builder|Relation|FundRequest
     */
    public static function whereGroupState(
        Builder|Relation|FundRequest $builder,
        ?string $stateGroup = null,
    ): Builder|Relation|FundRequest {
        return match ($stateGroup) {
            'pending' => self::whereGroupStatePending($builder),
            'assigned' => self::whereGroupStateAssigned($builder),
            'resolved' => self::whereGroupStateResolved($builder),
            'expired' => self::whereGroupStateExpired($builder),
            default => $builder,
        };
    }
}
