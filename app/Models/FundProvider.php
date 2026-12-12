<?php

namespace App\Models;

use App\Events\FundProviders\FundProviderStateUpdated;
use App\Events\Products\ProductApproved;
use App\Events\Products\ProductRevoked;
use App\Models\Enums\ProductPaymentSource;
use App\Scopes\Builders\FundProviderQuery;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\ImplementationQuery;
use App\Services\EventLogService\Traits\HasLogs;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/**
 * App\Models\FundProvider.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $fund_id
 * @property bool $allow_budget
 * @property bool $allow_products
 * @property bool $allow_some_products
 * @property bool $allow_extra_payments
 * @property bool $allow_extra_payments_full
 * @property bool $allow_provider_messages
 * @property bool $excluded
 * @property string $state
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Fund $fund
 * @property-read Collection|\App\Models\FundProviderChat[] $fund_provider_chats
 * @property-read int|null $fund_provider_chats_count
 * @property-read Collection|\App\Models\FundProviderProduct[] $fund_provider_products
 * @property-read int|null $fund_provider_products_count
 * @property-read Collection|\App\Models\FundProviderProduct[] $fund_provider_products_with_trashed
 * @property-read int|null $fund_provider_products_with_trashed_count
 * @property-read string $state_locale
 * @property-read Collection|\App\Services\EventLogService\Models\EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read \App\Models\Organization $organization
 * @property-read Collection|\App\Models\FundProviderProductExclusion[] $product_exclusions
 * @property-read int|null $product_exclusions_count
 * @property-read Collection|\App\Models\Product[] $products
 * @property-read int|null $products_count
 * @method static Builder<static>|FundProvider newModelQuery()
 * @method static Builder<static>|FundProvider newQuery()
 * @method static Builder<static>|FundProvider query()
 * @method static Builder<static>|FundProvider whereAllowBudget($value)
 * @method static Builder<static>|FundProvider whereAllowExtraPayments($value)
 * @method static Builder<static>|FundProvider whereAllowExtraPaymentsFull($value)
 * @method static Builder<static>|FundProvider whereAllowProducts($value)
 * @method static Builder<static>|FundProvider whereAllowProviderMessages($value)
 * @method static Builder<static>|FundProvider whereAllowSomeProducts($value)
 * @method static Builder<static>|FundProvider whereCreatedAt($value)
 * @method static Builder<static>|FundProvider whereExcluded($value)
 * @method static Builder<static>|FundProvider whereFundId($value)
 * @method static Builder<static>|FundProvider whereId($value)
 * @method static Builder<static>|FundProvider whereOrganizationId($value)
 * @method static Builder<static>|FundProvider whereState($value)
 * @method static Builder<static>|FundProvider whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class FundProvider extends Model
{
    use HasLogs;

    public const string EVENT_BUNQ_TRANSACTION_SUCCESS = 'bunq_transaction_success';
    public const string EVENT_STATE_ACCEPTED = 'state_accepted';
    public const string EVENT_STATE_REJECTED = 'state_rejected';
    public const string EVENT_STATE_UNSUBSCRIBED = 'state_unsubscribed';
    public const string EVENT_APPROVED_BUDGET = 'approved_budget';
    public const string EVENT_REVOKED_BUDGET = 'revoked_budget';
    public const string EVENT_APPROVED_PRODUCTS = 'approved_products';
    public const string EVENT_REVOKED_PRODUCTS = 'revoked_products';
    public const string EVENT_SPONSOR_MESSAGE = 'sponsor_message';
    public const string EVENT_FUND_EXPIRING = 'fund_expiring';
    public const string EVENT_FUND_STARTED = 'fund_started';
    public const string EVENT_FUND_ENDED = 'fund_ended';

    public const string STATE_PENDING = 'pending';
    public const string STATE_ACCEPTED = 'accepted';
    public const string STATE_REJECTED = 'rejected';
    public const string STATE_UNSUBSCRIBED = 'unsubscribed';

    public const array STATES = [
        self::STATE_PENDING,
        self::STATE_ACCEPTED,
        self::STATE_REJECTED,
        self::STATE_UNSUBSCRIBED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'organization_id', 'fund_id', 'state',
        'allow_extra_payments', 'allow_extra_payments_full',
        'allow_products', 'allow_budget', 'allow_some_products', 'excluded',
        'allow_provider_messages',
        'product_id',
    ];

    /**
     * @var array
     */
    protected $casts = [
        'excluded' => 'boolean',
        'allow_budget' => 'boolean',
        'allow_products' => 'boolean',
        'allow_some_products' => 'boolean',
        'allow_extra_payments' => 'boolean',
        'allow_provider_messages' => 'boolean',
        'allow_extra_payments_full' => 'boolean',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     * @noinspection PhpUnused
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'fund_provider_products');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_provider_products(): HasMany
    {
        return $this->hasMany(FundProviderProduct::class);
    }

    /**
     * @param Organization $organization
     * @return array
     */
    public static function makeTotalsMeta(Organization $organization): array
    {
        return [
            'active' => static::queryActive($organization)->count(),
            'pending' => static::queryPending($organization)->count(),
            'archived' => static::queryArchived($organization)->count(),
            'available' => static::queryAvailableFunds($organization)->count(),
            'invitations' => static::queryInvitationsActive($organization)->count(),
            'unsubscribed' => static::queryUnsubscribed($organization)->count(),
            'invitations_archived' => static::queryInvitationsArchived($organization)->count(),
        ];
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation
     */
    public static function queryPending(Organization $organization): Builder|Relation
    {
        return $organization
            ->fund_providers()
            ->whereNotIn('id', self::queryActive($organization)->select('id'))
            ->whereNotIn('id', self::queryArchived($organization)->select('id'))
            ->whereNotIn('id', self::queryUnsubscribed($organization)->select('id'));
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation
     */
    public static function queryArchived(Organization $organization): Builder|Relation
    {
        return $organization
            ->fund_providers()
            ->whereHas('fund', fn (Builder $q) => FundQuery::whereExpired($q));
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation|FundProvider
     */
    public static function queryActive(Organization $organization): Builder|Relation|FundProvider
    {
        return $organization->fund_providers()
            ->where('state', self::STATE_ACCEPTED)
            ->whereNotIn('id', static::queryArchived($organization)->select('id'));
    }

    /**
     * @param Organization $organization
     * @param bool $withUnsubscribed
     * @return Builder
     */
    public static function queryAvailableFunds(Organization $organization, bool $withUnsubscribed = false): Builder
    {
        if ($withUnsubscribed) {
            $fundProviderIds = $organization->fund_providers()
                ->where('state', '!=', FundProvider::STATE_UNSUBSCRIBED)
                ->pluck('fund_id');
        } else {
            $fundProviderIds = $organization->fund_providers()->pluck('fund_id');
        }

        $query = ImplementationQuery::queryFundsByState(Fund::STATE_ACTIVE, Fund::STATE_PAUSED)
            ->whereNotIn('id', $fundProviderIds)
            ->whereRelation('fund_config', 'allow_provider_sign_up', true);

        FundQuery::whereIsInternalAndConfigured($query);

        return $query;
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation
     */
    public static function queryInvitationsActive(Organization $organization): Builder|Relation
    {
        $expireTime = now()->subMinutes(FundProviderInvitation::VALIDITY_IN_MINUTES);
        $query = $organization->fund_provider_invitations();

        return $query
            ->where('created_at', '>', $expireTime)
            ->where('state', '=', FundProviderInvitation::STATE_PENDING)
            ->whereRelation('fund', 'archived', false);
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation
     */
    public static function queryInvitationsArchived(Organization $organization): Builder|Relation
    {
        return $organization
            ->fund_provider_invitations()
            ->whereNotIn('id', self::queryInvitationsActive($organization)->select('id'));
    }

    /**
     * @param Organization $organization
     * @return Builder|Relation
     */
    public static function queryUnsubscribed(Organization $organization): Builder|Relation
    {
        return $organization->fund_providers()
            ->where('state', self::STATE_UNSUBSCRIBED)
            ->whereNotIn('id', static::queryArchived($organization)->select('id'));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_provider_products_with_trashed(): HasMany
    {
        /** @var HasMany|SoftDeletes $hasMany */
        $hasMany = $this->hasMany(FundProviderProduct::class);

        return $hasMany->withTrashed();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_provider_chats(): HasMany
    {
        return $this->hasMany(FundProviderChat::class);
    }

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
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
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
     * @return \Illuminate\Support\Carbon|null
     */
    public function getLastActivity(): ?Carbon
    {
        return $this->organization->last_employee_session?->last_activity_at;
    }

    /**
     * @return bool
     */
    public function isPending(): bool
    {
        return $this->state === self::STATE_PENDING;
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
    public function isUnsubscribed(): bool
    {
        return $this->state === self::STATE_UNSUBSCRIBED;
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getStateLocaleAttribute(): string
    {
        return trans('states.fund_providers.' . $this->state);
    }

    /**
     * @param array $products
     * @throws ValidationException
     * @return void
     */
    public function validateProductPaymentSources(array $products): void
    {
        if (!$products || $this->fund->allowsExternalPayments()) {
            return;
        }

        $approvals = $this->latestProductApprovals(withTrashed: true)
            ->whereIn('product_id', Arr::pluck($products, 'id'))
            ->get(['product_id', 'payment_source'])
            ->unique('product_id')
            ->keyBy('product_id');

        foreach ($products as $index => $product) {
            /** @var FundProviderProduct $approval */
            $approval = $approvals->get((int) $product['id']);
            $source = $product['payment_source'] ?? $approval?->payment_source->value;

            if ($source === ProductPaymentSource::External->value) {
                throw ValidationException::withMessages([
                    "enable_products.$index.payment_source" => __('validation.external_payment_disabled'),
                ]);
            }
        }
    }

    /**
     * @param array $products
     * @return $this
     */
    public function approveProducts(array $products): self
    {
        $productIds = Arr::pluck($products, 'id');
        $oldProducts = $this->products()->pluck('products.id')->toArray();
        $newProducts = array_diff($productIds, $oldProducts);

        foreach ($products as $product) {
            $this->approveProduct($this->prepareProductApproveData($product));
        }

        foreach (Product::whereIn('products.id', $newProducts)->get() as $product) {
            Event::dispatch(new ProductApproved($product, $this->fund));
        }

        return $this;
    }

    /**
     * @param array $products
     * @return $this
     */
    public function declineProducts(array $products): self
    {
        $attachedProducts = $this->products()->pluck('products.id')->toArray();
        $products = Product::whereIn('id', array_intersect($products, $attachedProducts))->get();

        $this->fund_provider_products()->whereIn('product_id', $products->pluck('id'))->delete();
        $chats = $this->fund_provider_chats()->whereIn('product_id', $products->pluck('id'))->get();

        foreach ($products as $product) {
            Event::dispatch(new ProductRevoked($product, $this->fund));
        }

        foreach ($chats as $chat) {
            $chat->addSystemMessage('Aanbieding afgewezen.', auth()->id());
        }

        return $this;
    }

    /**
     * @return bool
     */
    public function isApproved(): bool
    {
        return FundProviderQuery::whereApprovedForFundsFilter(
            self::query()->where('id', $this->id),
            $this->fund_id,
        )->exists();
    }

    /**
     * @return bool
     */
    public function hasTransactions(): bool
    {
        return FundProviderQuery::whereHasTransactions(
            self::query()->where('id', $this->id),
            $this->fund_id
        )->exists();
    }

    /**
     * @param Product $product
     * @param string $message
     * @param string $identity_address
     * @return FundProviderChatMessage
     */
    public function startChat(
        Product $product,
        string $message,
        string $identity_address
    ): FundProviderChatMessage {
        /** @var FundProviderChat $chat */
        $chat = $this->fund_provider_chats()->create([
            'product_id' => $product->id,
            'identity_address' => $identity_address,
        ]);

        return $chat->addSponsorMessage($message, $identity_address);
    }

    /**
     * @param string $state
     * @param string|null $note
     * @return void
     */
    public function setState(string $state, ?string $note = null): void
    {
        $originalState = $this->state;

        $approvedBefore = $this->isApproved();
        $this->update(compact('state'));
        $approvedAfter = $this->isApproved();

        FundProviderStateUpdated::dispatch($this, compact([
            'originalState', 'approvedBefore', 'approvedAfter', 'note',
        ]));
    }

    /**
     * @param array $productData
     * @return array
     */
    protected function prepareProductApproveData(array $productData): array
    {
        if ($productData['limit_total_unlimited'] ?? false) {
            $productData['limit_total'] = null;
            $productData['limit_total_unlimited'] = 1;
        }

        if ($productData['limit_per_identity_unlimited'] ?? false) {
            $productData['limit_per_identity'] = null;
            $productData['limit_per_identity_unlimited'] = 1;
        }

        $data = [
            ...Arr::only($productData, [
                'id', 'expire_at', 'payment_type', 'payment_source',
                'limit_total_unlimited', 'limit_per_identity_unlimited',
            ]),
            'amount' => !isset($productData['amount']) ? null : currency_format($productData['amount']),
            'limit_total' => is_numeric($productData['limit_total'] ?? null) ? intval($productData['limit_total']) : null,
            'limit_total_unlimited' => isset($productData['limit_total_unlimited']) && $productData['limit_total_unlimited'],
            'limit_per_identity' => is_numeric($productData['limit_per_identity'] ?? null) ? intval($productData['limit_per_identity']) : null,
            'limit_per_identity_unlimited' => isset($productData['limit_per_identity_unlimited']) && $productData['limit_per_identity_unlimited'],
            'allow_scanning' => !isset($productData['allow_scanning']) || $productData['allow_scanning'],
            'price' => Product::findOrFail($productData['id'])->price,
        ];

        foreach ([
            'expire_at', 'allow_scanning', 'limit_total', 'limit_total_unlimited',
            'limit_per_identity', 'limit_per_identity_unlimited',
        ] as $key) {
            if (!array_key_exists($key, $productData)) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /**
     * @param bool $withTrashed
     * @return HasMany<FundProviderProduct, FundProvider>
     */
    protected function latestProductApprovals(bool $withTrashed = false): HasMany
    {
        $approvals = $withTrashed ? $this->fund_provider_products_with_trashed() : $this->fund_provider_products();

        return $approvals->latest()->latest('id');
    }

    /**
     * @param array $data
     * @param bool $withTrashed
     * @return FundProviderProduct
     */
    protected function findOrCreateProductApproval(array $data, bool $withTrashed = false): FundProviderProduct
    {
        /** @var Model|FundProviderProduct $approval */
        $approval = $this->latestProductApprovals($withTrashed)->firstOrCreate([
            'product_id' => $data['id'],
        ], $data);

        return $approval;
    }

    /**
     * @param array $data
     * @return FundProviderProduct
     */
    protected function approveProduct(array $data): FundProviderProduct
    {
        $fundProviderProduct = $this->findOrCreateProductApproval($data, withTrashed: true);

        if ($fundProviderProduct->wasRecentlyCreated) {
            $fundProviderProduct->refresh();
        }

        $data = [
            ...$fundProviderProduct->only([
                'payment_type', 'allow_scanning', 'limit_total', 'limit_total_unlimited',
                'limit_per_identity', 'limit_per_identity_unlimited',
            ]),
            'payment_source' => $fundProviderProduct->payment_source->value,
            'expire_at' => $fundProviderProduct->expire_at?->format('Y-m-d'),
            ...$data,
        ];

        if ($fundProviderProduct->trashed()) {
            $fundProviderProduct->restore();
        }

        $hasChanged =
            (Arr::get($data, 'price') != $fundProviderProduct->price) ||
            (Arr::get($data, 'amount') != $fundProviderProduct->amount) ||
            (Arr::get($data, 'expire_at') !== $fundProviderProduct->expire_at?->format('Y-m-d')) ||
            (Arr::get($data, 'limit_total') != $fundProviderProduct->limit_total) ||
            (Arr::get($data, 'payment_type') !== $fundProviderProduct->payment_type) ||
            (Arr::get($data, 'payment_source') !== $fundProviderProduct->payment_source->value) ||
            (Arr::get($data, 'allow_scanning') != $fundProviderProduct->allow_scanning) ||
            (((bool) Arr::get($data, 'limit_total_unlimited')) != $fundProviderProduct->limit_total_unlimited) ||
            (Arr::get($data, 'limit_per_identity') != $fundProviderProduct->limit_per_identity) ||
            (((bool) Arr::get($data, 'limit_per_identity_unlimited')) != $fundProviderProduct->limit_per_identity_unlimited);

        if ($hasChanged) {
            $fundProviderProduct->delete();
            $fundProviderProduct = $this->findOrCreateProductApproval($data);
        }

        return tap($fundProviderProduct)->update($data);
    }
}
