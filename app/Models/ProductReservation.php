<?php

namespace App\Models;

use App\Events\ProductReservations\ProductReservationAccepted;

use App\Events\ProductReservations\ProductReservationCanceled;
use App\Events\ProductReservations\ProductReservationCreated;
use App\Events\ProductReservations\ProductReservationPending;
use App\Events\ProductReservations\ProductReservationRejected;
use App\Events\ProductReservations\ProductReservationSendProviderMessage;
use App\Events\Products\ProductReserved;
use App\Events\ReservationExtraPayments\ReservationExtraPaymentCreated;
use App\Events\VoucherTransactions\VoucherTransactionCreated;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Models\Traits\HasNotes;
use App\Modules\Voucher\Data\ReservationRedemptionQuote;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Scopes\Builders\ProductQuery;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\MollieService\Exceptions\MollieException;
use App\Services\MollieService\Interfaces\MollieServiceInterface;
use App\Services\MollieService\Objects\Payment;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * App\Models\ProductReservation.
 *
 * @property int $id
 * @property int $product_id
 * @property int $voucher_id
 * @property int|null $voucher_pass_id
 * @property int|null $created_by_identity_id
 * @property int|null $employee_id
 * @property int|null $voucher_transaction_id
 * @property int|null $fund_provider_product_id
 * @property string $amount
 * @property string|null $amount_voucher
 * @property string $amount_extra
 * @property string $amount_external
 * @property ProductPaymentSource $payment_source
 * @property string $price
 * @property string $price_discount
 * @property string $code
 * @property string $price_type
 * @property string $state
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $phone
 * @property string $address
 * @property string|null $street
 * @property string|null $house_nr
 * @property string|null $house_nr_addition
 * @property string|null $postal_code
 * @property string|null $city
 * @property Carbon|null $birth_date
 * @property string|null $user_note
 * @property string|null $note
 * @property string|null $cancellation_note
 * @property string|null $rejection_note
 * @property string|null $accepted_note
 * @property string|null $invoice_number
 * @property bool $archived
 * @property Carbon|null $accepted_at
 * @property Carbon|null $canceled_at
 * @property Carbon|null $rejected_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read \App\Models\Identity|null $created_by_identity
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\ProductReservationFieldValue[] $custom_fields
 * @property-read int|null $custom_fields_count
 * @property-read \App\Models\Employee|null $employee
 * @property-read \App\Models\ReservationExtraPayment|null $extra_payment
 * @property-read \App\Models\FundProviderProduct|null $fund_provider_product
 * @property-read \App\Models\FundProviderProduct|null $fund_provider_product_with_trashed
 * @property-read Carbon $expire_at
 * @property-read string $state_locale
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Services\EventLogService\Models\EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\Note[] $notes
 * @property-read int|null $notes_count
 * @property-read \App\Models\Product $product
 * @property-read \App\Models\Voucher|null $product_voucher
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\ProviderMessage[] $provider_messages
 * @property-read int|null $provider_messages_count
 * @property-read \App\Models\Voucher $voucher
 * @property-read \App\Modules\VoucherPass\Models\VoucherPass|null $voucher_pass
 * @property-read \App\Models\VoucherTransaction|null $voucher_transaction
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAcceptedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAcceptedNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAmountExtra($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereAmountVoucher($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereArchived($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereBirthDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCanceledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCancellationNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereCreatedByIdentityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereEmployeeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereFirstName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereFundProviderProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereHouseNr($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereHouseNrAddition($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereInvoiceNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereLastName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation wherePostalCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation wherePrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation wherePriceDiscount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation wherePriceType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereRejectedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereRejectionNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereState($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereStreet($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereUserNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereVoucherId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereVoucherPassId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation whereVoucherTransactionId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductReservation withoutTrashed()
 * @mixin \Eloquent
 */
class ProductReservation extends Model
{
    use HasLogs;
    use HasNotes;
    use SoftDeletes;

    public const string EVENT_CREATED = 'created';
    public const string EVENT_REJECTED = 'rejected';
    public const string EVENT_ACCEPTED = 'accepted';
    public const string EVENT_PENDING = 'pending';
    public const string EVENT_CANCELED_BY_PROVIDER = 'canceled';
    public const string EVENT_CANCELED_BY_CLIENT = 'canceled_by_client';
    public const string EVENT_CANCELED_BY_SPONSOR = 'canceled_by_sponsor';
    public const string EVENT_CANCELED_PAYMENT_FAILED = 'canceled_payment_failed';
    public const string EVENT_CANCELED_PAYMENT_EXPIRED = 'canceled_payment_expired';
    public const string EVENT_CANCELED_PAYMENT_CANCELED = 'canceled_payment_canceled';
    public const string EVENT_PROVIDER_MESSAGE_CREATED = 'provider_message_created';

    public const string STATE_WAITING = 'waiting';
    public const string STATE_PENDING = 'pending';
    public const string STATE_ACCEPTED = 'accepted';
    public const string STATE_REJECTED = 'rejected';
    public const string STATE_CANCELED_BY_PROVIDER = 'canceled';
    public const string STATE_CANCELED_BY_CLIENT = 'canceled_by_client';
    public const string STATE_CANCELED_BY_SPONSOR = 'canceled_by_sponsor';
    public const string STATE_CANCELED_PAYMENT_FAILED = 'canceled_payment_failed';
    public const string STATE_CANCELED_PAYMENT_EXPIRED = 'canceled_payment_expired';
    public const string STATE_CANCELED_PAYMENT_CANCELED = 'canceled_payment_canceled';
    public const string EVENT_ARCHIVED = 'archived';
    public const string EVENT_UNARCHIVED = 'unarchived';

    /**
     * The events of the product reservation.
     */
    public const array EVENTS = [
        self::EVENT_CREATED,
        self::EVENT_REJECTED,
        self::EVENT_ACCEPTED,
        self::EVENT_PENDING,
        self::EVENT_CANCELED_BY_CLIENT,
        self::EVENT_CANCELED_BY_SPONSOR,
        self::EVENT_CANCELED_BY_PROVIDER,
        self::EVENT_CANCELED_PAYMENT_FAILED,
        self::EVENT_CANCELED_PAYMENT_EXPIRED,
        self::EVENT_CANCELED_PAYMENT_CANCELED,
    ];

    /**
     * The states of the product reservation.
     */
    public const array STATES = [
        self::STATE_WAITING,
        self::STATE_PENDING,
        self::STATE_ACCEPTED,
        self::STATE_REJECTED,
        self::STATE_CANCELED_BY_CLIENT,
        self::STATE_CANCELED_BY_SPONSOR,
        self::STATE_CANCELED_BY_PROVIDER,
        self::STATE_CANCELED_PAYMENT_FAILED,
        self::STATE_CANCELED_PAYMENT_EXPIRED,
        self::STATE_CANCELED_PAYMENT_CANCELED,
    ];

    /**
     * The states of a canceled product reservation.
     */
    public const array STATES_CANCELED = [
        self::STATE_CANCELED_BY_CLIENT,
        self::STATE_CANCELED_BY_SPONSOR,
        self::STATE_CANCELED_BY_PROVIDER,
        self::STATE_CANCELED_PAYMENT_FAILED,
        self::STATE_CANCELED_PAYMENT_EXPIRED,
        self::STATE_CANCELED_PAYMENT_CANCELED,
    ];

    /**
     * The number of days the transaction payout has to be delayed.
     */
    public const int TRANSACTION_DELAY = 14;

    /**
     * @var string[]
     */
    protected $fillable = [
        'product_id', 'voucher_id', 'voucher_pass_id', 'created_by_identity_id',
        'voucher_transaction_id', 'fund_provider_product_id',
        'amount', 'amount_voucher', 'state', 'accepted_at', 'rejected_at', 'canceled_at',
        'price', 'price_type', 'price_discount', 'code', 'note', 'employee_id',
        'first_name', 'last_name', 'user_note', 'phone', 'address', 'birth_date', 'archived',
        'street', 'house_nr', 'house_nr_addition', 'postal_code', 'city', 'amount_extra',
        'cancellation_note', 'rejection_note', 'invoice_number', 'accepted_note', 'payment_source', 'amount_external',
    ];

    /**
     * @var string[]
     */
    protected $casts = [
        'payment_source' => ProductPaymentSource::class,
        'amount_external' => 'decimal:2',
        'archived' => 'boolean',
        'birth_date' => 'datetime',
        'accepted_at' => 'datetime',
        'rejected_at' => 'datetime',
        'canceled_at' => 'datetime',
    ];

    /**
     * @throws Throwable
     * @return string
     */
    public static function makeCode(): string
    {
        do {
            $code = (string) random_int(11111111, 99999999);
        } while (self::query()->where(compact('code'))->exists());

        return $code;
    }

    /**
     * @param $value
     * @return string
     * @noinspection PhpUnused
     */
    public function getAddressAttribute($value): string
    {
        return trim($value ?: sprintf('%s %s', $this->street ?: '', implode(', ', array_filter([
            $this->house_nr, $this->house_nr_addition, $this->postal_code, $this->city,
        ], filled(...)))));
    }

    /**
     * @return Carbon
     * @noinspection PhpUnused
     */
    public function getExpireAtAttribute(): Carbon
    {
        return $this->voucher->calcExpireDateForProduct();
    }

    /**
     * @return BelongsTo
     */
    public function product(): BelongsTo
    {
        /** @var BelongsTo|SoftDeletes $relationShip */
        $relationShip = $this->belongsTo(Product::class);

        return $relationShip->withTrashed();
    }

    /**
     * @return BelongsTo
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /**
     * @return BelongsTo
     */
    public function voucher_pass(): BelongsTo
    {
        return $this->belongsTo(VoucherPass::class);
    }

    /**
     * @return BelongsTo
     */
    public function created_by_identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    /**
     * @return BelongsTo
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo
     */
    public function voucher_transaction(): BelongsTo
    {
        return $this->belongsTo(VoucherTransaction::class);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function product_voucher(): HasOne
    {
        return $this->hasOne(Voucher::class);
    }

    /**
     * @return BelongsTo
     * @noinspection PhpUnused
     */
    public function fund_provider_product(): BelongsTo
    {
        return $this->belongsTo(FundProviderProduct::class);
    }

    /**
     * @return BelongsTo
     * @noinspection PhpUnused
     */
    public function fund_provider_product_with_trashed(): BelongsTo
    {
        return $this->belongsTo(FundProviderProduct::class, 'fund_provider_product_id')->withTrashed();
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function custom_fields(): HasMany
    {
        return $this->hasMany(ProductReservationFieldValue::class);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function extra_payment(): HasOne
    {
        return $this->hasOne(ReservationExtraPayment::class);
    }

    /**
     * @return MorphMany
     * @noinspection PhpUnused
     */
    public function provider_messages(): MorphMany
    {
        return $this->morphMany(ProviderMessage::class, 'mailable');
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getStateLocaleAttribute(): string
    {
        return trans('states.product_reservations.' . $this->state);
    }

    /**
     * @return bool
     */
    public function isExpired(): bool
    {
        return $this->isPending() && !$this->expire_at->endOfDay()->isFuture();
    }

    /**
     * @return bool
     */
    public function isCanceled(): bool
    {
        return in_array($this->state, self::STATES_CANCELED, true);
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isCanceledByClient(): bool
    {
        return $this->state === self::STATE_CANCELED_BY_CLIENT;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isCanceledByProvider(): bool
    {
        return $this->state === self::STATE_CANCELED_BY_PROVIDER;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isCanceledBySponsor(): bool
    {
        return $this->state === self::STATE_CANCELED_BY_SPONSOR;
    }

    /**
     * @return bool
     */
    public function isArchived(): bool
    {
        return $this->archived;
    }

    /**
     * @return bool
     */
    public function isArchivable(): bool
    {
        return !$this->archived && (
            $this->isAccepted() ||
            $this->isRejected() ||
            $this->isCanceled() ||
            $this->isExpired()
        );
    }

    /**
     * @param Employee|null $employee
     * @param string|null $note
     * @param bool $addNoteToRequesterNotification
     * @param int|null $voucherPassId
     * @param VoucherTransactionPaymentMethod|null $externalPaymentMethod
     * @param ReservationRedemptionQuote|null $quote
     * @param VoucherTransactionPaymentMethod|null $extraPaymentMethod
     * @throws Throwable
     * @return $this
     */
    public function acceptProvider(
        ?Employee $employee = null,
        ?string $note = null,
        bool $addNoteToRequesterNotification = false,
        ?int $voucherPassId = null,
        ?VoucherTransactionPaymentMethod $externalPaymentMethod = null,
        ?ReservationRedemptionQuote $quote = null,
        ?VoucherTransactionPaymentMethod $extraPaymentMethod = null,
    ): self {
        return $this->withReservationLock(function (self $lockedReservation) use (
            $employee,
            $note,
            $addNoteToRequesterNotification,
            $voucherPassId,
            $externalPaymentMethod,
            $quote,
            $extraPaymentMethod,
        ): self {
            if ($lockedReservation->product_voucher === null) {
                throw (new ModelNotFoundException())->setModel(Voucher::class);
            }

            if (!$lockedReservation->isPending() || $lockedReservation->voucher_transaction_id !== null) {
                abort(403, __('validation.product_reservation.reservation_not_pending', [
                    'code' => $lockedReservation->code,
                    'state' => $lockedReservation->state,
                ]));
            }

            if ($lockedReservation->product->trashed()) {
                abort(403, sprintf("The product '%s' removed by the provider.", $lockedReservation->product->name));
            }

            if ($quote === null && $lockedReservation->product->isInformational()) {
                abort(403, __('validation.product_reservation.product_is_informational'));
            }

            if ($quote === null && $lockedReservation->requiresCheckoutPrice()) {
                if (!$lockedReservation->canAcceptUnpricedDiscount()) {
                    abort(403, __('validation.product_reservation.checkout_price_required'));
                }

                if (!$lockedReservation->isOfferAvailableForUnpricedRedemption()) {
                    abort(403, __('validation.product_reservation.product_not_found'));
                }
            }

            if (!$externalPaymentMethod && $lockedReservation->usesExternalPayment() &&
                bccomp($lockedReservation->amount_external, '0', 2) > 0) {
                abort(403, __('validation.product_reservation.external_payment_not_supported'));
            }

            if ($lockedReservation->amount_extra > 0) {
                /** @var ReservationExtraPayment|null $extraPayment */
                $extraPayment = $lockedReservation->extra_payment()->lockForUpdate()->first();

                if (!$extraPayment?->isPaid() || $extraPayment->amount_refunded > 0 ||
                    $extraPayment->refunds_active()->lockForUpdate()->exists()) {
                    abort(403, __('policies.reservations.extra_payment_invalid'));
                }
            }

            $transaction = $lockedReservation->makeTransaction(
                $employee,
                voucherPassId: $voucherPassId,
                externalPaymentMethod: $externalPaymentMethod,
                quote: $quote,
                extraPaymentMethod: $extraPaymentMethod,
            );

            return $this->setAccepted($transaction, $note, $addNoteToRequesterNotification);
        });
    }

    /**
     * @return $this
     */
    public function archive(Employee $employee): self
    {
        $this->update(['archived' => true]);
        $this->log(self::EVENT_ARCHIVED, $this->getLogModels($employee));

        return $this;
    }

    /**
     * @return $this
     */
    public function unArchive(Employee $employee): self
    {
        $this->update(['archived' => false]);
        $this->log(self::EVENT_UNARCHIVED, $this->getLogModels($employee));

        return $this;
    }

    /**
     * @param Employee|null $employee
     * @param int|null $voucherPassId
     * @param VoucherTransactionPaymentMethod|null $externalPaymentMethod
     * @param ReservationRedemptionQuote|null $quote
     * @param VoucherTransactionPaymentMethod|null $extraPaymentMethod
     * @return VoucherTransaction
     */
    public function makeTransaction(
        ?Employee $employee = null,
        ?int $voucherPassId = null,
        ?VoucherTransactionPaymentMethod $externalPaymentMethod = null,
        ?ReservationRedemptionQuote $quote = null,
        ?VoucherTransactionPaymentMethod $extraPaymentMethod = null,
    ): VoucherTransaction {
        $fund_end_date = $this->voucher->fund->end_date;

        $transfer_at = $fund_end_date->isPast() ? $fund_end_date : now()->closest(
            now()->addDays(self::TRANSACTION_DELAY),
            $fund_end_date
        );

        $variablePrice = $this->hasVariablePrice();
        $unpriced = $variablePrice && $quote === null;

        return $this->product_voucher->makeTransaction(array_merge([
            'amount' => $this->amount,
            'amount_voucher' => $unpriced ? '0.00' : $this->amount_voucher,
            'product_id' => $this->product_id,
            'product_price' => $variablePrice ? $quote?->priceAfterDiscount : $this->price,
            'transfer_at' => $transfer_at,
            'employee_id' => $employee?->id,
            'branch_id' => $employee?->office?->branch_id,
            'branch_name' => $employee?->office?->branch_name,
            'branch_number' => $employee?->office?->branch_number,
            'target' => VoucherTransaction::TARGET_PROVIDER,
            'organization_id' => $this->product->organization_id,
            'fund_provider_product_id' => $this->fund_provider_product_id ?? null,
            ...$voucherPassId !== null ? ['voucher_pass_id' => $voucherPassId] : [],
            'payment_source' => $this->payment_source,
            'amount_external' => $this->usesExternalPayment() && !$unpriced ? $this->amount_external : null,
            'amount_extra_cash' => $extraPaymentMethod ? $quote?->payment->extraCash : null,
            'amount_extra_payment_method' => $extraPaymentMethod,
            'price_before_discount' => $quote?->checkoutPrice,
            'price_after_discount' => $quote?->priceAfterDiscount,
            ...$externalPaymentMethod !== null ? ['amount_external_payment_method' => $externalPaymentMethod] : [],
        ]));
    }

    /**
     * @throws Throwable
     * @return self
     */
    public function updateStateAfterExtraPaymentReceived(): self
    {
        return $this->withReservationLock(function (self $lockedReservation): self {
            if (!$lockedReservation->isWaiting()) {
                return $lockedReservation;
            }

            /** @var ReservationExtraPayment $extraPayment */
            $extraPayment = $lockedReservation->extra_payment()->lockForUpdate()->firstOrFail();

            if (!$extraPayment->isPaid() || $extraPayment->amount_refunded >= $extraPayment->amount) {
                return $lockedReservation;
            }

            $lockedReservation->update([
                'state' => self::STATE_PENDING,
            ]);

            Event::dispatch(new ProductReservationPending($lockedReservation));

            if ($lockedReservation->canAutoAccept() &&
                $extraPayment->amount_refunded <= 0 &&
                !$extraPayment->refunds_active()->exists()) {
                return $lockedReservation->acceptProvider();
            }

            return $lockedReservation;
        });
    }

    /**
     * @param VoucherTransaction $transaction
     * @param string|null $note
     * @param bool $addNoteToRequesterNotification
     * @return $this
     */
    public function setAccepted(
        VoucherTransaction $transaction,
        ?string $note = null,
        bool $addNoteToRequesterNotification = false,
    ): self {
        $this->voucher_transaction()->associate($transaction);

        $this->update([
            'state' => self::STATE_ACCEPTED,
            'accepted_at' => now(),
            'accepted_note' => $note,
        ]);

        Event::dispatch(new VoucherTransactionCreated($transaction));
        Event::dispatch(new ProductReservationAccepted($this, $addNoteToRequesterNotification));

        return $this;
    }

    /**
     * @param Employee|null $employee
     * @param string|null $note
     * @param bool $addNoteToRequesterNotification
     * @param bool $afterFullRefund
     * @throws Throwable
     * @return self
     */
    public function rejectOrCancelProvider(
        ?Employee $employee = null,
        ?string $note = null,
        bool $addNoteToRequesterNotification = false,
        bool $afterFullRefund = false,
    ): self {
        return $this->withReservationLock(function (self $lockedReservation) use (
            $employee,
            $note,
            $addNoteToRequesterNotification,
            $afterFullRefund,
        ): self {
            if ($afterFullRefund && ($lockedReservation->isCanceled() || $lockedReservation->isRejected())) {
                return $lockedReservation;
            }

            abort_if(!$afterFullRefund && $lockedReservation->state !== $this->state, 403);

            $lockedReservation->load([
                'extra_payment' => fn (HasOne $query) => $query->lockForUpdate(),
                'voucher_transaction' => fn (BelongsTo $query) => $query->lockForUpdate(),
            ]);

            $isAccepted = $lockedReservation->isAccepted();
            $canCancel = $lockedReservation->isCancelableByProvider();

            if ($afterFullRefund && $isAccepted && !$canCancel) {
                return $lockedReservation;
            }

            abort_unless($canCancel, 403);

            $lockedReservation->update($isAccepted ? [
                'state' => self::STATE_CANCELED_BY_PROVIDER,
                'canceled_at' => now(),
                'employee_id' => $employee?->id,
                'cancellation_note' => $note,
            ] : [
                'state' => self::STATE_REJECTED,
                'rejected_at' => now(),
                'employee_id' => $employee?->id,
                'rejection_note' => $note,
            ]);

            if ($isAccepted) {
                $lockedReservation->voucher_transaction->cancelPending($employee, false);
            }

            $lockedReservation->product->updateSoldOutState(notifySoldOut: false);

            if ($isAccepted) {
                Event::dispatch(new ProductReservationCanceled($lockedReservation, $addNoteToRequesterNotification));
            } else {
                Event::dispatch(new ProductReservationRejected($lockedReservation, $addNoteToRequesterNotification));
            }

            return $lockedReservation;
        });
    }

    /**
     * @return bool
     */
    public function isWaiting(): bool
    {
        return $this->state === self::STATE_WAITING;
    }

    /**
     * @return bool
     */
    public function requiresExtraPayment(): bool
    {
        return $this->isWaiting() && bccomp($this->amount_extra, '0', 2) > 0;
    }

    /**
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->state === self::STATE_PENDING;
    }

    /**
     * @return string|null
     */
    public function fixedPriceVoucherDebit(): ?string
    {
        if ($this->usesExternalPayment() || $this->hasVariablePrice()) {
            return null;
        }

        return $this->amount_voucher ?? $this->amount;
    }

    /**
     * @param bool $includeOnlineExtra
     * @return Product
     */
    public function requesterPriceSnapshot(bool $includeOnlineExtra = true): Product
    {
        if ($this->hasVariablePrice() && !$this->usesExternalPayment() && !$this->hasUnreportedCheckoutPrice()) {
            $transaction = $this->voucher_transaction;

            return new Product([
                'price_type' => Product::PRICE_TYPE_REGULAR,
                'price' => bcadd($transaction->amount_voucher, $transaction->amount_extra_cash ?? '0', 2),
            ]);
        }

        $price = $this->price;
        $voucherDebit = $this->fixedPriceVoucherDebit();

        if ($includeOnlineExtra && $voucherDebit !== null && $this->amount_extra > 0) {
            $price = bcadd($voucherDebit, $this->amount_extra, 2);
        } elseif ($this->usesExternalPayment() || $this->fund_provider_product_with_trashed?->isPaymentTypeSubsidy()) {
            $price = $this->amount_voucher ?? ($this->amount ?: $this->price);
        }

        return new Product([
            ...$this->only([
                'price_type', 'price_discount',
            ]),
            'price' => $price,
        ]);
    }

    /**
     * @return string|null
     */
    public function externalPriceLocale(): ?string
    {
        if (!$this->usesExternalPayment() || $this->price_type === Product::PRICE_TYPE_FREE) {
            return null;
        }

        if ($this->hasUnreportedCheckoutPrice()) {
            return null;
        }

        return currency_format_locale($this->amount_external);
    }

    /**
     * @return bool
     */
    public function hasVariablePrice(): bool
    {
        return ProductPriceType::from($this->price_type)->requiresCheckoutPrice();
    }

    /**
     * @return bool
     */
    public function hasUnreportedCheckoutPrice(): bool
    {
        return $this->hasVariablePrice() && $this->voucher_transaction?->price_before_discount === null;
    }

    /**
     * @return string|null
     */
    public function reportedSettlementAmount(): ?string
    {
        return $this->hasUnreportedCheckoutPrice() && bccomp($this->amount, '0', 2) === 0
            ? null
            : $this->amount;
    }

    /**
     * @return bool
     */
    public function requiresCheckoutPrice(): bool
    {
        return $this->isPending() && $this->hasVariablePrice();
    }

    /**
     * @return bool
     */
    public function usesExternalPayment(): bool
    {
        return $this->payment_source === ProductPaymentSource::External;
    }

    /**
     * @return bool
     */
    public function needsFundingVoucherLock(): bool
    {
        return $this->requiresCheckoutPrice() && !$this->usesExternalPayment();
    }

    /**
     * @return bool
     */
    public function isAccepted(): bool
    {
        return $this->state === self::STATE_ACCEPTED;
    }

    /**
     * @return bool
     */
    public function isRejected(): bool
    {
        return $this->state === self::STATE_REJECTED;
    }

    /**
     * @return bool
     */
    public function isCancelableByProvider(): bool
    {
        if ($this->isCancelableBeforeAcceptance()) {
            return true;
        }

        if ($this->isWaiting()) {
            return $this->extra_payment?->isExpired() || $this->extra_payment?->isFullyRefunded();
        }

        if ($this->isPending()) {
            return !$this->extra_payment || $this->extra_payment?->isFullyRefunded();
        }

        if ($this->isAccepted()) {
            return $this->voucher_transaction?->isCancelable() &&
                (!$this->extra_payment || $this->extra_payment->isFullyRefunded());
        }

        return false;
    }

    /**
     * @return bool
     */
    public function isCancelableByRequester(): bool
    {
        if (!$this->isPendingOrWaitingWithoutTransaction()) {
            return false;
        }

        if (!$this->extra_payment) {
            return true;
        }

        if ($this->extra_payment->isPaid()) {
            return false;
        }

        return $this->extra_payment->isCancelable() || ($this->isWaiting() && $this->expiresIn() <= 0);
    }

    /**
     * @return bool
     */
    public function isCancelableBySponsor(): bool
    {
        return $this->isCancelableBeforeAcceptance();
    }

    /**
     * @throws Throwable
     * @return Voucher
     */
    public function makeVoucher(): Voucher
    {
        return $this->voucher->buyProductVoucher($this->product, $this);
    }

    /**
     * @param Closure|null $authorize
     * @throws Throwable
     * @return bool|null
     */
    public function cancelByClient(?Closure $authorize = null): ?bool
    {
        return $this->cancelByState(self::STATE_CANCELED_BY_CLIENT, $authorize);
    }

    /**
     * @throws Throwable
     * @return bool|null
     */
    public function cancelBySponsor(): ?bool
    {
        return $this->cancelByState(self::STATE_CANCELED_BY_SPONSOR);
    }

    /**
     * @param string $state
     * @param Closure|null $authorize
     * @throws Throwable
     * @return bool
     */
    public function cancelByState(string $state, ?Closure $authorize = null): bool
    {
        return $this->withReservationLock(function (self $lockedReservation) use ($state, $authorize): bool {
            if (!$lockedReservation->isPendingOrWaitingWithoutTransaction()) {
                return false;
            }

            if ($state === self::STATE_CANCELED_BY_CLIENT) {
                if ($authorize) {
                    $authorize($lockedReservation);
                }

                $lockedReservation->load(['extra_payment' => fn (HasOne $query) => $query->lockForUpdate()]);

                if (!$lockedReservation->isCancelableByRequester()) {
                    return false;
                }
            }

            if ($state === self::STATE_CANCELED_PAYMENT_EXPIRED) {
                $extraIsPaid = $lockedReservation->extra_payment()->lockForUpdate()->first()?->isPaid() ?? false;

                if (!$lockedReservation->isWaiting() || $extraIsPaid) {
                    return false;
                }
            }

            $lockedReservation->product_voucher?->delete();

            $this->update([
                'state' => $state,
                'canceled_at' => now(),
            ]);

            $lockedReservation->product->updateSoldOutState(notifySoldOut: false);
            Event::dispatch(new ProductReservationCanceled($this));

            return true;
        });
    }

    /**
     * @param string|null $identity_address
     * @param string|null $note
     * @param int|null $voucherPassId
     * @param VoucherTransactionPaymentMethod|null $externalPaymentMethod
     * @param ReservationRedemptionQuote|null $quote
     * @param VoucherTransactionPaymentMethod|null $extraPaymentMethod
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function acceptByApp(
        ?string $identity_address,
        ?string $note = null,
        ?int $voucherPassId = null,
        ?VoucherTransactionPaymentMethod $externalPaymentMethod = null,
        ?ReservationRedemptionQuote $quote = null,
        ?VoucherTransactionPaymentMethod $extraPaymentMethod = null,
    ): VoucherTransaction {
        $voucher = $this->product_voucher;
        $needsReview = $voucher->needsTransactionReview();

        $employee = $voucher->product->organization->findEmployee($identity_address);
        $transaction = $this->acceptProvider(
            $employee,
            voucherPassId: $voucherPassId,
            externalPaymentMethod: $externalPaymentMethod,
            quote: $quote,
            extraPaymentMethod: $extraPaymentMethod,
        )->voucher_transaction;
        $transaction->wasRecentlyCreated = true;

        $needsReview && $transaction->setForReview();
        $note && $transaction->addNote('provider', $note);

        return $transaction;
    }

    /**
     * @param Implementation $implementation
     * @throws Throwable
     * @return Payment|null
     */
    public function createExtraPayment(Implementation $implementation): ?Payment
    {
        try {
            $payment = $this->createExtraPaymentMollie($implementation, $this->amount_extra);

            return $payment;
        } finally {
            if (!isset($payment)) {
                $this->discardFailedBooking();
            }
        }
    }

    /**
     * @param Employee|null $employee
     * @throws MollieException|Throwable
     * @return ReservationExtraPayment|null
     */
    public function fetchExtraPayment(?Employee $employee): ?ReservationExtraPayment
    {
        if ($this->extra_payment?->payment_id && $this->extra_payment?->isMollieType()) {
            return $this->extra_payment->fetchAndUpdateMolliePayment($employee);
        }

        return null;
    }

    /**
     * @param Employee|null $employee
     * @param string|null $cancellationNote
     * @param bool $cancellationNoteShare
     * @throws Throwable
     * @throws MollieException
     * @return ReservationExtraPaymentRefund|null
     */
    public function refundExtraPayment(
        ?Employee $employee,
        ?string $cancellationNote = null,
        bool $cancellationNoteShare = false,
    ): ?ReservationExtraPaymentRefund {
        if ($this->extra_payment?->payment_id && $this->extra_payment->isMollieType()) {
            $this->extra_payment->update([
                'cancellation_note' => $cancellationNote,
                'cancellation_note_share' => $cancellationNoteShare,
            ]);

            return $this->extra_payment->createMollieRefund($employee);
        }

        return null;
    }

    /**
     * @return int|null
     */
    public function expiresIn(): ?int
    {
        if ($this->created_at && $this->isWaiting()) {
            $timeOffset = Config::get('forus.reservations.extra_payment_waiting_time');
            $expireAt = $this->created_at->clone()->addMinutes($timeOffset);
            $expiresIn = now()->diffInSeconds($expireAt);

            return max(min($expiresIn, $this->extra_payment?->expiresIn() ?? $expiresIn), 0) ?: null;
        }

        return null;
    }

    /**
     * @return bool
     */
    public function hasValidBookingApproval(): bool
    {
        if ($this->fund_provider_product_id === null) {
            return true;
        }

        $approval = $this->fund_provider_product_with_trashed;

        return $approval &&
            $approval->product_id === $this->product_id &&
            $approval->fund_provider?->fund_id === $this->voucher->fund_id &&
            $approval->fund_provider->organization_id === $this->product->organization_id;
    }

    /**
     * @param Voucher $productVoucher
     * @param Voucher $fundingVoucher
     * @return bool
     */
    public function matchesProductVoucher(Voucher $productVoucher, Voucher $fundingVoucher): bool
    {
        return $productVoucher->parent_id === $fundingVoucher->id &&
            $productVoucher->product_id === $this->product_id &&
            $productVoucher->fund_id === $fundingVoucher->fund_id &&
            $productVoucher->identity_id === $fundingVoucher->identity_id;
    }

    /**
     * @return bool
     */
    public function canAcceptUnpricedDiscount(): bool
    {
        $type = ProductPriceType::from($this->price_type);
        $productVoucher = $this->product_voucher;

        return
            $productVoucher && $this->voucher &&
            $this->matchesProductVoucher($productVoucher, $this->voucher) &&
            $type->allowsUnpricedDiscount($this->payment_source, $this->fund_provider_product_with_trashed) &&
            $this->hasValidBookingApproval() &&
            bccomp($this->amount, '0', 2) === 0 &&
            bccomp($this->amount_voucher ?? '0', '0', 2) === 0 &&
            bccomp($this->amount_extra ?? '0', '0', 2) === 0 &&
            bccomp($this->amount_external, '0', 2) === 0 &&
            bccomp($productVoucher->amount, '0', 2) === 0;
    }

    /**
     * @return bool
     */
    public function canAutoAccept(): bool
    {
        if ($this->product->trashed() || !$this->product->autoAcceptsReservations()) {
            return false;
        }

        return $this->hasVariablePrice() ? $this->canAcceptUnpricedDiscount() : !$this->usesExternalPayment();
    }

    /**
     * @return bool
     */
    public function requiresAppCheckout(): bool
    {
        if ($this->price_type === Product::PRICE_TYPE_INFORMATIONAL || $this->product->isInformational()) {
            return true;
        }

        if ($this->requiresCheckoutPrice()) {
            return !$this->canAcceptUnpricedDiscount();
        }

        return $this->usesExternalPayment() && bccomp($this->amount_external, '0', 2) > 0;
    }

    /**
     * @return bool
     */
    public function isAcceptable(): bool
    {
        return
            $this->isPending() &&
            !$this->requiresAppCheckout() &&
            !$this->product->trashed() &&
            (!$this->extra_payment || $this->extra_payment->isPaid()) &&
            (!$this->extra_payment || $this->extra_payment->refunds_active->isEmpty()) &&
            ($this->requiresCheckoutPrice() ? $this->isOfferAvailableForUnpricedRedemption() : !$this->isExpired());
    }

    /**
     * @param string $message
     * @param Employee|null $employee
     * @return ProviderMessage
     */
    public function addProviderMessage(string $message, ?Employee $employee): ProviderMessage
    {
        $providerMessage = $this->provider_messages()->create([
            'type' => ProviderMessage::TYPE_REGULAR_MESSAGE,
            'message' => $message,
            'employee_id' => $employee?->id,
            'identity_id' => $this->voucher->identity_id,
        ]);

        Event::dispatch(new ProductReservationSendProviderMessage($this, $providerMessage));

        return $providerMessage;
    }

    /**
     * @return bool
     */
    public function regularProviderMessageAllowed(): bool
    {
        return (bool) $this
            ->product
            ->organization
            ->fund_providers
            ->first(function (FundProvider $fundProvider) {
                return
                    $fundProvider->isAccepted() &&
                    $fundProvider->allow_provider_messages &&
                    $this->voucher->fund_id === $fundProvider->fund_id;
            });
    }

    /**
     * @param Employee|null $employee
     * @param array $extraModels
     * @return array
     */
    protected function getLogModels(?Employee $employee = null, array $extraModels = []): array
    {
        return array_merge([
            'provider' => $this->product->organization,
            'employee' => $employee,
            'product_reservation' => $this,
        ], $extraModels);
    }

    /**
     * @param Implementation $implementation
     * @param float $amount
     * @param string $currency
     * @throws Throwable
     * @return Payment|null
     */
    protected function createExtraPaymentMollie(
        Implementation $implementation,
        float $amount,
        string $currency = 'EUR',
    ): ?Payment {
        if (!$this->product->organization?->mollie_connection?->onboardingComplete()) {
            return null;
        }

        $payment = $this->product->organization->mollie_connection->createPayment([
            'method' => MollieServiceInterface::PAYMENT_METHOD_IDEAL,
            'amount' => $amount,
            'currency' => $currency,
            'description' => trans('extra-payments.payment.description'),
            'redirect_url' => $implementation->urlWebshop("/reservations/$this->id?checkout=1"),
            'cancel_url' => $implementation->urlWebshop("/reservations/$this->id"),
        ]);

        if (!$payment) {
            return null;
        }

        return $this->withReservationLock(function (self $reservation) use ($payment, $amount, $currency) {
            $productVoucher = $reservation->product_voucher;

            if (!$reservation->isWaiting() || !$productVoucher || $reservation->extra_payment()->exists()) {
                return null;
            }

            $extraPayment = $reservation->extra_payment()->create([
                'type' => ReservationExtraPayment::TYPE_MOLLIE,
                'state' => $payment->status,
                'amount' => $amount,
                'currency' => $currency,
                'method' => $payment->method,
                'expires_at' => $payment->expires_at?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                'payment_id' => $payment->id,
            ]);

            $reservation->product->notifySoldOutIfReady();
            ProductReserved::dispatch($reservation->product, $productVoucher);
            ProductReservationCreated::dispatch($reservation);
            Event::dispatch(new ReservationExtraPaymentCreated($extraPayment));

            return $payment;
        }, lockFundingVoucher: true);
    }

    /**
     * Release the hold and let the requester reuse uploaded files if Mollie did not start checkout.
     *
     * @throws Throwable
     * @return void
     */
    private function discardFailedBooking(): void
    {
        DB::transaction(function () {
            if ($this->extra_payment()->exists() || !$this->cancelByState(self::STATE_CANCELED_PAYMENT_EXPIRED)) {
                return;
            }

            foreach ($this->custom_fields as $field) {
                $field->files()->update(['fileable_id' => null, 'fileable_type' => null]);
            }

            $this->delete();
        });
    }

    /**
     * @return bool
     */
    private function isOfferAvailableForUnpricedRedemption(): bool
    {
        $product = $this->product;

        if ($this->isExpired() || !$this->voucher->isActivated() || $product->expired ||
            !$product->hasStockForVoucher($this->product_voucher, $product->voucher_transactions_sold_count ?? null)) {
            return false;
        }

        return ProductQuery::approvedForFundsFilter(
            Product::whereKey($this->product_id),
            $this->voucher->fund_id,
            filterExcludedProviders: true,
        )->exists();
    }

    /**
     * @return bool
     */
    private function isPendingOrWaitingWithoutTransaction(): bool
    {
        return $this->voucher_transaction_id === null && ($this->isWaiting() || $this->isPending());
    }

    /**
     * @return bool
     */
    private function isCancelableBeforeAcceptance(): bool
    {
        if (!$this->isWaiting() && !$this->isPending()) {
            return false;
        }

        return
            !$this->extra_payment ||
            $this->extra_payment->isExpired() ||
            $this->extra_payment->isCanceled() ||
            $this->extra_payment->isCancelable();
    }

    /**
     * @template T
     * @param Closure(self): T $callback
     * @param bool $lockFundingVoucher
     * @throws Throwable
     * @return T
     */
    private function withReservationLock(Closure $callback, bool $lockFundingVoucher = false): mixed
    {
        return DB::transaction(function () use ($callback, $lockFundingVoucher) {
            $fundingVoucher = $lockFundingVoucher ? $this->voucher()->lockForUpdate()->firstOrFail() : null;
            $productVoucher = $this->product_voucher()->lockForUpdate()->first();
            $product = $this->product()->lockForUpdate()->firstOrFail();
            $lockedReservation = self::query()->lockForUpdate()->findOrFail($this->id);

            $lockedReservation->setRelation('product_voucher', $productVoucher);
            $lockedReservation->setRelation('product', $product);

            if ($fundingVoucher) {
                $lockedReservation->setRelation('voucher', $fundingVoucher);
            }

            return $callback($lockedReservation);
        });
    }
}
