<?php

namespace App\Models;

use App\Events\Products\ProductMonitoredFieldsUpdated;

use App\Events\Products\ProductSoldOut;
use App\Events\Products\ProductUpdated;
use App\Http\Requests\Api\Platform\Organizations\Products\BaseProductRequest;
use App\Http\Requests\BaseFormRequest;
use App\Models\Data\ProductExternalPayment;
use App\Models\Enums\ProductDiscountDisplay;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Traits\HasBookmarks;
use App\Scopes\Builders\ProductQuery;
use App\Services\EventLogService\Models\EventLog;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\MediaService\Models\Media;
use App\Services\MediaService\Traits\HasMedia;
use App\Services\TranslationService\Traits\HasOnDemandTranslations;
use App\Traits\HasMarkdownFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/**
 * App\Models\Product.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $product_category_id
 * @property string $name
 * @property string|null $sku
 * @property string|null $ean
 * @property string $description
 * @property string|null $description_text
 * @property string|null $alternative_text
 * @property string $price
 * @property int $total_amount
 * @property bool $unlimited_stock
 * @property string $price_type
 * @property string|null $price_discount
 * @property string|null $price_original
 * @property bool $price_discounted
 * @property ProductDiscountDisplay $price_discount_display
 * @property int $show_on_webshop
 * @property string|null $info_duration
 * @property string|null $info_when
 * @property string|null $info_where
 * @property string|null $info_more_info
 * @property string|null $info_attention
 * @property bool $qr_enabled
 * @property bool $reservation_enabled
 * @property string $reservation_policy
 * @property bool $reservation_fields_enabled
 * @property string $reservation_fields_config
 * @property string $reservation_phone
 * @property string $reservation_address
 * @property string $reservation_birth_date
 * @property string $reservation_note
 * @property string|null $reservation_note_text
 * @property string $reservation_extra_payments
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property \Illuminate\Support\Carbon|null $expire_at
 * @property bool $sold_out
 * @property int|null $sponsor_organization_id
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\Bookmark[] $bookmarks
 * @property-read int|null $bookmarks_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\FundProviderChat[] $fund_provider_chats
 * @property-read int|null $fund_provider_chats_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\FundProviderProduct[] $fund_provider_products
 * @property-read int|null $fund_provider_products_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\FundProvider[] $fund_providers
 * @property-read int|null $fund_providers_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\Fund[] $funds
 * @property-read int|null $funds_count
 * @property-read string $description_html
 * @property-read bool $expired
 * @property-read string $price_discount_locale
 * @property-read string $price_locale
 * @property-read bool $reservation_address_is_required
 * @property-read bool $reservation_birth_date_is_required
 * @property-read bool $reservation_phone_is_required
 * @property-read bool $reservation_user_note_is_required
 * @property-read int|null $stock_amount
 * @property-read \Illuminate\Database\Eloquent\Collection|EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read EventLog|null $logs_last_monitored_field_changed
 * @property-read \Illuminate\Database\Eloquent\Collection|EventLog[] $logs_monitored_field_changed
 * @property-read int|null $logs_monitored_field_changed_count
 * @property-read \Illuminate\Database\Eloquent\Collection|Media[] $medias
 * @property-read int|null $medias_count
 * @property-read \App\Models\Organization $organization
 * @property-read \Illuminate\Database\Eloquent\Collection|Media[] $photos
 * @property-read int|null $photos_count
 * @property-read \App\Models\ProductCategory $product_category
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\FundProviderProductExclusion[] $product_exclusions
 * @property-read int|null $product_exclusions_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\ProductReservation[] $product_reservations
 * @property-read int|null $product_reservations_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\ProductReservation[] $product_reservations_pending
 * @property-read int|null $product_reservations_pending_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\ReservationField[] $reservation_fields
 * @property-read int|null $reservation_fields_count
 * @property-read \Illuminate\Database\Eloquent\Collection|VoucherTransaction[] $voucher_transactions_sold
 * @property-read int|null $voucher_transactions_sold_count
 * @property-read \App\Models\Organization|null $sponsor_organization
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Services\TranslationService\Models\TranslationValue[] $translation_values
 * @property-read int|null $translation_values_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\VoucherTransaction[] $voucher_transactions
 * @property-read int|null $voucher_transactions_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\Voucher[] $vouchers
 * @property-read int|null $vouchers_count
 * @method static Builder<static>|Product newModelQuery()
 * @method static Builder<static>|Product newQuery()
 * @method static Builder<static>|Product onlyTrashed()
 * @method static Builder<static>|Product query()
 * @method static Builder<static>|Product whereAlternativeText($value)
 * @method static Builder<static>|Product whereCreatedAt($value)
 * @method static Builder<static>|Product whereDeletedAt($value)
 * @method static Builder<static>|Product whereDescription($value)
 * @method static Builder<static>|Product whereDescriptionText($value)
 * @method static Builder<static>|Product whereEan($value)
 * @method static Builder<static>|Product whereExpireAt($value)
 * @method static Builder<static>|Product whereId($value)
 * @method static Builder<static>|Product whereInfoAttention($value)
 * @method static Builder<static>|Product whereInfoDuration($value)
 * @method static Builder<static>|Product whereInfoMoreInfo($value)
 * @method static Builder<static>|Product whereInfoWhen($value)
 * @method static Builder<static>|Product whereInfoWhere($value)
 * @method static Builder<static>|Product whereName($value)
 * @method static Builder<static>|Product whereOrganizationId($value)
 * @method static Builder<static>|Product wherePrice($value)
 * @method static Builder<static>|Product wherePriceDiscount($value)
 * @method static Builder<static>|Product wherePriceType($value)
 * @method static Builder<static>|Product whereProductCategoryId($value)
 * @method static Builder<static>|Product whereQrEnabled($value)
 * @method static Builder<static>|Product whereReservationAddress($value)
 * @method static Builder<static>|Product whereReservationBirthDate($value)
 * @method static Builder<static>|Product whereReservationEnabled($value)
 * @method static Builder<static>|Product whereReservationExtraPayments($value)
 * @method static Builder<static>|Product whereReservationFieldsConfig($value)
 * @method static Builder<static>|Product whereReservationFieldsEnabled($value)
 * @method static Builder<static>|Product whereReservationNote($value)
 * @method static Builder<static>|Product whereReservationNoteText($value)
 * @method static Builder<static>|Product whereReservationPhone($value)
 * @method static Builder<static>|Product whereReservationPolicy($value)
 * @method static Builder<static>|Product whereShowOnWebshop($value)
 * @method static Builder<static>|Product whereSku($value)
 * @method static Builder<static>|Product whereSoldOut($value)
 * @method static Builder<static>|Product whereSponsorOrganizationId($value)
 * @method static Builder<static>|Product whereTotalAmount($value)
 * @method static Builder<static>|Product whereUnlimitedStock($value)
 * @method static Builder<static>|Product whereUpdatedAt($value)
 * @method static Builder<static>|Product withTrashed()
 * @method static Builder<static>|Product withoutTrashed()
 * @mixin \Eloquent
 */
class Product extends Model
{
    use HasLogs;
    use HasMedia;
    use SoftDeletes;
    use HasBookmarks;
    use HasMarkdownFields;
    use HasOnDemandTranslations;

    public const string EVENT_CREATED = 'created';
    public const string EVENT_SOLD_OUT = 'sold_out';
    public const string EVENT_EXPIRED = 'expired';
    public const string EVENT_RESERVED = 'reserved';

    public const string EVENT_APPROVED = 'approved';
    public const string EVENT_REVOKED = 'revoked';

    public const string EVENT_MONITORED_FIELDS_UPDATED = 'monitored_fields_updated';

    public const string PRICE_TYPE_FREE = 'free';
    public const string PRICE_TYPE_REGULAR = 'regular';
    public const string PRICE_TYPE_INFORMATIONAL = 'informational';
    public const string PRICE_TYPE_DISCOUNT_FIXED = 'discount_fixed';
    public const string PRICE_TYPE_DISCOUNT_PERCENTAGE = 'discount_percentage';

    public const string RESERVATION_POLICY_ACCEPT = 'accept';
    public const string RESERVATION_POLICY_REVIEW = 'review';
    public const string RESERVATION_POLICY_GLOBAL = 'global';

    public const string RESERVATION_FIELD_REQUIRED = 'required';
    public const string RESERVATION_FIELD_OPTIONAL = 'optional';
    public const string RESERVATION_FIELD_GLOBAL = 'global';
    public const string RESERVATION_FIELD_CUSTOM = 'custom';
    public const string RESERVATION_FIELD_NO = 'no';

    public const string RESERVATION_EXTRA_PAYMENT_GLOBAL = 'global';
    public const string RESERVATION_EXTRA_PAYMENT_YES = 'yes';
    public const string RESERVATION_EXTRA_PAYMENT_NO = 'no';

    public const string CUSTOM_RESERVATION_FIELDS_GLOBAL = 'global';
    public const string CUSTOM_RESERVATION_FIELDS_YES = 'yes';
    public const string CUSTOM_RESERVATION_FIELDS_NO = 'no';

    public const array RESERVATION_FIELDS_PRODUCT = [
        self::RESERVATION_FIELD_REQUIRED,
        self::RESERVATION_FIELD_OPTIONAL,
        self::RESERVATION_FIELD_GLOBAL,
        self::RESERVATION_FIELD_NO,
    ];

    public const array CUSTOM_RESERVATION_FIELDS = [
        self::CUSTOM_RESERVATION_FIELDS_GLOBAL,
        self::CUSTOM_RESERVATION_FIELDS_YES,
        self::CUSTOM_RESERVATION_FIELDS_NO,
    ];

    public const array RESERVATION_NOTE_PRODUCT_OPTIONS = [
        self::RESERVATION_FIELD_GLOBAL,
        self::RESERVATION_FIELD_NO,
        self::RESERVATION_FIELD_CUSTOM,
    ];

    public const array RESERVATION_FIELDS_ORGANIZATION = [
        self::RESERVATION_FIELD_REQUIRED,
        self::RESERVATION_FIELD_OPTIONAL,
        self::RESERVATION_FIELD_NO,
    ];

    public const array RESERVATION_POLICIES = [
        self::RESERVATION_POLICY_ACCEPT,
        self::RESERVATION_POLICY_REVIEW,
        self::RESERVATION_POLICY_GLOBAL,
    ];

    public const array RESERVATION_EXTRA_PAYMENT_OPTIONS = [
        self::RESERVATION_EXTRA_PAYMENT_GLOBAL,
        self::RESERVATION_EXTRA_PAYMENT_YES,
        self::RESERVATION_EXTRA_PAYMENT_NO,
    ];

    public const array PRICE_DISCOUNT_TYPES = [
        self::PRICE_TYPE_DISCOUNT_FIXED,
        self::PRICE_TYPE_DISCOUNT_PERCENTAGE,
    ];

    public const array DEFAULT_EXTERNAL_PRICE_TYPES = self::CHECKOUT_PRICE_TYPES;

    public const array CHECKOUT_PRICE_TYPES = [
        ...self::PRICE_DISCOUNT_TYPES,
        self::PRICE_TYPE_INFORMATIONAL,
    ];

    public const array PRICE_TYPES = [
        self::PRICE_TYPE_FREE,
        self::PRICE_TYPE_REGULAR,
        self::PRICE_TYPE_INFORMATIONAL,
        self::PRICE_TYPE_DISCOUNT_FIXED,
        self::PRICE_TYPE_DISCOUNT_PERCENTAGE,
    ];

    public const array MONITORED_FIELDS = [
        'name', 'description', 'price', 'price_type', 'price_discount', 'alternative_text',
        'info_duration', 'info_when', 'info_where', 'info_more_info', 'info_attention',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'price_original', 'price_discount_display', 'price_discounted',
        'name', 'description', 'description_text', 'organization_id', 'product_category_id',
        'price', 'total_amount', 'expire_at', 'sold_out',
        'unlimited_stock', 'price_type', 'price_discount', 'sponsor_organization_id', 'qr_enabled',
        'reservation_enabled', 'reservation_policy', 'reservation_extra_payments',
        'reservation_phone', 'reservation_address', 'reservation_birth_date', 'alternative_text',
        'reservation_fields_enabled', 'reservation_fields_config', 'reservation_note', 'reservation_note_text',
        'sku', 'ean', 'info_duration', 'info_when', 'info_where', 'info_more_info', 'info_attention',
    ];

    /**
     * @var string[]
     */
    protected $casts = [
        'price_original' => 'decimal:2',
        'price_discounted' => 'boolean',
        'price_discount_display' => ProductDiscountDisplay::class,
        'qr_enabled' => 'boolean',
        'unlimited_stock' => 'boolean',
        'reservation_enabled' => 'boolean',
        'reservation_fields_enabled' => 'boolean',
        'expire_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function sponsor_organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'sponsor_organization_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function product_reservations(): HasMany
    {
        return $this->hasMany(ProductReservation::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function product_reservations_pending(): HasMany
    {
        return $this->product_reservations()->whereIn('state', [
            ProductReservation::STATE_WAITING,
            ProductReservation::STATE_PENDING,
            ProductReservation::STATE_ACCEPTED,
        ])->whereDoesntHave('voucher_transaction');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function voucher_transactions(): HasMany
    {
        return $this->hasMany(VoucherTransaction::class);
    }

    /**
     * @return HasMany
     */
    public function voucher_transactions_sold(): HasMany
    {
        return $this->voucher_transactions()->where('state', '!=', VoucherTransaction::STATE_CANCELED);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function product_category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     */
    public function funds(): HasManyThrough
    {
        return $this->hasManyThrough(Fund::class, FundProduct::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function fund_providers(): BelongsToMany
    {
        return $this
            ->belongsToMany(FundProvider::class, 'fund_provider_products')
            ->whereNull('fund_provider_products.deleted_at');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function fund_provider_products(): HasMany
    {
        return $this->hasMany(FundProviderProduct::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function product_exclusions(): HasMany
    {
        return $this->hasMany(FundProviderProductExclusion::class);
    }

    /**
     * @return MorphMany
     * @noinspection PhpUnused
     */
    public function photos(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->where([
            'type' => 'product_photo',
        ])->orderBy('order');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function fund_provider_chats(): HasMany
    {
        return $this->hasMany(FundProviderChat::class);
    }

    /**
     * @return MorphMany
     * @noinspection PhpUnused
     */
    public function logs_monitored_field_changed(): MorphMany
    {
        return $this->morphMany(EventLog::class, 'loggable')->where([
            'event' => static::EVENT_MONITORED_FIELDS_UPDATED,
        ])->latest();
    }

    /**
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function logs_last_monitored_field_changed(): MorphOne
    {
        return $this->morphOne(EventLog::class, 'loggable')->where([
            'event' => static::EVENT_MONITORED_FIELDS_UPDATED,
        ]);
    }

    /**
     * @noinspection PhpUnused
     * @return HasMany
     */
    public function reservation_fields(): HasMany
    {
        return $this->hasMany(ReservationField::class)->orderBy('order');
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReservationPhoneIsRequiredAttribute(): bool
    {
        return $this->getReservationPhoneField() === self::RESERVATION_FIELD_REQUIRED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReservationAddressIsRequiredAttribute(): bool
    {
        return $this->getReservationAddressField() === self::RESERVATION_FIELD_REQUIRED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReservationBirthDateIsRequiredAttribute(): bool
    {
        return $this->getReservationBirthDateField() === self::RESERVATION_FIELD_REQUIRED;
    }

    /**
     * @return string
     */
    public function getReservationPhoneField(): string
    {
        return $this->getReservationRequesterFieldValue('phone');
    }

    /**
     * @return bool
     */
    public function isReservationPhoneFieldRequested(): bool
    {
        return $this->getReservationPhoneField() !== self::RESERVATION_FIELD_NO;
    }

    /**
     * @return string
     */
    public function getReservationAddressField(): string
    {
        return $this->getReservationRequesterFieldValue('address');
    }

    /**
     * @return bool
     */
    public function isReservationAddressFieldRequested(): bool
    {
        return $this->getReservationAddressField() !== self::RESERVATION_FIELD_NO;
    }

    /**
     * @return string
     */
    public function getReservationBirthDateField(): string
    {
        return $this->getReservationRequesterFieldValue('birth_date');
    }

    /**
     * @return bool
     */
    public function isReservationBirthDateFieldRequested(): bool
    {
        return $this->getReservationBirthDateField() !== self::RESERVATION_FIELD_NO;
    }

    /**
     * @return string|null
     */
    public function getReservationNoteValue(): ?string
    {
        if ($this->reservation_note === self::RESERVATION_FIELD_GLOBAL) {
            return $this->organization->reservation_note
                ? $this->organization->reservation_note_text
                : null;
        }

        return $this->reservation_note === self::RESERVATION_FIELD_CUSTOM
            ? $this->reservation_note_text
            : null;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getReservationUserNoteIsRequiredAttribute(): bool
    {
        return $this->organization->reservation_user_note === self::RESERVATION_FIELD_REQUIRED;
    }

    /**
     * @param Fund $fund
     * @param string|bool $voucherBalance
     * @return bool
     */
    public function reservationExtraPaymentsEnabled(
        Fund $fund,
        string|bool $voucherBalance = false,
    ): bool {
        if (ProductPriceType::forProduct($this)->requiresCheckoutPrice()) {
            return false;
        }

        if ($this->reservation_extra_payments === self::RESERVATION_EXTRA_PAYMENT_GLOBAL) {
            $allowed = $this->organization->reservation_allow_extra_payments;
        } else {
            $allowed = $this->reservation_extra_payments === self::RESERVATION_EXTRA_PAYMENT_YES;
        }

        if (!$allowed || !$this->organization->canReceiveExtraPayments()) {
            return false;
        }

        $extraPaymentsAllowed = $this->organization
            ->fund_providers_allowed_extra_payments
            ->filter(fn (FundProvider $provider) => $provider->fund_id === $fund->id)
            ->isNotEmpty();

        $extraPaymentsFullAllowed = $voucherBalance !== false ? $this->organization
            ->fund_providers_allowed_extra_payments_full
            ->filter(fn (FundProvider $provider) => $provider->fund_id === $fund->id)
            ->isNotEmpty() : null;

        $voucherBalanceIsValid =
            $voucherBalance === false ||
            ($extraPaymentsFullAllowed || ($voucherBalance >= 0.1));

        return $extraPaymentsAllowed && $voucherBalanceIsValid;
    }

    /**
     * The product is sold out.
     *
     * @param $value
     * @return bool
     * @noinspection PhpUnused
     */
    public function getSoldOutAttribute($value): bool
    {
        return (bool) $value;
    }

    /**
     * The product is expired.
     *
     * @return bool
     * @noinspection PhpUnused
     */
    public function getExpiredAttribute(): bool
    {
        return $this->expire_at && $this->expire_at->endOfDay()->isPast();
    }

    /**
     * Count vouchers generated for this product but not used.
     *
     * @param Fund|null $fund
     * @return int
     */
    public function countReserved(?Fund $fund = null): int
    {
        return $this->product_reservations_pending()->where(function (Builder $builder) use ($fund) {
            if ($fund) {
                $builder->whereRelation('voucher', 'fund_id', $fund->id);
            }
        })->count();
    }

    /**
     * Count vouchers generated for this product but not used.
     *
     * @param Fund|null $fund
     * @return int
     */
    public function countReservedCached(?Fund $fund = null): int
    {
        if ($fund === null && isset($this->product_reservations_pending_count)) {
            return (int) $this->product_reservations_pending_count;
        }

        return $this->product_reservations_pending->filter(function (ProductReservation $reservation) use ($fund) {
            return !$fund || $reservation->voucher->fund_id === $fund->id;
        })->count();
    }

    /**
     * @param Voucher $voucher
     * @param int|null $soldCount
     * @return bool
     */
    public function hasStockForVoucher(Voucher $voucher, ?int $soldCount = null): bool
    {
        if ($this->unlimited_stock) {
            return true;
        }

        // a standalone voucher needs a free unit, while a reservation uses the unit it already holds
        $reserved = $voucher->product_reservation_id === null ? $this->countReserved() : 0;

        return ($soldCount ?? $this->countSold()) + $reserved < $this->total_amount;
    }

    /**
     * @param Voucher $voucher
     * @throws ValidationException
     * @return void
     */
    public function validateStockForVoucher(Voucher $voucher): void
    {
        if (!$this->hasStockForVoucher($voucher)) {
            throw ValidationException::withMessages([
                'product_id' => __('validation.product_reservation.product_sold_out'),
            ]);
        }
    }

    /**
     * Count actually sold products.
     *
     * @param Fund|null $fund
     * @return int
     */
    public function countSold(?Fund $fund = null): int
    {
        return $this->voucher_transactions_sold()->where(function (Builder $builder) use ($fund) {
            if ($fund) {
                $builder->whereRelation('voucher', 'fund_id', $fund->id);
            }
        })->count();
    }

    /**
     * Count actually sold products using the loaded count or relation.
     *
     * @param Fund|null $fund
     * @return int
     */
    public function countSoldCached(?Fund $fund = null): int
    {
        if ($fund === null) {
            return $this->voucher_transactions_sold_count ?? $this->voucher_transactions_sold->count();
        }

        return $this->voucher_transactions_sold->where('voucher.fund_id', $fund->id)->count();
    }

    /**
     * @return int|null
     * @noinspection PhpUnused
     */
    public function getStockAmountAttribute(): ?int
    {
        if ($this->unlimited_stock) {
            return null;
        }

        return $this->total_amount - ($this->countReservedCached() + $this->countSoldCached());
    }

    /**
     * Update sold out state for the product.
     *
     * @param bool $notifySoldOut
     * @return void
     */
    public function updateSoldOutState(bool $notifySoldOut = true): void
    {
        if (!$this->unlimited_stock && !$this->isInformational()) {
            $totalProducts = $this->countReserved() + $this->countSold();

            $sold_out = $totalProducts >= $this->total_amount;
            $this->update(compact('sold_out'));

            if ($notifySoldOut) {
                $this->notifySoldOutIfReady();
            }
        }
    }

    /**
     * @return void
     */
    public function notifySoldOutIfReady(): void
    {
        if (!$this->sold_out) {
            return;
        }

        $preparingPayment = $this->product_reservations()
            ->where('state', ProductReservation::STATE_WAITING)
            ->where('amount_extra', '>', 0)
            ->whereDoesntHave('extra_payment')
            ->exists();

        if (!$preparingPayment) {
            broadcast(new ProductSoldOut($this));
        }
    }

    /**
     * @return Builder
     */
    public static function implementationSample(): Builder
    {
        $builder = ProductQuery::approvedForFundsFilter(
            ProductQuery::inStockAndActiveFilter(Product::query()),
            Implementation::activeFundsQuery()->pluck('id')->toArray(),
            filterExcludedProviders: true
        );

        return $builder->inRandomOrder();
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getPriceLocaleAttribute(): string
    {
        return $this->priceLocale();
    }

    /**
     * @return string
     */
    public function priceLocale(): string
    {
        switch ($this->price_type) {
            case self::PRICE_TYPE_FREE: return trans('prices.free');
            case self::PRICE_TYPE_REGULAR: return currency_format_locale($this->price);
            case self::PRICE_TYPE_INFORMATIONAL: return trans('prices.informational');
            case self::PRICE_TYPE_DISCOUNT_FIXED:
            case self::PRICE_TYPE_DISCOUNT_PERCENTAGE: return $this->price_discount_locale;
        }

        return '';
    }

    /**
     * @param Builder<Fund> $funds
     * @return float
     */
    public function minimumPriceForFunds(Builder $funds): float
    {
        $maximumSubsidy = ProductQuery::catalogSubsidies($funds)
            ->join('products', 'products.id', 'fund_provider_products.product_id')
            ->where('products.id', $this->id)
            ->max('fund_provider_products.amount');

        return max($this->price - ($maximumSubsidy ?? 0), 0);
    }

    /**
     * @param string $minimumPrice
     * @return string
     */
    public function minimumPriceLocale(string $minimumPrice): string
    {
        return match ($this->price_type) {
            self::PRICE_TYPE_INFORMATIONAL => trans('prices.in_store_only'),
            self::PRICE_TYPE_REGULAR => $minimumPrice === '0.00'
                ? trans('prices.free')
                : currency_format_locale($minimumPrice),
            default => $this->priceLocale(),
        };
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getPriceDiscountLocaleAttribute(): string
    {
        $amount = match ($this->price_type) {
            self::PRICE_TYPE_DISCOUNT_FIXED => currency_format_locale($this->price_discount),
            self::PRICE_TYPE_DISCOUNT_PERCENTAGE => currency_format(
                $this->price_discount,
                ($this->price_discount - round($this->price_discount)) === 0.0 ? 0 : 2
            ) . '%',
            default => null,
        };

        return !is_null($amount) ? trans('prices.discount', ['amount' => $amount]) : '';
    }

    /**
     * @param Fund $fund
     * @return FundProviderProduct|null
     */
    public function getFundProviderProduct(Fund $fund): ?FundProviderProduct
    {
        $approval = $this->fund_provider_products()
            ->whereRelation('fund_provider', ['fund_id' => $fund->id, 'organization_id' => $this->organization_id])
            ->latest()
            ->latest('id')
            ->first();

        return $approval?->isExpired() ? null : $approval;
    }

    /**
     * @param Request $request
     */
    public function updateExclusions(Request $request): void
    {
        foreach ($request->input('disable_funds', []) as $fund_id) {
            /** @var FundProvider $fundProvider */
            if ($fundProvider = $this->organization->fund_providers()->where([
                'fund_id' => $fund_id,
            ])->first()) {
                $fundProvider->product_exclusions()->firstOrCreate([
                    'product_id' => $this->id,
                ]);

                $fundProvider->fund_provider_products()->where([
                    'product_id' => $this->id,
                ])->delete();
            }
        }

        foreach ($request->input('enable_funds', []) as $fund_id) {
            /** @var FundProvider $fundProvider */
            if ($fundProvider = $this->organization->fund_providers()->where([
                'fund_id' => $fund_id,
            ])->first()) {
                $fundProvider->product_exclusions()->where([
                    'product_id' => $this->id,
                ])->delete();
            }
        }
    }

    /**
     * @param Organization $organization
     * @param BaseProductRequest $request
     * @return $this
     */
    public static function storeFromRequest(Organization $organization, BaseProductRequest $request): self
    {
        $price_type = $request->post('price_type');
        $total_amount = $request->post('total_amount');
        $unlimited_stock = $request->post('unlimited_stock', false);
        $price = $price_type === self::PRICE_TYPE_REGULAR ? $request->post('price') : 0;
        $total_amount = $unlimited_stock || ($price_type === self::PRICE_TYPE_INFORMATIONAL) ? 0 : $total_amount;
        $price_discount = in_array($price_type, self::PRICE_DISCOUNT_TYPES) ? $request->post('price_discount') : 0;

        /** @var Product $product */
        $product = $organization->products()->create([
            ...$request->safe()->only([
                'name', 'description', 'price', 'price_original', 'product_category_id', 'expire_at', 'qr_enabled',
                'reservation_enabled', 'reservation_policy', 'reservation_phone',
                'reservation_address', 'reservation_birth_date', 'alternative_text',
                'reservation_fields_enabled', 'reservation_note', 'reservation_note_text',
                'sku', 'ean', 'info_duration', 'info_when', 'info_where', 'info_more_info', 'info_attention',
            ]),
            ...$organization->canReceiveExtraPayments() ? $request->safe()->only([
                'reservation_extra_payments',
            ]) : [],
            'price' => $price,
            'price_type' => $price_type,
            'price_discounted' => $request->validated('price_discounted', false),
            'price_discount_display' => $request->validated('price_discount_display', ProductDiscountDisplay::Amount->value),
            'total_amount' => $total_amount,
            'price_discount' => $price_discount,
            'unlimited_stock' => $price_type === self::PRICE_TYPE_INFORMATIONAL ? true : $unlimited_stock,
            'reservation_fields_config' => $request->input('reservation_fields_config')
                ?? self::CUSTOM_RESERVATION_FIELDS_GLOBAL,
        ]);

        if ($product->reservation_fields_config === static::CUSTOM_RESERVATION_FIELDS_YES) {
            $product->syncReservationFields($request->get('fields', []));
        }

        if ($request->post('media_uids')) {
            $product->syncMedia($request->post('media_uids'), 'product_photo');
        }

        return $product;
    }

    /**
     * @param BaseFormRequest $request
     * @param bool $bySponsor
     * @return $this
     */
    public function updateFromRequest(
        BaseFormRequest $request,
        bool $bySponsor = false,
    ): self {
        $total_amount = $request->post('total_amount');
        $price = $this->price_type === self::PRICE_TYPE_REGULAR ? $request->post('price') : 0;
        $total_amount = ($this->unlimited_stock || $this->isInformational()) ? 0 : $total_amount;
        $price_discount = in_array($this->price_type, self::PRICE_DISCOUNT_TYPES) ? $request->post('price_discount') : 0;

        $prevMonitoredValues = $this->getMonitoredFields();

        if ($request->post('media_uids')) {
            $this->syncMedia($request->post('media_uids'), 'product_photo');
        }

        $this->update([
            ...$request->safe()->only([
                'price_original', 'price_discount_display', 'price_discounted',
                'name', 'description', 'sold_amount', 'product_category_id', 'expire_at', 'qr_enabled',
                'reservation_enabled', 'reservation_policy', 'reservation_phone',
                'reservation_address', 'reservation_birth_date', 'alternative_text',
                'reservation_fields_enabled', 'reservation_fields_config', 'reservation_note', 'reservation_note_text',
                'sku', 'ean', 'info_duration', 'info_when', 'info_where', 'info_more_info', 'info_attention',
            ]),
            ...$this->organization->canReceiveExtraPayments() ? $request->safe()->only([
                'reservation_extra_payments',
            ]) : [],
            'price' => $price,
            'price_discount' => $price_discount,
            'total_amount' => $total_amount,
        ]);

        Event::dispatch(new ProductUpdated($this));

        if (!$bySponsor) {
            $this->logChangedMonitoredFields($prevMonitoredValues);
        }

        if (!$bySponsor && $this->reservation_fields_config === static::CUSTOM_RESERVATION_FIELDS_YES) {
            $this->syncReservationFields($request->get('fields', []));
        }

        return $this;
    }

    /**
     * @param array $fields
     * @return void
     */
    public function syncReservationFields(array $fields): void
    {
        $this->reservation_fields()
            ->whereNotIn('id', array_filter(Arr::pluck($fields, 'id')))
            ->delete();

        foreach ($fields as $order => $item) {
            $field = $this->reservation_fields()->find(Arr::get($item, 'id'));

            $values = [
                ...Arr::only($item, [
                    'label', 'type', 'description', 'required', 'fillable_by',
                ]),
                'order' => $order,
                'organization_id' => $this->organization_id,
            ];

            if ($field) {
                $field->update($values);
            } else {
                $this->reservation_fields()->create($values);
            }
        }
    }

    /**
     * @return bool
     */
    public function reservationsEnabled(): bool
    {
        return $this->reservation_enabled && $this->organization->reservations_enabled;
    }

    /**
     * @return bool
     */
    public function autoAcceptsReservations(): bool
    {
        if ($this->isInformational()) {
            return false;
        }

        $reservationsEnabled = $this->reservationsEnabled();

        if ($reservationsEnabled && $this->reservation_policy === self::RESERVATION_POLICY_ACCEPT) {
            return true;
        }

        return $reservationsEnabled &&
            ($this->reservation_policy === self::RESERVATION_POLICY_GLOBAL) &&
            $this->organization->reservations_auto_accept;
    }

    /**
     * @param Identity|null $identity
     * @return bool
     */
    public function isBookmarkedBy(?Identity $identity = null): bool
    {
        return $identity && $this->bookmarks->where('identity_address', $identity->address)->isNotEmpty();
    }

    /**
     * @return bool
     */
    public function isInformational(): bool
    {
        return $this->price_type === self::PRICE_TYPE_INFORMATIONAL;
    }

    /**
     * @return bool
     */
    public function isPayoutInformation(): bool
    {
        return $this->isInformational() &&
            $this->id === Implementation::active()?->voucher_payout_informational_product_id;
    }

    /**
     * @return array
     */
    public function getMonitoredFields(): array
    {
        return [
            ...$this->only(static::MONITORED_FIELDS),
            'price' => currency_format_locale(floatval($this->price)),
            'price_type' => match ($this->price_type) {
                self::PRICE_TYPE_FREE => __('prices.free'),
                self::PRICE_TYPE_REGULAR => __('prices.regular'),
                self::PRICE_TYPE_INFORMATIONAL => __('prices.informational'),
                self::PRICE_TYPE_DISCOUNT_FIXED => __('prices.discount_fixed'),
                self::PRICE_TYPE_DISCOUNT_PERCENTAGE => __('prices.discount_percentage'),
            },
            'price_discount' => match ($this->price_type) {
                self::PRICE_TYPE_FREE,
                self::PRICE_TYPE_REGULAR,
                self::PRICE_TYPE_INFORMATIONAL => 'Geen',
                self::PRICE_TYPE_DISCOUNT_FIXED => currency_format_locale(floatval($this->price_discount)),
                self::PRICE_TYPE_DISCOUNT_PERCENTAGE => number_format(floatval($this->price_discount)) . '%',
            },
        ];
    }

    /**
     * @param Fund $fund
     * @return string
     */
    public function fundPrice(Fund $fund): string
    {
        return $this->requesterPriceForApproval($this->getFundProviderProduct($fund));
    }

    /**
     * @param FundProviderProduct|null $approval
     * @return string
     */
    public function requesterPriceForApproval(?FundProviderProduct $approval): string
    {
        return $approval?->isPaymentTypeSubsidy()
            ? currency_format($approval->getUserPrice($this->price))
            : $this->price;
    }

    /**
     * @return ProductPaymentSource
     */
    public function defaultPaymentSource(): ProductPaymentSource
    {
        return in_array($this->price_type, self::DEFAULT_EXTERNAL_PRICE_TYPES, true)
            ? ProductPaymentSource::External
            : ProductPaymentSource::Voucher;
    }

    /**
     * @param FundProviderProduct|null $approval
     * @return ProductPaymentSource
     */
    public function paymentSourceFor(?FundProviderProduct $approval): ProductPaymentSource
    {
        return $approval?->payment_source ?? $this->defaultPaymentSource();
    }

    /**
     * @param Fund $fund
     * @return bool
     */
    public function usesExternalPayment(Fund $fund): bool
    {
        return $this->paymentSourceFor($this->getFundProviderProduct($fund)) === ProductPaymentSource::External;
    }

    /**
     * @param Fund $fund
     * @param FundProviderProduct|null $approval
     * @param bool $allowExternalPayment
     * @param bool $forImmediateAcceptance
     * @return string|null
     */
    public function reservationPaymentError(
        Fund $fund,
        ?FundProviderProduct $approval,
        bool $allowExternalPayment,
        bool $forImmediateAcceptance,
    ): ?string {
        $source = $this->paymentSourceFor($approval);
        $type = ProductPriceType::forProduct($this);

        if ($forImmediateAcceptance && $type->requiresCheckoutPrice() &&
            !$type->allowsUnpricedDiscount($source, $approval)) {
            return __('validation.product_reservation.checkout_price_required');
        }

        if ($source === ProductPaymentSource::Voucher) {
            return null;
        }

        if (!$allowExternalPayment) {
            return __('validation.product_reservation.external_payment_not_supported');
        }

        if (!$fund->allowsExternalPayments($this)) {
            return __('validation.external_payment_disabled');
        }

        if ($forImmediateAcceptance && !$type->requiresCheckoutPrice() &&
            ProductExternalPayment::forPrice($this->price, $approval)->requiresCollection()) {
            return __('validation.product_reservation.external_payment_not_supported');
        }

        return null;
    }

    /**
     * @return bool
     */
    public function hasDiscountPriceType(): bool
    {
        return in_array($this->price_type, self::PRICE_DISCOUNT_TYPES, true);
    }

    /**
     * @return Collection|ReservationField[]
     */
    public function getAvailableReservationFieldsForRequester(): Collection|array
    {
        return match ($this->reservation_fields_config) {
            Product::CUSTOM_RESERVATION_FIELDS_GLOBAL => $this->organization->getReservationFieldsForRequester(),
            Product::CUSTOM_RESERVATION_FIELDS_YES => $this->getReservationFieldsForRequester(),
            Product::CUSTOM_RESERVATION_FIELDS_NO => collect(),
        };
    }

    /**
     * @return Collection|ReservationField[]
     */
    public function getAvailableReservationFieldsForProvider(): Collection|array
    {
        return match ($this->reservation_fields_config) {
            Product::CUSTOM_RESERVATION_FIELDS_GLOBAL => $this->organization->getReservationFieldsForProvider(),
            Product::CUSTOM_RESERVATION_FIELDS_YES => $this->getReservationFieldsForProvider(),
            Product::CUSTOM_RESERVATION_FIELDS_NO => collect(),
        };
    }

    /**
     * @return ReservationField[]|Collection
     */
    public function getReservationFieldsForRequester(): Collection|array
    {
        return $this->reservation_fields->filter(fn (ReservationField $field) => $field->isFillableByRequester())->values();
    }

    /**
     * @return ReservationField[]|Collection
     */
    public function getReservationFieldsForProvider(): Collection|array
    {
        return $this->reservation_fields->filter(fn (ReservationField $field) => $field->isFillableByProvider())->values();
    }

    /**
     * @param string $field
     * @return string
     */
    protected function getReservationRequesterFieldValue(string $field): string
    {
        if (!$this->reservation_fields_enabled) {
            return self::RESERVATION_FIELD_NO;
        }

        return match ($field) {
            'phone' => $this->reservation_phone === self::RESERVATION_FIELD_GLOBAL
                ? $this->organization->reservation_phone
                : $this->reservation_phone,
            'address' => $this->reservation_address === self::RESERVATION_FIELD_GLOBAL
                ? $this->organization->reservation_address
                : $this->reservation_address,
            'birth_date' => $this->reservation_birth_date === self::RESERVATION_FIELD_GLOBAL
                ? $this->organization->reservation_birth_date
                : $this->reservation_birth_date,
        };
    }

    /**
     * @param array $prevMonitoredValues
     * @return void
     */
    protected function logChangedMonitoredFields(array $prevMonitoredValues): void
    {
        $monitoredFields = $this->getMonitoredFields();
        $changedMonitoredFields = array_diff_assoc($prevMonitoredValues, $monitoredFields);
        $changedKeys = array_keys($changedMonitoredFields);

        $data = array_reduce($changedKeys, fn ($data, $key) => array_merge($data, [
            $key => [
                'from' => $prevMonitoredValues[$key],
                'to' => $monitoredFields[$key],
            ],
        ]), []);

        if (count($changedMonitoredFields) > 0) {
            ProductMonitoredFieldsUpdated::dispatch($this, $data);
        }
    }
}
