<?php

namespace App\Searches;

use App\Models\BankConnection;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Voucher;
use App\Models\VoucherTransactionBulk;
use App\Modules\DCP\Models\DCPOrder;
use App\Modules\DCP\Models\DCPOrderBulk;
use App\Scopes\Builders\OrganizationQuery;
use App\Services\BIConnectionService\Models\BIConnection;
use App\Services\EventLogService\Models\EventLog;
use App\Services\IdentityProviderService\Models\IdentityProviderConnection;
use App\Services\MollieService\Models\MollieConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;

class EmployeeEventLogSearch extends BaseSearch
{
    protected Employee $employee;
    protected array $permissions;

    /**
     * @var array|string[]
     */
    protected array $organizationRelationMap = [
        'fund' => 'organization',
        'voucher' => 'fund.organization',
        'employees' => 'organization',
        'bank_connection' => 'organization',
        'bi_connection' => 'organization',
        'voucher_transaction_bulk' => 'bank_connection.organization',
        'implementation' => 'organization',
        'mollie_connection' => 'organization',
        'identity_provider_connection' => 'organization',
        'dcp_order' => 'organization',
        'dcp_order_bulk' => 'organization',
    ];

    /**
     * @param Employee $employee
     * @param array $filters
     * @param Builder|Relation|EventLog $builder
     */
    public function __construct(Employee $employee, array $filters, Builder|Relation|EventLog $builder)
    {
        parent::__construct($filters, $builder);

        $this->employee = $employee;
        $this->permissions = Config::get('forus.event_permissions', []);
    }

    /**
     * @return Builder|Relation|EventLog
     */
    public function query(): Builder|Relation|EventLog
    {
        $builder = parent::query();

        if ($this->hasFilter('q') && $q = $this->getFilter('q')) {
            $builder->whereRelation('identity.primary_email', 'email', 'LIKE', "%$q%");
        }

        $builder->where(function (Builder $builder) {
            $builder->whereRaw('FALSE');
            $builder->orWhere(fn (Builder $q) => $this->whereVoucherExported($q));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, Voucher::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, BankConnection::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, Employee::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, Fund::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, Organization::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, BIConnection::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, VoucherTransactionBulk::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, Implementation::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, MollieConnection::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, IdentityProviderConnection::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, DCPOrder::class));
            $builder->orWhere(fn (Builder $q) => $this->whereEvents($q, DCPOrderBulk::class));
        });

        return $builder->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @param Builder|Relation|EventLog $builder
     * @return void
     */
    public function whereVoucherExported(Builder|Relation|EventLog $builder): void
    {
        if (!$this->hasFilter('loggable_id') || !in_array('voucher', $this->getFilter('loggable', []), true)) {
            return;
        }

        $builder->where(function (Builder $builder) {
            $builder->where('event', Fund::EVENT_VOUCHERS_EXPORTED);

            $builder->whereHasMorph('loggable', Fund::class, function (Builder $builder) {
                $builder->whereHas('organization', function (Builder $builder) {
                    OrganizationQuery::whereHasPermissions($builder, $this->employee->identity_address, [
                        Permission::MANAGE_VOUCHERS,
                    ]);
                });
            });

            $builder->whereJsonContains(
                'data->fund_export_voucher_ids',
                (int) $this->getFilter('loggable_id')
            );
        });
    }

    /**
     * @param Builder|Relation|EventLog $builder
     * @param string $morphClass
     * @return void
     */
    protected function whereEvents(Builder|Relation|EventLog $builder, string $morphClass): void
    {
        /** @var Model $morphModel */
        $morphModel = new $morphClass();

        if (!in_array($morphModel->getMorphClass(), $this->getFilter('loggable', []))) {
            return;
        }

        $this->whereLoggableId($builder, $this->getFilter('loggable_id'));
        $this->whereLoggable($builder, $morphModel);
    }

    /**
     * @param Builder|Relation|EventLog $builder
     * @param Model $morphModel
     * @return void
     */
    protected function whereLoggable(Builder|Relation|EventLog $builder, Model $morphModel): void
    {
        $morphKey = $morphModel->getMorphClass();
        $builder->whereIn('event', Arr::get($this->permissions, "$morphKey.events", []));
        $builder->whereHasMorph('loggable', $morphModel::class, fn (Builder $q) => $this->withTrashedLoggables($q));

        $builder->whereIn('loggable_id', fn (QBuilder $q) => $q->fromSub(
            $this->makeMorphQuery($morphModel),
            $morphModel->getTable()
        ));
    }

    /**
     * @param Builder|Relation|EventLog|QBuilder $builder
     * @param int|null $loggable_id
     * @return void
     */
    protected function whereLoggableId(Builder|Relation|EventLog|QBuilder $builder, ?int $loggable_id = null): void
    {
        if ($loggable_id) {
            $builder->whereIn('loggable_id', (array) $loggable_id);
        }
    }

    /**
     * @param Model $model
     * @return Builder|Relation|QBuilder
     */
    protected function makeMorphQuery(Model $model): Builder|Relation|QBuilder
    {
        $morphKey = $model->getMorphClass();
        $relation = Arr::get($this->organizationRelationMap, $morphKey, '');

        $whereOrganization = function (Builder $builder) use ($morphKey) {
            OrganizationQuery::whereHasPermissions(
                $builder->where('id', $this->employee->organization_id),
                $this->employee->identity,
                Arr::get($this->permissions, "$morphKey.permissions", [])
            );
        };

        if ($model instanceof Organization) {
            return $model->newQuery()->where($whereOrganization)->select('id');
        }

        return $this->withTrashedLoggables($model->newQuery())->whereHas($relation, $whereOrganization)->select('id');
    }

    /**
     * @param Builder $builder
     * @return Builder
     */
    protected function withTrashedLoggables(Builder $builder): Builder
    {
        return $builder->getModel() instanceof Employee || $builder->getModel() instanceof MollieConnection
            ? $builder->withoutGlobalScope(SoftDeletingScope::class)
            : $builder;
    }
}
