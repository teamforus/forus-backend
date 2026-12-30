<?php

namespace App\Services\EventLogService\Models;

use App\Models\BankConnection;
use App\Models\Employee;
use App\Models\EventLogRelation;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Models\VoucherTransactionBulk;
use App\Services\BIConnectionService\Models\BIConnection;
use App\Services\IdentityProviderService\Models\IdentityProviderConnection;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QBuilder;
use Illuminate\Support\Arr;

/**
 * App\Services\EventLogService\Models\EventLog.
 *
 * @property int $id
 * @property string $loggable_type
 * @property int $loggable_id
 * @property string $event
 * @property string|null $identity_address
 * @property int $original
 * @property array $data
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read EventLogRelation|null $event_log_relation
 * @property-read string|null $loggable_locale_dashboard
 * @property-read Identity|null $identity
 * @property-read Model|Eloquent $loggable
 * @method static Builder<static>|EventLog newModelQuery()
 * @method static Builder<static>|EventLog newQuery()
 * @method static Builder<static>|EventLog query()
 * @method static Builder<static>|EventLog whereCreatedAt($value)
 * @method static Builder<static>|EventLog whereData($value)
 * @method static Builder<static>|EventLog whereEvent($value)
 * @method static Builder<static>|EventLog whereId($value)
 * @method static Builder<static>|EventLog whereIdentityAddress($value)
 * @method static Builder<static>|EventLog whereLoggableId($value)
 * @method static Builder<static>|EventLog whereLoggableType($value)
 * @method static Builder<static>|EventLog whereOriginal($value)
 * @method static Builder<static>|EventLog whereUpdatedAt($value)
 * @mixin Eloquent
 */
class EventLog extends Model
{
    public const string TRANSLATION_DASHBOARD = 'dashboard';
    public const string TRANSLATION_WEBSHOP = 'webshop';

    protected $fillable = [
        'event', 'data', 'identity_address', 'original',
    ];

    protected $casts = [
        'data' => 'array',
    ];

    protected $hidden = [
        'data', 'identity_address',
    ];

    /**
     * @return MorphTo
     */
    public function loggable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class, 'identity_address', 'address');
    }

    /**
     * @return HasOne
     */
    public function event_log_relation(): HasOne
    {
        return $this->hasOne(EventLogRelation::class, 'event_log_id');
    }

    /**
     * @param string $loggableType
     * @param Builder|Relation|int|array $loggable
     * @param Builder|Relation|null $query
     * @return Builder|EventLog
     */
    public static function eventsOfTypeQuery(
        string $loggableType,
        mixed $loggable,
        Builder|Relation|null $query = null,
    ): Builder|EventLog {
        $query = $query ?: self::query();

        $query->where('loggable_type', (new $loggableType())->getMorphClass());

        if ($loggable instanceof Builder ||
            $loggable instanceof QBuilder ||
            $loggable instanceof Relation) {
            $query->whereIn('loggable_id', (clone $loggable)->select('id'));
        } else {
            $query->whereIn('loggable_id', (array) $loggable);
        }

        return $query;
    }

    /**
     * @return string|null
     * @noinspection PhpUnused
     */
    public function getLoggableLocaleDashboardAttribute(): ?string
    {
        $attributes = array_filter(Arr::dot($this->data), function ($value) {
            return is_string($value) || is_numeric($value);
        });

        foreach ($attributes as $key => $attribute) {
            $attributes[$key] = e($attribute);
        }

        $customAttributes = match (true) {
            $this->loggable instanceof Voucher => [
                'sponsor_id' => $attributes['sponsor_id'] ?? $this->loggable->fund?->organization_id,
            ],
            $this->loggable instanceof BIConnection,
            $this->loggable instanceof IdentityProviderConnection => [
                'organization_id' => $attributes['organization_id'] ?? $this->loggable->organization_id,
            ],
            default => [],
        };

        return trans("events.loggable.$this->loggable_type", [
            ...$attributes,
            ...$customAttributes,
            'dashboard_url' => $this->getDashboardUrl(),
        ]);
    }

    /**
     * @param Employee $consumer
     * @return string|null
     * @noinspection PhpUnused
     */
    public function eventDescriptionLocaleDashboard(Employee $consumer): ?string
    {
        return $this->getEventLocale(self::TRANSLATION_DASHBOARD, $consumer);
    }

    /**
     * @return string|null
     * @noinspection PhpUnused
     */
    public function eventDescriptionLocaleWebshop(): ?string
    {
        return $this->getEventLocale(self::TRANSLATION_WEBSHOP);
    }

    /**
     * @param string $type
     * @param Employee|null $consumer
     * @return string|null
     */
    public function getEventLocale(string $type, ?Employee $consumer = null): ?string
    {
        $attributes = [];
        $eventKey = $this->event;
        $forWebshop = $type == self::TRANSLATION_WEBSHOP;

        if ($this->loggable_type === (new Voucher())->getMorphClass()) {
            $transactionType = Arr::get($this->data, 'voucher_transaction_target') === VoucherTransaction::TARGET_TOP_UP
                ? trans('transaction.type.incoming')
                : trans('transaction.type.outgoing');

            $canSeeAmount = $forWebshop || ($consumer && $this->isSameOrganization($consumer));
            $eventKey .= $eventKey == 'transaction' ? ($canSeeAmount ? '.complete' : '.basic') : '';

            $attributes = array_merge([
                'id' => Arr::get($this->data, 'voucher_id'),
                'number' => Arr::get($this->data, 'voucher_number'),
                'amount_locale' => Arr::get($this->data, 'voucher_transaction_amount_locale'),
                'transaction_type' => $transactionType,
            ]);
        }

        if ($this->loggable_type === (new Employee())->getMorphClass()) {
            $eventKey .= '.' . $this->getEmployeeEventVariant();

            $attributes = [
                'email' => Arr::get($this->data, 'employee_email'),
                'roles' => Arr::get($this->data, 'employee_roles'),
                'roles_added' => Arr::get($this->data, 'employee_roles_assigned'),
                'roles_removed' => Arr::get($this->data, 'employee_roles_removed'),
                'organization_name' => Arr::get($this->data, 'organization_name'),
            ];
        }

        if ($this->loggable_type === (new Fund())->getMorphClass()) {
            if (in_array($this->event, Fund::EVENTS_BACKOFFICE_API_ADDRESS, true)) {
                $eventKey .= $this->canManageFunds($consumer) ? '.complete' : '.basic';
            }

            $attributes = array_merge(Arr::only($this->data, [
                'fund_name', 'provider_name', 'product_name', 'sponsor_id', 'fund_id', 'old_value', 'value',
            ]), [
                'count' => Arr::get($this->data, 'export_count'),
                'vouchers_count' => count(Arr::get($this->data, 'fund_export_voucher_ids', [])),
            ]);
        }

        if ($this->loggable_type === (new BankConnection())->getMorphClass()) {
            if (
                $eventKey === BankConnection::EVENT_REPLACED &&
                Arr::get($this->data, 'bank_connection_state') === BankConnection::STATE_REJECTED
            ) {
                $eventKey = BankConnection::EVENT_REJECTED;
            }

            $attributes = [
                'bank' => Arr::get($this->data, 'bank_connection_account_monetary_account_name') ?:
                    Arr::get($this->data, 'bank_name'),
                'iban' => Arr::get($this->data, 'bank_connection_account_monetary_account_iban'),
                'state' => Arr::get($this->data, 'bank_connection_state'),
            ];
        }

        if (
            $this->loggable_type === (new BIConnection())->getMorphClass() &&
            $this->event === BIConnection::EVENT_UPDATED
        ) {
            $eventKey .= Arr::get($this->data, 'access_token_previous') ? '.token' : '.settings';
        }

        if ($this->loggable_type === (new Organization())->getMorphClass()) {
            $attributes = [
                'count' => Arr::get($this->data, 'export_count'),
                'organization_name' => Arr::get($this->data, 'organization_name'),
                'old_value' => $this->getOrganizationValueLocale(Arr::get($this->data, 'old_value')),
                'value' => $this->getOrganizationValueLocale(Arr::get($this->data, 'value')),
            ];
        }

        if (
            $this->loggable_type === (new VoucherTransactionBulk())->getMorphClass() &&
            $this->event === VoucherTransactionBulk::EVENT_EXPORTED
        ) {
            $eventKey .= Arr::has($this->data, 'export_count') ? '.count' : '.basic';

            $attributes = [
                'count' => Arr::get($this->data, 'export_count'),
            ];
        }

        $attributes['dashboard_url'] = $this->getDashboardUrl();

        foreach ($attributes as $key => $attribute) {
            $attributes[$key] = e($attribute);
        }

        return trans("events.$this->loggable_type.$type.$eventKey", $attributes);
    }

    /**
     * @param Employee $consumer
     * @return bool
     */
    public function isSameOrganization(Employee $consumer): bool
    {
        return $consumer
            ->organization
            ->employees_with_trashed->where('identity_address', $this->identity_address)
            ->isNotEmpty();
    }

    /**
     * @return string|null
     */
    public function getNote(): ?string
    {
        if ($this->loggable_type === (new Voucher())->getMorphClass()) {
            $isTransaction = $this->event == 'transaction';
            $initiator = Arr::get($this->data, 'voucher_transaction_initiator', 'provider');
            $initiatorIsSponsor = $initiator == 'sponsor';

            $notePattern = $isTransaction && $initiatorIsSponsor ? 'voucher_transaction_%s' : '%s';

            return Arr::get($this->data, sprintf($notePattern, 'note'));
        }

        return null;
    }

    /**
     * @param Employee $employee
     * @return string|null
     */
    public function getIdentityEmail(Employee $employee): ?string
    {
        return $this->isSameOrganization($employee) ? $this->identity?->email : null;
    }

    /**
     * @param Employee|null $consumer
     * @return bool
     */
    protected function canManageFunds(?Employee $consumer): bool
    {
        if (!$consumer) {
            return false;
        }

        if ($consumer->identity_address === $consumer->organization->identity_address) {
            return true;
        }

        return $consumer
            ->loadMissing('roles.permissions')
            ->roles
            ->contains(fn (Role $role) => $role->permissions->contains('key', Permission::MANAGE_FUNDS));
    }

    /**
     * @param string|int|bool|null $value
     * @return string
     */
    protected function getOrganizationValueLocale(string|int|bool|null $value): string
    {
        if ($value === null || $value === '') {
            return trans('events.organization.values.empty');
        }

        return match ($this->event) {
            'auth_2fa_policy_changed' => trans("events.organization.values.auth_2fa_policy.$value"),
            'auth_2fa_funds_policy_changed' => trans("events.organization.values.auth_2fa_funds_policy.$value"),
            'auth_2fa_remember_ip_changed',
            'auth_2fa_funds_remember_ip_changed' => trans(
                'events.organization.values.auth_2fa_remember_ip.' . ($value ? 'enabled' : 'disabled'),
            ),
            default => is_bool($value)
                ? trans('events.organization.values.' . ($value ? 'yes' : 'no'))
                : (string) $value,
        };
    }

    /**
     * @return string
     */
    protected function getDashboardUrl(): string
    {
        $implementation = Implementation::active();
        $isProvider = request()->header('Client-Type') === Implementation::FRONTEND_PROVIDER_DASHBOARD;

        return rtrim($isProvider ? $implementation->urlProviderDashboard() : $implementation->urlSponsorDashboard(), '/');
    }

    /**
     * @return string
     */
    protected function getEmployeeEventVariant(): string
    {
        if ($this->event !== Employee::EVENT_UPDATED) {
            return Arr::get($this->data, 'employee_roles') ? 'roles' : 'basic';
        }

        $added = Arr::get($this->data, 'employee_roles_assigned');
        $removed = Arr::get($this->data, 'employee_roles_removed');

        if ($added === $removed) {
            return 'basic';
        }

        return match (true) {
            $added && $removed => 'roles_added_and_removed',
            (bool) $added => 'roles_added',
            (bool) $removed => 'roles_removed',
            default => 'basic',
        };
    }
}
