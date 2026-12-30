<?php

namespace App\Models;

use App\Events\ProductReservations\ProductReservationCreated;
use App\Events\Reimbursements\ReimbursementCreated;
use App\Events\Reimbursements\ReimbursementSubmitted;
use App\Events\VoucherRecords\VoucherRecordCreated;
use App\Events\Vouchers\ProductVoucherShared;
use App\Events\Vouchers\VoucherAssigned;
use App\Events\Vouchers\VoucherCreated;
use App\Events\Vouchers\VoucherDeactivated;
use App\Events\Vouchers\VoucherPhysicalCardRequestedEvent;
use App\Events\Vouchers\VoucherSendToEmailEvent;
use App\Events\VoucherTransactions\VoucherTransactionCreated;
use App\Exports\VoucherExport;
use App\Helpers\Number;
use App\Models\Data\VoucherExportData;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Models\Traits\HasDbTokens;
use App\Models\Traits\HasFormattedTimestamps;
use App\Models\Traits\HasUniqueNumber;
use App\Modules\ProductReservation\Data\ProductReservationQuote;
use App\Modules\ProductReservation\Data\ProductReservationSelection;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\VoucherQuery;
use App\Scopes\Builders\VoucherSubQuery;
use App\Scopes\Builders\VoucherTransactionQuery;
use App\Services\BackofficeApiService\BackofficeApi;
use App\Services\EventLogService\Models\EventLog;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\IdentityBsnService\IdentityBsnService;
use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use LogicException;
use Maatwebsite\Excel\Excel as ExcelModel;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;
use ZipArchive;

/**
 * App\Models\Voucher.
 *
 * @property int $id
 * @property int|null $identity_id
 * @property string $number
 * @property int $fund_id
 * @property int|null $fund_request_id
 * @property int|null $fund_request_member_id
 * @property string $voucher_type
 * @property string $address
 * @property string $address_with_confirmation
 * @property string|null $identity_address
 * @property string $state
 * @property string $amount
 * @property int|null $fund_amount_preset_id
 * @property int $limit_multiplier
 * @property bool $returnable
 * @property int|null $product_reservation_id
 * @property string|null $note
 * @property int|null $employee_id
 * @property string|null $activation_code
 * @property string|null $client_uid
 * @property int|null $fund_backoffice_log_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $product_id
 * @property int|null $parent_id
 * @property Carbon $expire_at
 * @property-read Collection|\App\Models\VoucherTransaction[] $all_transactions
 * @property-read int|null $all_transactions_count
 * @property-read \App\Models\FundBackofficeLog|null $backoffice_log_eligible
 * @property-read \App\Models\FundBackofficeLog|null $backoffice_log_first_use
 * @property-read \App\Models\FundBackofficeLog|null $backoffice_log_received
 * @property-read Collection|\App\Models\FundBackofficeLog[] $backoffice_logs
 * @property-read int|null $backoffice_logs_count
 * @property-read \App\Models\Employee|null $employee
 * @property-read \App\Models\Fund $fund
 * @property-read \App\Models\FundRequest|null $fund_request
 * @property-read FundRequestMember|null $fund_request_member
 * @property-read bool $activated
 * @property-read string $amount_available
 * @property-read string $amount_available_cached
 * @property-read string $amount_spent
 * @property-read string $amount_spent_cached
 * @property-read string $amount_top_up
 * @property-read string $amount_top_up_cached
 * @property-read string $amount_total
 * @property-read string $amount_total_cached
 * @property-read string|null $created_at_string
 * @property-read string|null $created_at_string_locale
 * @property-read bool $deactivated
 * @property-read bool $expired
 * @property-read bool $external
 * @property-read \Illuminate\Support\Carbon|null $first_use_date
 * @property-read bool $granted
 * @property-read bool $has_payouts
 * @property-read bool $has_reservations
 * @property-read bool $has_transactions
 * @property-read bool $in_use
 * @property-read \Illuminate\Support\Carbon $last_active_day
 * @property-read bool $reimbursement_approval_time_expired
 * @property-read bool $reservation_approval_time_expired
 * @property-read string $source_locale
 * @property-read string $state_locale
 * @property-read string $type
 * @property-read string|null $updated_at_string
 * @property-read string|null $updated_at_string_locale
 * @property-read bool $used
 * @property-read \App\Models\Identity|null $identity
 * @property-read EventLog|null $last_deactivation_log
 * @property-read \App\Models\VoucherTransaction|null $last_transaction
 * @property-read Collection|EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read Collection|\App\Models\VoucherTransaction[] $paid_out_transactions
 * @property-read int|null $paid_out_transactions_count
 * @property-read Voucher|null $parent
 * @property-read Collection|\App\Models\PhysicalCardRequest[] $physical_card_requests
 * @property-read int|null $physical_card_requests_count
 * @property-read Collection|\App\Models\PhysicalCard[] $physical_cards
 * @property-read int|null $physical_cards_count
 * @property-read \App\Models\Product|null $product
 * @property-read \App\Models\ProductCategory|null $product_category
 * @property-read \App\Models\ProductReservation|null $product_reservation
 * @property-read Collection|\App\Models\ProductReservation[] $product_reservations
 * @property-read int|null $product_reservations_count
 * @property-read Collection|Voucher[] $product_vouchers
 * @property-read int|null $product_vouchers_count
 * @property-read Collection|\App\Models\Reimbursement[] $reimbursements
 * @property-read int|null $reimbursements_count
 * @property-read Collection|\App\Models\Reimbursement[] $reimbursements_pending
 * @property-read int|null $reimbursements_pending_count
 * @property-read \App\Models\VoucherToken|null $token_without_confirmation
 * @property-read Collection|\App\Models\VoucherToken[] $tokens
 * @property-read int|null $tokens_count
 * @property-read Collection|\App\Models\VoucherTransaction[] $top_up_transactions
 * @property-read int|null $top_up_transactions_count
 * @property-read Collection|\App\Models\VoucherTransaction[] $transactions
 * @property-read int|null $transactions_count
 * @property-read Collection|\App\Models\VoucherTransaction[] $requester_payouts
 * @property-read int|null $requester_payouts_count
 * @property-read Collection|\App\Models\VoucherRecord[] $voucher_records
 * @property-read int|null $voucher_records_count
 * @property-read \App\Models\VoucherRelation|null $voucher_relation
 * @method static Builder<static>|Voucher newModelQuery()
 * @method static Builder<static>|Voucher newQuery()
 * @method static Builder<static>|Voucher query()
 * @method static Builder<static>|Voucher whereActivationCode($value)
 * @method static Builder<static>|Voucher whereAmount($value)
 * @method static Builder<static>|Voucher whereClientUid($value)
 * @method static Builder<static>|Voucher whereCreatedAt($value)
 * @method static Builder<static>|Voucher whereEmployeeId($value)
 * @method static Builder<static>|Voucher whereExpireAt($value)
 * @method static Builder<static>|Voucher whereFundAmountPresetId($value)
 * @method static Builder<static>|Voucher whereFundBackofficeLogId($value)
 * @method static Builder<static>|Voucher whereFundId($value)
 * @method static Builder<static>|Voucher whereFundRequestId($value)
 * @method static Builder<static>|Voucher whereId($value)
 * @method static Builder<static>|Voucher whereIdentityAddress($value)
 * @method static Builder<static>|Voucher whereIdentityId($value)
 * @method static Builder<static>|Voucher whereLimitMultiplier($value)
 * @method static Builder<static>|Voucher whereNote($value)
 * @method static Builder<static>|Voucher whereNumber($value)
 * @method static Builder<static>|Voucher whereParentId($value)
 * @method static Builder<static>|Voucher whereProductId($value)
 * @method static Builder<static>|Voucher whereProductReservationId($value)
 * @method static Builder<static>|Voucher whereReturnable($value)
 * @method static Builder<static>|Voucher whereState($value)
 * @method static Builder<static>|Voucher whereUpdatedAt($value)
 * @method static Builder<static>|Voucher whereVoucherType($value)
 * @mixin \Eloquent
 */
class Voucher extends Model
{
    use HasLogs;
    use HasDbTokens;
    use HasUniqueNumber;
    use HasFormattedTimestamps;

    public const string EVENT_CREATED_BUDGET = 'created_budget';
    public const string EVENT_CREATED_PRODUCT = 'created_product';
    public const string EVENT_SHARED = 'shared';
    public const string EVENT_EXPIRED_BUDGET = 'expired';
    public const string EVENT_EXPIRED_PRODUCT = 'expired';
    public const string EVENT_EXPIRING_SOON_BUDGET = 'expiring_soon_budget';
    public const string EVENT_EXPIRING_SOON_PRODUCT = 'expiring_soon_product';
    public const string EVENT_ASSIGNED = 'assigned';
    public const string EVENT_ACTIVATED = 'activated';
    public const string EVENT_DEACTIVATED = 'deactivated';

    public const string EVENT_TRANSACTION = 'transaction';
    public const string EVENT_TRANSACTION_PRODUCT = 'transaction_product';

    public const string EVENT_SHARED_BY_EMAIL = 'shared_by_email';
    public const string EVENT_PHYSICAL_CARD_REQUESTED = 'physical_card_requested';

    public const string EVENT_LIMIT_MULTIPLIER_CHANGED = 'limit_multiplier_changed';

    public const string TYPE_BUDGET = 'regular';
    public const string TYPE_PRODUCT = 'product';

    public const string VOUCHER_TYPE_PAYOUT = 'payout';
    public const string VOUCHER_TYPE_VOUCHER = 'voucher';

    public const string PAYOUT_PARTIAL_AMOUNTS_LABEL_TYPE_PERSONS = 'persons';

    public const string STATE_ACTIVE = 'active';
    public const string STATE_PENDING = 'pending';
    public const string STATE_DEACTIVATED = 'deactivated';

    public const array EVENTS_CREATED = [
        self::EVENT_CREATED_BUDGET,
        self::EVENT_CREATED_PRODUCT,
    ];

    public const array TYPES = [
        self::TYPE_BUDGET,
        self::TYPE_PRODUCT,
    ];

    public const array STATES = [
        self::STATE_ACTIVE,
        self::STATE_PENDING,
        self::STATE_DEACTIVATED,
    ];

    protected $hidden = [
        'address',
        'address_with_confirmation',
        'fund_request_member_id',
        'fund_request_member',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'fund_id', 'identity_id', 'limit_multiplier', 'amount', 'product_id', 'number',
        'parent_id', 'expire_at', 'note', 'employee_id', 'returnable', 'state',
        'activation_code', 'client_uid', 'fund_backoffice_log_id',
        'product_reservation_id', 'voucher_type', 'fund_request_id', 'fund_amount_preset_id',
    ];

    /**
     * The attributes that should be mutated to dates.
     *
     * @var array
     */
    protected $casts = [
        'number' => 'string',
        'expire_at' => 'datetime',
        'returnable' => 'boolean',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function fund_request(): BelongsTo
    {
        return $this->belongsTo(FundRequest::class);
    }

    /**
     * @return BelongsTo
     */
    public function fund_request_member(): BelongsTo
    {
        return $this->belongsTo(FundRequestMember::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function last_deactivation_log(): MorphOne
    {
        return $this->morphOne(EventLog::class, 'loggable')->where([
            'event' => self::EVENT_DEACTIVATED,
        ]);
    }

    /**
     * @return BelongsTo
     */
    public function product_reservation(): BelongsTo
    {
        return $this->belongsTo(ProductReservation::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function backoffice_log_eligible(): BelongsTo
    {
        return $this->belongsTo(FundBackofficeLog::class, 'fund_backoffice_log_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    /**
     * @return HasOneThrough
     */
    public function product_category(): HasOneThrough
    {
        return $this->hasOneThrough(
            ProductCategory::class,
            Product::class,
            'id',
            'id',
            'product_id',
            'product_category_id'
        );
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function reimbursements_pending(): HasMany
    {
        return $this->hasMany(Reimbursement::class)->where([
            'state' => Reimbursement::STATE_PENDING,
        ]);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function backoffice_logs(): HasMany
    {
        return $this->hasMany(FundBackofficeLog::class);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function backoffice_log_received(): HasOne
    {
        return $this->hasOne(FundBackofficeLog::class)->where([
            'action' => BackofficeApi::ACTION_REPORT_RECEIVED,
        ]);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function backoffice_log_first_use(): HasOne
    {
        return $this->hasOne(FundBackofficeLog::class)->where([
            'action' => BackofficeApi::ACTION_REPORT_FIRST_USE,
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function physical_cards(): HasMany
    {
        return $this->hasMany(PhysicalCard::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function product_reservations(): HasMany
    {
        return $this->hasMany(ProductReservation::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     * @noinspection PhpUnused
     */
    public function voucher_relation(): HasOne
    {
        return $this->hasOne(VoucherRelation::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function physical_card_requests(): HasMany
    {
        return $this->hasMany(PhysicalCardRequest::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function product(): BelongsTo
    {
        /** @var Builder|SoftDeletes|BelongsTo $relationQuery */
        $relationQuery = $this->belongsTo(Product::class, 'product_id', 'id');

        return $relationQuery->withTrashed();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function transactions(): HasMany
    {
        return $this
            ->hasMany(VoucherTransaction::class)
            ->whereIn('target', VoucherTransaction::TARGETS_OUTGOING);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function requester_payouts(): HasMany
    {
        return $this
            ->hasMany(VoucherTransaction::class)
            ->where('target', VoucherTransaction::TARGET_PAYOUT)
            ->where('initiator', VoucherTransaction::INITIATOR_REQUESTER);
    }

    /**
     * @return array|null
     */
    public function getPayoutPartialAmounts(): ?array
    {
        $formula = $this->getPayoutPartialFormula();

        if (!$formula) {
            return null;
        }

        $unitCents = Number::toCents((float) $formula->amount);

        if ($unitCents <= 0) {
            return [];
        }

        $recordValue = 0;

        if ($formula->record_type_key) {
            $value = $this->fund->getRecordValueForPayout($this->identity, $this, $formula->record_type_key);
            $recordValue = is_numeric($value) ? (int) $value : 0;
        }

        $amountCents = Number::toCents(((float) $formula->amount) * $recordValue);
        $maxCents = Number::toCents($formula->getMaxAmount());
        $totalCents = $maxCents <= 0 ? 0 : min($amountCents, $maxCents);

        $requesterPayoutsAmount = (float) $this->requester_payouts()
            ->selectRaw('IFNULL(SUM(IFNULL(amount_voucher, amount)), 0) as total')
            ->value('total');

        $totalCents = max(0, $totalCents);
        $remainingCents = max(0, $totalCents - Number::toCents($requesterPayoutsAmount));

        $balanceCents = Number::toCents((float) $this->amount_available);
        $remainingCents = min($remainingCents, $balanceCents);

        if ($remainingCents < $unitCents) {
            return [];
        }

        return array_map(
            fn (int $count) => currency_format(($unitCents * $count) / 100),
            range(1, intdiv($remainingCents, $unitCents)),
        );
    }

    /**
     * @return bool
     */
    public function identityHasValidRecordsForPayout(): bool
    {
        return $this
            ->fund
            ->fund_payout_formulas
            ->filter(fn (FundPayoutFormula $formula) => $formula->type === $formula::TYPE_MULTIPLY)
            ->filter(fn (FundPayoutFormula $formula) => !$formula->record_type_key || !is_numeric(
                $this->fund->getRecordValueForPayout($this->identity, $this, $formula->record_type_key)
            ))
            ->isEmpty();
    }

    /**
     * @return string|null
     */
    public function getPayoutPartialAmountsLabelType(): ?string
    {
        $formula = $this->getPayoutPartialFormula();

        return $formula && $formula->record_type_key === Fund::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS
            ? self::PAYOUT_PARTIAL_AMOUNTS_LABEL_TYPE_PERSONS
            : null;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function all_transactions(): HasMany
    {
        return $this
            ->hasMany(VoucherTransaction::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function top_up_transactions(): HasMany
    {
        return $this
            ->hasMany(VoucherTransaction::class)
            ->where('target', VoucherTransaction::TARGET_TOP_UP);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function paid_out_transactions(): HasMany
    {
        return $this
            ->hasMany(VoucherTransaction::class)
            ->where(fn (Builder $builder) => VoucherTransactionQuery::whereIsPaidOutQuery($builder));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     * @noinspection PhpUnused
     */
    public function last_transaction(): HasOne
    {
        return $this->hasOne(VoucherTransaction::class)
            ->whereIn('target', VoucherTransaction::TARGETS_OUTGOING)
            ->orderByDesc('created_at');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function product_vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'parent_id')->where(function (Builder $builder) {
            VoucherQuery::whereIsProductVoucher($builder);
        });
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function voucher_records(): HasMany
    {
        return $this->hasMany(VoucherRecord::class);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getTypeAttribute(): string
    {
        return $this->product_id ? 'product' : 'regular';
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getExternalAttribute(): bool
    {
        return $this->fund->fund_config->usesExternalVouchers();
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getHasPayoutsAttribute(): bool
    {
        return
            $this->paid_out_transactions->count() > 0 ||
            $this->product_vouchers->reduce(function (int $total, Voucher $voucher) {
                return $total + $voucher->paid_out_transactions->count();
            }, 0) > 0;
    }

    /**
     * @return bool
     */
    public function isInternal(): bool
    {
        return !$this->fund->fund_config->usesExternalVouchers();
    }

    /**
     * @return bool
     */
    public function isTypePayout(): bool
    {
        return $this->voucher_type === self::VOUCHER_TYPE_PAYOUT;
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountTopUpAttribute(): string
    {
        return currency_format($this->top_up_transactions()->sum('amount'));
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountTopUpCachedAttribute(): string
    {
        return currency_format($this->top_up_transactions->sum('amount'));
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountTotalAttribute(): string
    {
        return currency_format((float) $this->amount + (float) $this->amount_top_up);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountTotalCachedAttribute(): string
    {
        return currency_format((float) $this->amount + (float) $this->amount_top_up_cached);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountSpentAttribute(): string
    {
        return currency_format(array_sum([
            $this->transactions()->selectRaw('IFNULL(SUM(IFNULL(amount_voucher, amount)), 0) as total')->value('total'),
            $this->product_vouchers()->sum('amount'),
            $this->reimbursements_pending()->sum('amount'),
        ]));
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountSpentCachedAttribute(): string
    {
        return currency_format(array_sum([
            $this->transactions->sum(fn (VoucherTransaction $item) => $item->amount_voucher ?? $item->amount),
            $this->product_vouchers->sum('amount'),
            $this->reimbursements_pending->sum('amount'),
        ]));
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountAvailableAttribute(): string
    {
        return currency_format($this->amount_total - $this->amount_spent);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getAmountAvailableCachedAttribute(): string
    {
        return currency_format($this->amount_total_cached - $this->amount_spent_cached);
    }

    /**
     * @deprecated Read address and address_with_confirmation directly. Retained for legacy token writes.
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(VoucherToken::class);
    }

    /**
     * @deprecated Read address directly. Retained for the 2018 voucher token migration rollback.
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     * @noinspection PhpUnused
     */
    public function token_without_confirmation(): HasOne
    {
        return $this->hasOne(VoucherToken::class)->where([
            'need_confirmation' => false,
        ]);
    }

    /**
     * The voucher is expired.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getExpiredAttribute(): bool
    {
        return $this->fund->end_date->endOfDay()->isPast() || $this->expire_at->endOfDay()->isPast();
    }

    /**
     * The voucher is expired.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReservationApprovalTimeExpiredAttribute(): bool
    {
        $reservationDaysOffset = $this->fund->fund_config->reservation_approve_offset;

        return
            $this->fund->end_date->clone()->addDays($reservationDaysOffset)->endOfDay()->isPast() ||
            $this->expire_at->clone()->addDays($reservationDaysOffset)->endOfDay()->isPast();
    }

    /**
     * The voucher is expired.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReimbursementApprovalTimeExpiredAttribute(): bool
    {
        $reservationDaysOffset = $this->fund->fund_config->reimbursement_approve_offset;

        return
            $this->fund->end_date->clone()->addDays($reservationDaysOffset)->endOfDay()->isPast() ||
            $this->expire_at->clone()->addDays($reservationDaysOffset)->endOfDay()->isPast();
    }

    /**
     * The voucher is deactivated.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getDeactivatedAttribute(): bool
    {
        return $this->isDeactivated();
    }

    /**
     * The voucher is activated.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getActivatedAttribute(): bool
    {
        return $this->isActivated();
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getStateLocaleAttribute(): string
    {
        return trans('states.vouchers.' . $this->state);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getSourceLocaleAttribute(): string
    {
        if ($this->employee_id) {
            return trans('vouchers.source.employee');
        }

        return trans('vouchers.source.user');
    }

    /**
     * The voucher is expired.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getUsedAttribute(): bool
    {
        return $this->type === 'product' ?
            $this->transactions->count() > 0 :
            (float) $this->amount_available_cached === 0.0;
    }

    /**
     * @return Carbon
     * @noinspection PhpUnused
     */
    public function getLastActiveDayAttribute(): Carbon
    {
        return $this->expire_at;
    }

    /**
     * @return void
     */
    public function sendToEmail(): void
    {
        Event::dispatch(new VoucherSendToEmailEvent($this));
    }

    /**
     * @param string $message
     * @param bool $sendCopyToUser
     */
    public function shareVoucherEmail(string $message, bool $sendCopyToUser = false): void
    {
        if ($this->type === 'product') {
            ProductVoucherShared::dispatch($this, $message, $sendCopyToUser);
        }
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getGrantedAttribute(): bool
    {
        return !empty($this->identity_id);
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getHasTransactionsAttribute(): bool
    {
        return $this->usedCount('transactions', false);
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getHasReservationsAttribute(): bool
    {
        return $this->usedCount('reservations', false);
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getInUseAttribute(): bool
    {
        return $this->first_use_date !== null;
    }

    /**
     * @return \Illuminate\Support\Carbon|null
     * @noinspection PhpUnused
     */
    public function getFirstUseDateAttribute(): ?Carbon
    {
        if (array_key_exists('first_use_date', $this->attributes)) {
            return $this->attributes['first_use_date'] ? Carbon::parse(
                $this->attributes['first_use_date']
            ) : null;
        }

        $model = VoucherSubQuery::appendFirstUseFields(static::query())->find($this->id);
        $this->setAttribute('first_use_date', $model?->getAttribute('first_use_date'));

        return $this->getAttribute('first_use_date');
    }

    /**
     * Assign voucher to identity.
     *
     * @param Identity $identity
     * @return $this
     */
    public function assignToIdentity(Identity $identity): self
    {
        $this->update([
            'identity_id' => $identity->id,
            'state' => self::STATE_ACTIVE,
        ]);

        VoucherAssigned::dispatch($this);

        return $this;
    }

    /**
     * @param Product $product
     * @param ProductReservation|null $productReservation
     * @throws Throwable
     * @return Voucher
     */
    public function buyProductVoucher(
        Product $product,
        ProductReservation $productReservation = null
    ): Voucher {
        $voucherExpireAt = Arr::first(Arr::sort(Arr::whereNotNull([
            $product->expire_at,
            $this->expire_at,
            $this->fund->end_date,
        ])));

        $voucher = self::createWithAddresses([
            'number' => self::makeUniqueNumber(),
            'amount' => is_null($productReservation?->amount_voucher)
                ? $productReservation->amount ?? $product->price
                : $productReservation->amount_voucher,
            'fund_id' => $this->fund_id,
            'expire_at' => $voucherExpireAt,
            'parent_id' => $this->id,
            'returnable' => false,
            'product_id' => $product->id,
            'identity_id' => $this->identity_id,
            'product_reservation_id' => $productReservation?->id,
        ]);

        return $voucher->dispatchCreated(
            notifyRequesterReserved: !$productReservation,
            notifyRequesterAdded: !$productReservation,
            notifyProviderReserved: !$productReservation?->requiresExtraPayment(),
        );
    }

    /**
     * @return bool
     */
    public function isActivated(): bool
    {
        return $this->state === self::STATE_ACTIVE;
    }

    /**
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->state === self::STATE_PENDING;
    }

    /**
     * @return void
     */
    public function setPending(): void
    {
        $this->update(([
            'state' => static::STATE_PENDING,
        ]));
    }

    /**
     * @return bool
     */
    public function isDeactivated(): bool
    {
        return $this->state === self::STATE_DEACTIVATED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isVoucherType(): bool
    {
        return $this->voucher_type === self::VOUCHER_TYPE_VOUCHER;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isPayoutType(): bool
    {
        return $this->voucher_type === self::VOUCHER_TYPE_PAYOUT;
    }

    /**
     * @param int $voucherId
     * @param int $productId
     * @param Closure(Voucher, Product): ProductReservation $createReservation
     * @param Identity|null $requester
     * @param int|null $passId
     * @throws Throwable
     * @return ProductReservation
     */
    public static function withReservationCreationLock(
        int $voucherId,
        int $productId,
        Closure $createReservation,
        ?Identity $requester = null,
        ?int $passId = null,
    ): ProductReservation {
        return DB::transaction(function () use ($voucherId, $productId, $createReservation, $requester, $passId) {
            [$voucher, $pass] = self::lockReservationVoucherAndPass($voucherId, $requester, $passId);

            $product = Product::query()->lockForUpdate()->find($productId);

            if (!$voucher || !$product) {
                throw ValidationException::withMessages([
                    'product_id' => __('validation.product_reservation.product_not_found'),
                ]);
            }

            if ($pass) {
                Profile::query()
                    ->where('identity_id', $pass->owner_identity_id)
                    ->where('organization_id', $pass->organization_id)
                    ->sharedLock()
                    ->first();
            }

            return $createReservation($voucher, $product);
        });
    }

    /**
     * @param Product $product
     * @param Employee|null $employee
     * @param array $extraData
     * @param bool $hasExtraPayment
     * @param bool $allowExternalPayment
     * @param bool $forImmediateAcceptance
     * @throws Throwable
     * @return ProductReservation
     */
    public function reserveProduct(
        Product $product,
        ?Employee $employee = null,
        array $extraData = [],
        bool $hasExtraPayment = false,
        bool $allowExternalPayment = false,
        bool $forImmediateAcceptance = false,
    ): ProductReservation {
        $approval = $product->getFundProviderProduct($this->fund);

        $error = $product->reservationPaymentError(
            $this->fund,
            $approval,
            $allowExternalPayment,
            $forImmediateAcceptance,
        );

        if ($error !== null) {
            throw ValidationException::withMessages(['product_id' => $error]);
        }

        $quote = ProductReservationQuote::forVoucher($this, $product, $approval, splitPayment: $hasExtraPayment);
        $external = $quote->paymentSource === ProductPaymentSource::External;

        if ($external && !$this->hasMinimumBalanceForExternalPayment()) {
            throw ValidationException::withMessages([
                'voucher_id' => trans('validation.product_reservation.external_payment_min_balance'),
            ]);
        }

        return self::createReservationFromSelection(
            new ProductReservationSelection($product, $this, null, $approval, $quote),
            $extraData,
            employee: $employee,
            waiting: $hasExtraPayment && !$quote->checkoutPriceRequired && !$external,
        );
    }

    /**
     * Persist a server-validated selection. Requester callers hold the booking locks.
     *
     * @param ProductReservationSelection $selection
     * @param array $extraData
     * @param Identity|null $creator
     * @param Employee|null $employee
     * @param bool|null $waiting
     * @throws Throwable
     * @return ProductReservation
     */
    public static function createReservationFromSelection(
        ProductReservationSelection $selection,
        array $extraData,
        ?Identity $creator = null,
        ?Employee $employee = null,
        ?bool $waiting = null,
    ): ProductReservation {
        $product = $selection->product;
        $approval = $selection->approval;
        $quote = $selection->quote;
        $waiting ??= $quote->requiresExtraPayment();

        // A null debit uses the full reservation amount for ordinary voucher payments.
        $voucherDebit = match (true) {
            $quote->checkoutPriceRequired, $quote->paymentSource === ProductPaymentSource::External => '0.00',
            $approval?->isPaymentTypeSubsidy() => $quote->amountVoucher,
            default => null,
        };

        /** @var ProductReservation $reservation */
        $reservation = $selection->voucher->product_reservations()->create([
            'code' => ProductReservation::makeCode(),
            'amount' => $quote->providerAmount,
            'amount_voucher' => $voucherDebit,
            'state' => $waiting ? ProductReservation::STATE_WAITING : ProductReservation::STATE_PENDING,
            'product_id' => $product->id,
            'employee_id' => $employee?->id,
            'created_by_identity_id' => $creator?->id,
            'voucher_pass_id' => $selection->pass?->id,
            'fund_provider_product_id' => $approval?->id,
            'amount_extra' => $quote->amountExtra ?? '0.00',
            'payment_source' => $quote->paymentSource,
            'amount_external' => $quote->amountExternal ?? '0.00',
            ...Arr::only($extraData, [
                'first_name', 'last_name', 'user_note', 'note', 'phone', 'birth_date',
                'street', 'city', 'postal_code',
            ]),
            'house_nr' => $extraData['house_number'] ?? null,
            'house_nr_addition' => $extraData['house_number_addition'] ?? null,
            ...$product->only([
                'price', 'price_type', 'price_discount',
            ]),
        ]);

        $fields = $product->getAvailableReservationFieldsForRequester();

        // store custom fields
        foreach ($fields as $field) {
            $value = Arr::get($extraData, "custom_fields.$field->id");

            $fieldValue = $reservation->custom_fields()->create([
                'reservation_field_id' => $field->id,
                'value' => $field->type === ReservationField::TYPE_FILE ? null : $value,
            ]);

            if ($field->type === ReservationField::TYPE_FILE) {
                $fieldValue->syncFieldFilesByUid(is_array($value) ? $value : []);
            }
        }

        $reservation->makeVoucher();

        if (!$reservation->requiresExtraPayment()) {
            ProductReservationCreated::dispatch($reservation);
        }

        return $reservation;
    }

    /**
     * @param Product|null $product
     * @return bool
     */
    public function supportsLegacyProductPayment(?Product $product = null): bool
    {
        $product ??= $this->product;

        if (!$product) {
            return $this->isBudgetType();
        }

        if ($product->isInformational()) {
            return false;
        }

        if ($this->product_reservation_id !== null) {
            $reservation = $this->product_reservation;

            if (!$reservation || $reservation->product_id !== $product->id ||
                $reservation->voucher_id !== $this->parent_id) {
                return false;
            }

            if ($reservation->hasVariablePrice()) {
                return $reservation->canAcceptUnpricedDiscount();
            }

            return !$reservation->usesExternalPayment();
        }

        $approval = $product->getFundProviderProduct($this->fund);
        $source = $product->paymentSourceFor($approval);

        if (!$product->hasDiscountPriceType()) {
            return $source === ProductPaymentSource::Voucher;
        }

        return ProductPriceType::forProduct($product)->allowsUnpricedDiscount($source, $approval) &&
            $this->hasMinimumBalanceForExternalPayment();
    }

    /**
     * @param string|null $balance
     * @return bool
     */
    public function hasMinimumBalanceForExternalPayment(?string $balance = null): bool
    {
        return bccomp(
            $balance ?? $this->amount_available,
            $this->fund->external_payment_min_voucher_balance,
            2,
        ) >= 0;
    }

    /**
     * @param array $data
     * @throws Throwable
     * @return Reimbursement
     */
    public function makeReimbursement(array $data = []): Reimbursement
    {
        $submitNow = Arr::get($data, 'state') === Reimbursement::STATE_PENDING;

        /** @var Reimbursement $reimbursement */
        $reimbursement = $this->reimbursements()->create(array_merge([
            'code' => Reimbursement::makeCode(),
            'state' => Reimbursement::STATE_DRAFT,
            'submitted_at' => $submitNow ? now() : null,
        ], Arr::only($data, [
            'title', 'description', 'amount', 'email', 'iban', 'iban_name', 'state',
        ])));

        ReimbursementCreated::dispatch($reimbursement);

        if ($submitNow && $reimbursement->isPending()) {
            ReimbursementSubmitted::dispatch($reimbursement);
        }

        return $reimbursement;
    }

    /**
     * Calculate expiration date for product when bought using this voucher.
     * @param Product|null $product
     * @return Carbon|null
     */
    public function calcExpireDateForProduct(Product $product = null): ?Carbon
    {
        return Arr::first(Arr::sort(Arr::whereNotNull([
            $product?->expire_at,
            $this->expire_at->clone()->addDays($this->fund->fund_config->reservation_approve_offset),
            $this->fund->end_date->clone()->addDays($this->fund->fund_config->reservation_approve_offset),
        ])));
    }

    /**
     * @param Collection|Voucher[] $vouchers
     * @param array $fields
     * @param string $dataFormat
     * @param string|null $qrFormat
     * @return array
     */
    public static function exportData(
        Collection|Arrayable $vouchers,
        array $fields,
        string $dataFormat,
        ?string $qrFormat = null
    ): array {
        $data = [];

        $date = now()->format('Y-m-d_H_i_s');
        $name = "Vouchers_export_$date";
        $imagesDirName = "{$name}_QR_codes_images";

        $domPdf = resolve('dompdf.wrapper');
        $zipFile = tmpfile();
        $zipFilePath = stream_get_meta_data($zipFile)['uri'];

        $zip = new ZipArchive();
        $zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($qrFormat === 'png') {
            $zip->addEmptyDir($imagesDirName);
        }

        foreach ($vouchers as $voucher) {
            do {
                $voucherData = new VoucherExportData($voucher, $fields);
            } while (in_array($voucherData->getName(), Arr::pluck($data, 'name'), true));

            $dataItem = $data[] = [
                'name' => $voucherData->getName(),
                'value' => $voucher->address,
                'values' => $voucherData->toArray(),
                'voucherData' => $voucherData,
            ];

            if (in_array($qrFormat, ['png', 'all'])) {
                $pngPath = sprintf("$imagesDirName/%s.png", $dataItem['name']);
                $pngData = make_qr_code('voucher', $dataItem['value']);

                $zip->addFromString($pngPath, $pngData);
            }
        }

        if (in_array($qrFormat, ['pdf', 'all'])) {
            $domPdfFile = $domPdf->loadView('pdf.vouchers_export', [
                'vouchersData' => Arr::pluck($data, 'voucherData'),
            ]);

            $zip->addFromString($name . '_QR_codes_PDF.pdf', $domPdfFile->output());
        }

        $export = new VoucherExport(Arr::pluck($data, 'values'), $fields);
        $files = [];

        if ($dataFormat === 'xls' || $dataFormat === 'all') {
            $files['xls'] = Excel::raw($export, ExcelModel::XLS);
            $zip->addFromString($name . '_Data.xls', $files['xls']);
        }

        if ($dataFormat === 'csv' || $dataFormat === 'all') {
            $files['csv'] = Excel::raw($export, ExcelModel::CSV);
            $zip->addFromString($name . '_Data.csv', $files['csv']);
        }

        $zip->close();

        $data = array_map(function ($item) use ($qrFormat) {
            return array_merge($item['values'], Arr::only($item, $qrFormat === 'data' ? [
                'name', 'value',
            ] : []));
        }, $data);

        $files['zip'] = file_get_contents($zipFilePath);

        return compact('files', 'data', 'date', 'name');
    }

    /**
     * @param Collection|Voucher[] $vouchers
     * @param array $fields
     * @return array
     */
    public static function exportOnlyDataArray(Collection|Arrayable $vouchers, array $fields): array
    {
        return $vouchers->map(function (Voucher $voucher) use ($fields) {
            return (new VoucherExportData($voucher, $fields))->toArray();
        })->all();
    }

    /**
     * @return bool
     */
    public function isBudgetType(): bool
    {
        return $this->type === self::TYPE_BUDGET;
    }

    /**
     * @return bool
     */
    public function isProductType(): bool
    {
        return $this->type === self::TYPE_PRODUCT;
    }

    /**
     * @param array $attributes
     * @throws Throwable
     * @return self
     */
    public static function createWithAddresses(array $attributes): self
    {
        return DB::transaction(static fn () => self::createWithAddressesInTransaction($attributes));
    }

    /**
     * @param array $attributes
     * @param FundRequestMember|null $member
     * @param Employee|null $employee
     * @throws LogicException
     * @return self
     */
    public static function createWithAddressesInTransaction(
        array $attributes,
        ?FundRequestMember $member = null,
        ?Employee $employee = null,
    ): self {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Creating a voucher and its tokens requires an active transaction.');
        }

        $voucher = new self($attributes);

        if ($member) {
            $voucher->fund_request_member()->associate($member);
        }

        if ($employee) {
            $voucher->employee()->associate($employee);
        }

        $voucher->address = self::generateScanAddress(false);
        $voucher->address_with_confirmation = self::generateScanAddress(true);

        if (!$voucher->save()) {
            throw new LogicException('Could not save the voucher.');
        }

        $tokens = $voucher->tokens()->createMany([
            ['address' => $voucher->address, 'need_confirmation' => false],
            ['address' => $voucher->address_with_confirmation, 'need_confirmation' => true],
        ]);

        if ($tokens->contains(static fn (VoucherToken $token) => !$token->exists)) {
            throw new LogicException('Could not save the voucher tokens.');
        }

        return $voucher;
    }

    /**
     * @param string $address
     * @param bool $includeNumber
     * @return Builder<Voucher>
     */
    public static function queryByAddress(string $address, bool $includeNumber = false): Builder
    {
        return self::query()->where(static function (Builder $query) use ($address, $includeNumber) {
            $query
                ->where('address', $address)
                ->orWhere('address_with_confirmation', $address);

            if ($includeNumber) {
                $query->orWhere('number', $address);
            }
        });
    }

    /**
     * @param string $address
     * @throws ModelNotFoundException
     * @return self
     */
    public static function findByAddress(string $address): self
    {
        return self::queryByAddress($address)->where('voucher_type', self::VOUCHER_TYPE_VOUCHER)->firstOrFail();
    }

    /**
     * @param string $number
     * @return Builder|Voucher
     */
    public static function findByPhysicalCardQuery(string $number): Builder|Voucher
    {
        return self::query()->where([
            'voucher_type' => Voucher::VOUCHER_TYPE_VOUCHER,
        ])->whereHas('fund.fund_config', static function (Builder $builder) {
            $builder->where('allow_physical_cards', '=', true);
        })->whereHas('physical_cards', static function (Builder $builder) use ($number) {
            $builder->where('code', '=', $number);
        });
    }

    /**
     * @param string $number
     * @return Voucher|null
     */
    public static function findByPhysicalCard(string $number): ?Voucher
    {
        return static::findByPhysicalCardQuery($number)->first();
    }

    /**
     * @param $value
     * @return Voucher|null
     */
    public static function findByAddressOrPhysicalCard($value): ?Voucher
    {
        return self::findByPhysicalCard($value) ?: self::findByAddress($value);
    }

    /**
     * Set voucher relation to bsn number.
     *
     * @param string $bsn
     * @param string $reportType
     * @return VoucherRelation|Model
     */
    public function setBsnRelation(string $bsn, string $reportType): VoucherRelation|Model
    {
        $this->voucher_relation()->delete();

        /** @var VoucherRelation $voucher_relation */
        return $this->voucher_relation()->create([
            'bsn' => resolve(IdentityBsnService::class)->normalizeBsn($bsn),
            'report_type' => $reportType,
        ]);
    }

    /**
     * @param Identity $identity
     * @return int|null
     */
    public static function assignAvailableToIdentityByBsn(Identity $identity): ?int
    {
        if (!$identity->bsn) {
            return null;
        }

        $vouchers = VoucherQuery::whereNotExpired(static::query())
            ->whereNull('identity_id')
            ->whereHas('fund', fn (Builder $q) => FundQuery::whereActiveFilter($q))
            ->whereRelation('fund.organization', fn (Builder $q) => $q->where('bsn_enabled', true))
            ->whereHas('voucher_relation', fn (Builder $q) => $q->where('bsn', $identity->bsn))
            ->get();

        return $vouchers
            ->filter(fn (Voucher $voucher) => $voucher->voucher_relation->assignByBsnIfExists())
            ->count();
    }

    /**
     * @param string|null $client_uid
     * @return $this
     */
    public function makeActivationCode(string $client_uid = null): self
    {
        $queryUnused = self::whereHas('fund', function (Builder $builder) {
            $builder->where('organization_id', $this->fund->organization_id);
        })->whereNull('identity_id')->where(compact('client_uid'));

        $queryUsed = self::whereHas('fund', function (Builder $builder) {
            $builder->where('organization_id', $this->fund->organization_id);
        })->whereNotNull('identity_id')->where(compact('client_uid'));

        if (!is_null($client_uid) && $queryUnused->exists()) {
            /** @var Voucher $voucher */
            $voucher = $queryUnused->first();
            $activation_code = $voucher->activation_code;
        } else {
            $activation_code = self::makeUniqueTokenCallback(function ($value) {
                return
                    Prevalidation::whereUid($value)->doesntExist() &&
                    Voucher::whereActivationCode('activation_code')->doesntExist();
            }, 4, 2);
        }

        if (!is_null($client_uid) && ($oldVoucher = $queryUsed->first()) && $oldVoucher->identity->canReceiveVouchers()) {
            $this->assignToIdentity($oldVoucher->identity);
        }

        return tap($this)->update([
            'activation_code' => $activation_code,
            'client_uid' => $client_uid,
        ]);
    }

    /**
     * @param string $code
     * @param PhysicalCardType|null $type
     * @return PhysicalCard|Model
     */
    public function addPhysicalCard(string $code, ?PhysicalCardType $type = null): PhysicalCard|Model
    {
        return $this->physical_cards()->create([
            'code' => $code,
            'identity_address' => $this->identity->address,
            'physical_card_type_id' => $type?->id,
        ]);
    }

    /**
     * @param array $options
     * @param bool $shouldNotifyRequester
     * @return PhysicalCardRequest|Model
     */
    public function makePhysicalCardRequest(
        array $options,
        bool $shouldNotifyRequester = false
    ): PhysicalCardRequest|Model {
        $cardRequest = $this->physical_card_requests()->create(Arr::only($options, [
            'address', 'house', 'house_addition', 'postcode', 'city', 'employee_id', 'physical_card_type_id',
        ]));

        Event::dispatch(new VoucherPhysicalCardRequestedEvent($this, $cardRequest, $shouldNotifyRequester));

        return $cardRequest;
    }

    /**
     * @return bool
     */
    public function needsTransactionReview(): bool
    {
        return (bool) $this->hasTransactionsWithin(Config::get('forus.transactions.soft_limit'));
    }

    /**
     * @param string $note
     * @param Employee $employee
     * @return Voucher
     */
    public function activateAsSponsor(
        string $note,
        Employee $employee
    ): Voucher {
        $this->update([
            'state' => self::STATE_ACTIVE,
        ]);

        $this->log(
            self::EVENT_ACTIVATED,
            ['voucher' => $this, 'employee' => $employee, 'sponsor' => $this->fund->organization],
            ['note' => $note],
        );

        return $this;
    }

    /**
     * @param string $note
     * @param string $source
     * @return Voucher
     */
    public function activateAsSystem(string $note, string $source): Voucher
    {
        $this->update([
            'state' => self::STATE_ACTIVE,
        ]);

        $this->log(
            self::EVENT_ACTIVATED,
            ['voucher' => $this, 'sponsor' => $this->fund->organization],
            ['note' => $note, 'source' => $source],
            useRequestIdentity: false,
        );

        return $this;
    }

    /**
     * @param string $note
     * @param bool $notifyByEmail
     * @param Employee|null $employee
     * @param string|null $source
     * @throws Throwable
     * @return $this
     */
    public function deactivate(
        string $note = '',
        bool $notifyByEmail = false,
        ?Employee $employee = null,
        ?string $source = null,
    ): Voucher {
        DB::transaction(function () use ($employee, $note, $notifyByEmail, $source) {
            $this->update([
                'state' => self::STATE_DEACTIVATED,
            ]);

            foreach ($this->product_reservations as $reservation) {
                if ($employee && $reservation->isCancelableBySponsor()) {
                    $reservation->cancelBySponsor();
                    continue;
                }

                if (!$employee && $reservation->isCancelableByRequester()) {
                    $reservation->cancelByClient();
                }
            }

            Event::dispatch(new VoucherDeactivated($this, $note, $employee, $notifyByEmail, $source));
        });

        return $this;
    }

    /**
     * @return Collection
     */
    public function requesterHistoryLogs(): Collection
    {
        return $this->logs->sortBy('created_at')->whereIn('event', array_merge([
            self::EVENT_EXPIRED_PRODUCT,
            self::EVENT_EXPIRED_BUDGET,
            self::EVENT_DEACTIVATED,
            self::EVENT_ACTIVATED,
        ], self::EVENTS_CREATED));
    }

    /**
     * @return Carbon|null
     */
    public function deactivationDate(): ?Carbon
    {
        return $this->last_deactivation_log?->created_at;
    }

    /**
     * @param bool $onlyAssigned
     * @return FundBackofficeLog|null
     */
    public function reportBackofficeReceived(bool $onlyAssigned = true): ?FundBackofficeLog
    {
        $voucherShouldReport =
            !$this->parent_id &&
            (!$onlyAssigned || $this->identity_id) &&
            !$this->backoffice_log_received()->exists();

        if ($voucherShouldReport) {
            $backOffice = $this->fund->getBackofficeApi();
            $eligibilityLog = $this->backoffice_log_eligible;
            $useRelationBsn = $this->voucher_relation?->isReportByRelation();
            $bsn = $useRelationBsn ? $this->voucher_relation?->bsn : $this->identity?->bsn;

            if ($backOffice && $bsn) {
                $requestId = $eligibilityLog?->response_id ?? null;
                $backofficeLog = $backOffice->reportReceived($bsn, $requestId);

                $backofficeLog->update([
                    'voucher_id' => $this->id,
                    'voucher_relation_id' => $useRelationBsn ? $this->voucher_relation?->id : null,
                ]);

                return $backofficeLog;
            }
        }

        return null;
    }

    /**
     * @return FundBackofficeLog|null
     */
    public function reportBackofficeFirstUse(): ?FundBackofficeLog
    {
        $receivedLog = $this->backoffice_log_received;
        $reportByRelation = $this?->voucher_relation?->isReportByRelation();
        $onlyAssigned = !$reportByRelation;

        $voucherShouldReport =
            !$this->parent_id &&
            (!$onlyAssigned || $this->identity_id) &&
            !$this->backoffice_log_first_use()->exists();

        if ($voucherShouldReport) {
            $backOffice = $this->fund->getBackofficeApi();
            $bsn = $reportByRelation ? $this?->voucher_relation?->bsn : $this->identity?->bsn;

            if ($backOffice && $bsn) {
                $requestId = $receivedLog->response_id ?? null;
                $backofficeLog = $backOffice->reportFirstUse($bsn, $requestId);

                $backofficeLog->update([
                    'voucher_id' => $this->id,
                    'voucher_relation_id' => $reportByRelation ? $receivedLog?->voucher_relation?->id : null,
                ]);

                return $backofficeLog;
            }
        }

        return null;
    }

    /**
     * @return bool
     */
    public function isFirstReportableUse(): bool
    {
        $reservations = $this->product_vouchers()->whereDoesntHave('product_reservation', function (Builder $query) {
            $query->where('state', ProductReservation::STATE_WAITING);
            $query->whereDoesntHave('extra_payment');
        });

        return $this->transactions()->count() + $reservations->count() === 1;
    }

    /**
     * @param string $scope
     * @param bool $fresh
     * @return int
     */
    public function usedCount(string $scope = 'all', bool $fresh = true): int
    {
        $transactions_count = $fresh ? $this->transactions()->count() : $this->transactions->count();
        $reservations_count = $fresh ? $this->product_vouchers()->count() : $this->product_vouchers->count();

        return (in_array($scope, ['all', 'transactions']) ? $transactions_count : 0) +
            (in_array($scope, ['all', 'reservations']) ? $reservations_count : 0);
    }

    /**
     * @param array $attributes
     * @param bool $reviewRequired
     * @return VoucherTransaction
     */
    public function makeTransaction(
        array $attributes = [],
        bool $reviewRequired = false,
    ): VoucherTransaction {
        $data = array_merge([
            'state' => VoucherTransaction::STATE_PENDING,
            'address' => resolve('token_generator')->address(),
            'initiator' => VoucherTransaction::INITIATOR_PROVIDER,
            'voucher_id' => $this->id,
            'payment_source' => ProductPaymentSource::Voucher,
        ], $attributes);

        return VoucherTransaction::create(array_merge($data, $reviewRequired ? [
            'attempts' => 50,
            'last_attempt_at' => now(),
        ] : []));
    }

    /**
     * @param string $target_iban
     * @param string $target_name
     * @param Employee $employee
     * @return VoucherTransaction
     */
    public function makeDirectPayment(
        string $target_iban,
        string $target_name,
        Employee $employee,
    ): VoucherTransaction {
        return $this->makeTransactionBySponsor($employee, [
            'amount' => $this->amount_available,
            'target' => VoucherTransaction::TARGET_IBAN,
            'target_iban' => $target_iban,
            'target_name' => $target_name,
        ]);
    }

    /**
     * @param Employee $employee
     * @param array $attributes
     * @param string|null $note
     * @param bool|null $noteShared
     * @return VoucherTransaction
     */
    public function makeTransactionBySponsor(
        Employee $employee,
        array $attributes,
        ?string $note = null,
        ?bool $noteShared = false,
    ): VoucherTransaction {
        $isTopUp = Arr::get($attributes, 'target') === VoucherTransaction::TARGET_TOP_UP;
        $state = $isTopUp ? VoucherTransaction::STATE_SUCCESS : VoucherTransaction::STATE_PENDING;

        $transaction = $this->makeTransaction(array_merge($attributes, [
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'employee_id' => $employee->id,
            'branch_id' => $employee->office?->branch_id,
            'branch_name' => $employee->office?->branch_name,
            'branch_number' => $employee->office?->branch_number,
            'payment_time' => $isTopUp ? now() : null,
            'state' => $state,
        ]));

        if ($note) {
            $transaction->addNote('sponsor', $note, $noteShared);
        }

        Event::dispatch(new VoucherTransactionCreated($transaction, $note ? [
            'voucher_transaction_note' => $note,
        ] : []));

        return $transaction;
    }

    /**
     * @param Employee $employee
     * @param string $amount
     * @param string|null $note
     * @return VoucherTransaction
     */
    public function makeSponsorTopUpTransaction(
        Employee $employee,
        string $amount,
        ?string $note = null,
    ): VoucherTransaction {
        return $this->makeTransactionBySponsor($employee, [
            'target' => VoucherTransaction::TARGET_TOP_UP,
            'amount' => $amount,
        ], $note);
    }

    /**
     * @param int|null $seconds
     * @return bool|null
     */
    public function hasTransactionsWithin(?int $seconds): ?bool
    {
        return $seconds ? $this->transactionsWithinQuery($seconds)?->exists() : null;
    }

    /**
     * @param array $records
     * @return Collection
     */
    public function appendRecords(array $records): Collection
    {
        return new Collection(array_map(function ($key) use ($records) {
            $this->appendRecord($key, $records[$key]);
        }, array_keys($records)));
    }

    /**
     * @param string $key
     * @param string $value
     * @param string $note
     * @return VoucherRecord
     */
    public function appendRecord(string $key, string $value, string $note = ''): VoucherRecord
    {
        $record = $this->voucher_records()->create([
            'record_type_id' => RecordType::findByKey($key)->id,
            'value' => $value,
            'note' => $note,
        ]);

        VoucherRecordCreated::dispatch($record);

        return $record;
    }

    /**
     * @return string|null
     */
    public function getRecordsTitle(): ?string
    {
        $records = $this->voucher_records->sortBy(['record_type_id']);
        $recordsMap = $records->pluck('value', 'record_type.key');
        $givenName = Arr::get($recordsMap, 'given_name');
        $familyName = Arr::get($recordsMap, 'family_name');

        return $givenName ? trim("$givenName $familyName") : null;
    }

    /**
     * @param bool $notifyRequesterReserved
     * @param bool $notifyRequesterAdded
     * @param bool $notifyProviderReserved
     * @param bool $notifyProviderReservedBySponsor
     * @return $this
     */
    public function dispatchCreated(
        bool $notifyRequesterReserved = true,
        bool $notifyRequesterAdded = true,
        bool $notifyProviderReserved = true,
        bool $notifyProviderReservedBySponsor = false,
    ): Voucher {
        Event::dispatch(new VoucherCreated(
            $this,
            $notifyRequesterReserved,
            $notifyRequesterAdded,
            $notifyProviderReserved,
            $notifyProviderReservedBySponsor,
        ));

        return $this;
    }

    /**
     * @param Closure(Voucher, Voucher|null): VoucherTransaction $payment
     * @param int|null $reservationId
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function withProviderPaymentLock(Closure $payment, ?int $reservationId = null): VoucherTransaction
    {
        $reservation = $reservationId !== null && $this->product_reservation_id === $reservationId
            ? $this->product_reservation
            : null;

        // lock the funding balance before the child, including when the child was scanned directly
        $lockParent = $reservation?->needsFundingVoucherLock() ?? false;

        return DB::transaction(function () use ($payment, $lockParent) {
            $parent = $lockParent ? $this->parent()->lockForUpdate()->first() : null;
            $voucher = self::query()->lockForUpdate()->findOrFail($this->id);

            return $payment($voucher, $parent);
        });
    }

    /**
     * @param Organization $provider
     * @param Employee|null $employee
     * @param array{amount: string|int|float, amount_voucher?: string|float|null,
     *     amount_extra_cash?: string|int|float|null, product_id?: int|null, fund_provider_product_id?: int|null,
     *     state?: string, voucher_pass_id?: int, product_category_id?: int,
     *     payment_source?: ProductPaymentSource, amount_external?: string|null,
     *     amount_extra_payment_method?: VoucherTransactionPaymentMethod|null,
     *     amount_external_payment_method?: VoucherTransactionPaymentMethod|null,
     *     product_price?: string|null, price_before_discount?: string|null,
     *     price_after_discount?: string|null} $payment
     * @param string|null $note
     * @return VoucherTransaction
     */
    public function makeProviderPayment(
        Organization $provider,
        ?Employee $employee,
        array $payment,
        ?string $note,
    ): VoucherTransaction {
        $transaction = $this->makeTransaction([
            ...$payment,
            'target' => VoucherTransaction::TARGET_PROVIDER,
            'organization_id' => $provider->id,
            'employee_id' => $employee?->id,
            'branch_id' => $employee?->office?->branch_id,
            'branch_number' => $employee?->office?->branch_number,
            'branch_name' => $employee?->office?->branch_name,
        ], $this->needsTransactionReview());

        $note && $transaction->addNote('provider', $note);

        VoucherTransactionCreated::dispatch($transaction, $note ? [
            'voucher_transaction_note' => $note,
        ] : []);

        return $transaction;
    }

    /**
     * @return FundPayoutFormula|null
     */
    protected function getPayoutPartialFormula(): ?FundPayoutFormula
    {
        if (!$this->fund?->fund_config?->allow_voucher_payouts ||
            !$this->fund?->fund_config?->allow_voucher_payouts_partial) {
            return null;
        }

        if ($this->fund?->fund_payout_formulas?->count() !== 1 ||
            $this->fund->fund_payout_formulas[0]->type !== FundPayoutFormula::TYPE_MULTIPLY) {
            return null;
        }

        return $this->fund->fund_payout_formulas[0];
    }

    /**
     * @param int|null $seconds
     * @return Relation|null
     */
    protected function transactionsWithinQuery(?int $seconds): ?Relation
    {
        if (!is_null($seconds)) {
            return $this->transactions()->where('created_at', '>=', now()->subSeconds($seconds));
        }

        return null;
    }

    /**
     * @param int $voucherId
     * @param Identity|null $requester
     * @param int|null $passId
     * @throws ValidationException
     * @return array{Voucher|null, VoucherPass|null}
     */
    private static function lockReservationVoucherAndPass(int $voucherId, ?Identity $requester, ?int $passId): array
    {
        $vouchers = self::query();

        if ($requester && $passId === null) {
            $vouchers->where('identity_id', $requester->id);
        }

        $voucher = $vouchers->lockForUpdate()->find($voucherId);

        $pass = $requester && $passId !== null
            ? VoucherPassQuery::forIdentity($requester->id)->lockForUpdate()->find($passId)
            : null;

        if ($passId !== null && !$pass) {
            throw ValidationException::withMessages([
                'pass_id' => __('validation.exists', ['attribute' => __('validation.attributes.pass_id')]),
            ]);
        }

        if ($requester && (!$voucher || ($pass && $voucher->identity_id !== $pass->owner_identity_id))) {
            throw ValidationException::withMessages([
                'voucher_id' => __('validation.exists', ['attribute' => __('validation.attributes.voucher_id')]),
            ]);
        }

        return [$voucher, $pass];
    }

    /**
     * @param bool $withConfirmation
     * @return string
     */
    private static function generateScanAddress(bool $withConfirmation): string
    {
        // Disjoint first hex digits keep concurrent inserts unique across both column indexes.
        do {
            $address = token_generator()->address();
        } while ((hexdec($address[2]) >= 8) !== $withConfirmation || self::queryByAddress($address)->exists());

        return $address;
    }
}
