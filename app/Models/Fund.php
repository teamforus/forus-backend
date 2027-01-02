<?php

namespace App\Models;

use App\Events\Funds\FundArchivedEvent;
use App\Events\Funds\FundUnArchivedEvent;
use App\Mail\Forus\FundStatisticsMail;
use App\Models\Data\BankAccount;
use App\Models\Data\FundVoucherCalculation;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Traits\HasFaq;
use App\Models\Traits\HasTags;
use App\Modules\VoucherPass\Models\VoucherPassType;
use App\Rules\FundRequests\BaseFundRequestRule;
use App\Rules\FundRequests\FundRequestRecordRules;
use App\Scopes\Builders\FundProviderQuery;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\FundRequestQuery;
use App\Scopes\Builders\IdentityQuery;
use App\Scopes\Builders\RecordValidationQuery;
use App\Scopes\Builders\VoucherQuery;
use App\Searches\RecordSearch;
use App\Services\BackofficeApiService\BackofficeApi;
use App\Services\BackofficeApiService\Responses\EligibilityResponse;
use App\Services\BackofficeApiService\Responses\PartnerBsnResponse;
use App\Services\BackofficeApiService\Responses\ResidencyResponse;
use App\Services\BankService\Models\Bank;
use App\Services\EventLogService\Traits\HasDigests;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\Forus\Notification\EmailFrom;
use App\Services\FundRequest\HouseholdFormDefinition;
use App\Services\MediaService\Models\Media;
use App\Services\MediaService\Traits\HasMedia;
use App\Services\TranslationService\Traits\HasOnDemandTranslations;
use App\Traits\HasMarkdownFields;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\CommonMark\Exception\CommonMarkException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * App\Models\Fund.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property string|null $description
 * @property string|null $description_text
 * @property string|null $description_short
 * @property string $description_position
 * @property string|null $how_it_works
 * @property string|null $how_it_works_text
 * @property int|null $parent_id
 * @property string|null $faq_title
 * @property string $request_btn_text
 * @property string|null $external_link_url
 * @property string $external_link_text
 * @property bool $external_page
 * @property string|null $external_page_url
 * @property string|null $type
 * @property bool $external
 * @property string $state
 * @property int $order
 * @property bool $archived
 * @property bool $public
 * @property bool $criteria_editable_after_start
 * @property string|null $notification_amount
 * @property string $external_payment_min_voucher_balance
 * @property \Illuminate\Support\Carbon|null $notified_at
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $default_validator_employee_id
 * @property bool $auto_requests_validation
 * @property-read Collection|\App\Models\FundAmountPreset[] $amount_presets
 * @property-read int|null $amount_presets_count
 * @property-read Collection|\App\Models\FundBackofficeLog[] $backoffice_logs
 * @property-read int|null $backoffice_logs_count
 * @property-read Collection|\App\Models\Voucher[] $budget_vouchers
 * @property-read int|null $budget_vouchers_count
 * @property-read Collection|Fund[] $children
 * @property-read int|null $children_count
 * @property-read Collection|\App\Models\FundCriterion[] $criteria
 * @property-read int|null $criteria_count
 * @property-read Collection|\App\Models\FundCriteriaGroup[] $criteria_groups
 * @property-read int|null $criteria_groups_count
 * @property-read Collection|\App\Models\FundCriteriaStep[] $criteria_steps
 * @property-read int|null $criteria_steps_count
 * @property-read \App\Models\Employee|null $default_validator_employee
 * @property-read Collection|\App\Services\EventLogService\Models\Digest[] $digests
 * @property-read int|null $digests_count
 * @property-read Collection|\App\Models\Employee[] $employees
 * @property-read int|null $employees_count
 * @property-read Collection|\App\Models\Employee[] $employees_validator_managers
 * @property-read int|null $employees_validator_managers_count
 * @property-read Collection|\App\Models\Employee[] $employees_validators
 * @property-read int|null $employees_validators_count
 * @property-read Collection|\App\Models\Faq[] $faq
 * @property-read int|null $faq_count
 * @property-read Collection|\App\Models\Product[] $formula_products
 * @property-read int|null $formula_products_count
 * @property-read \App\Models\FundConfig|null $fund_config
 * @property-read Collection|\App\Models\FundConfigRecord[] $fund_config_records
 * @property-read int|null $fund_config_records_count
 * @property-read \App\Models\FundForm|null $fund_form
 * @property-read Collection|\App\Models\FundFormulaProduct[] $fund_formula_products
 * @property-read int|null $fund_formula_products_count
 * @property-read Collection|\App\Models\FundFormula[] $fund_formulas
 * @property-read int|null $fund_formulas_count
 * @property-read Collection|\App\Models\FundLimitMultiplier[] $fund_limit_multipliers
 * @property-read int|null $fund_limit_multipliers_count
 * @property-read Collection|\App\Models\FundPeriod[] $fund_periods
 * @property-read int|null $fund_periods_count
 * @property-read Collection|\App\Models\FundPhysicalCardType[] $fund_physical_card_types
 * @property-read int|null $fund_physical_card_types_count
 * @property-read Collection|\App\Models\FundProvider[] $fund_providers
 * @property-read int|null $fund_providers_count
 * @property-read Collection|\App\Models\FundRequestRecord[] $fund_request_records
 * @property-read int|null $fund_request_records_count
 * @property-read Collection|\App\Models\FundRequest[] $fund_requests
 * @property-read int|null $fund_requests_count
 * @property-read float $budget_left
 * @property-read float $budget_reserved
 * @property-read float $budget_total
 * @property-read float $budget_used_active_vouchers
 * @property-read float $budget_used
 * @property-read float $budget_validated
 * @property-read string $description_html
 * @property-read string $how_it_works_html
 * @property-read Media|null $logo
 * @property-read Collection|\App\Services\EventLogService\Models\EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read Collection|Media[] $medias
 * @property-read int|null $medias_count
 * @property-read \App\Models\Organization $organization
 * @property-read Fund|null $parent
 * @property-read Collection|\App\Models\Voucher[] $payout_vouchers
 * @property-read int|null $payout_vouchers_count
 * @property-read Collection|\App\Models\PhysicalCardType[] $physical_card_types
 * @property-read int|null $physical_card_types_count
 * @property-read Collection|\App\Models\PrevalidationRequest[] $prevalidation_requests
 * @property-read int|null $prevalidation_requests_count
 * @property-read Collection|\App\Models\Voucher[] $product_vouchers
 * @property-read Collection<int, VoucherPassType> $voucher_pass_types
 * @property-read int|null $product_vouchers_count
 * @property-read Collection|\App\Models\Product[] $products
 * @property-read int|null $products_count
 * @property-read Collection|\App\Models\FundProviderInvitation[] $provider_invitations
 * @property-read int|null $provider_invitations_count
 * @property-read Collection|\App\Models\Organization[] $provider_organizations
 * @property-read int|null $provider_organizations_count
 * @property-read Collection|\App\Models\Organization[] $provider_organizations_approved
 * @property-read int|null $provider_organizations_approved_count
 * @property-read Collection|\App\Models\FundProvider[] $providers
 * @property-read int|null $providers_count
 * @property-read Collection|\App\Models\FundProvider[] $providers_allowed_products
 * @property-read int|null $providers_allowed_products_count
 * @property-read Collection|\App\Models\Tag[] $tags
 * @property-read int|null $tags_count
 * @property-read Collection|\App\Models\Tag[] $tags_provider
 * @property-read int|null $tags_provider_count
 * @property-read Collection|\App\Models\Tag[] $tags_webshop
 * @property-read int|null $tags_webshop_count
 * @property-read Collection|\App\Models\FundTopUpTransaction[] $top_up_transactions
 * @property-read int|null $top_up_transactions_count
 * @property-read Collection|\App\Models\FundTopUp[] $top_ups
 * @property-read int|null $top_ups_count
 * @property-read Collection|\App\Services\TranslationService\Models\TranslationValue[] $translation_values
 * @property-read int|null $translation_values_count
 * @property-read Collection|\App\Models\FundPayoutFormula[] $fund_payout_formulas
 * @property-read int|null $fund_payout_formulas_count
 * @property-read Collection|\App\Models\VoucherTransaction[] $voucher_transactions
 * @property-read int|null $voucher_transactions_count
 * @property-read Collection|\App\Models\Voucher[] $vouchers
 * @property-read int|null $vouchers_count
 * @method static Builder<static>|Fund newModelQuery()
 * @method static Builder<static>|Fund newQuery()
 * @method static Builder<static>|Fund query()
 * @method static Builder<static>|Fund whereArchived($value)
 * @method static Builder<static>|Fund whereAutoRequestsValidation($value)
 * @method static Builder<static>|Fund whereCreatedAt($value)
 * @method static Builder<static>|Fund whereCriteriaEditableAfterStart($value)
 * @method static Builder<static>|Fund whereDefaultValidatorEmployeeId($value)
 * @method static Builder<static>|Fund whereDescription($value)
 * @method static Builder<static>|Fund whereDescriptionPosition($value)
 * @method static Builder<static>|Fund whereDescriptionShort($value)
 * @method static Builder<static>|Fund whereDescriptionText($value)
 * @method static Builder<static>|Fund whereEndDate($value)
 * @method static Builder<static>|Fund whereExternal($value)
 * @method static Builder<static>|Fund whereExternalLinkText($value)
 * @method static Builder<static>|Fund whereExternalLinkUrl($value)
 * @method static Builder<static>|Fund whereExternalPage($value)
 * @method static Builder<static>|Fund whereExternalPageUrl($value)
 * @method static Builder<static>|Fund whereFaqTitle($value)
 * @method static Builder<static>|Fund whereHowItWorks($value)
 * @method static Builder<static>|Fund whereHowItWorksText($value)
 * @method static Builder<static>|Fund whereId($value)
 * @method static Builder<static>|Fund whereName($value)
 * @method static Builder<static>|Fund whereNotificationAmount($value)
 * @method static Builder<static>|Fund whereNotifiedAt($value)
 * @method static Builder<static>|Fund whereOrder($value)
 * @method static Builder<static>|Fund whereOrganizationId($value)
 * @method static Builder<static>|Fund whereParentId($value)
 * @method static Builder<static>|Fund wherePublic($value)
 * @method static Builder<static>|Fund whereRequestBtnText($value)
 * @method static Builder<static>|Fund whereStartDate($value)
 * @method static Builder<static>|Fund whereState($value)
 * @method static Builder<static>|Fund whereType($value)
 * @method static Builder<static>|Fund whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class Fund extends Model
{
    use HasFaq;
    use HasLogs;
    use HasTags;
    use HasMedia;
    use HasDigests;
    use HasMarkdownFields;
    use HasOnDemandTranslations;

    public const string EVENT_CREATED = 'created';
    public const string EVENT_UPDATED = 'updated';
    public const string EVENT_PROVIDER_APPLIED = 'provider_applied';
    public const string EVENT_PROVIDER_REPLIED = 'provider_replied';
    public const string EVENT_PROVIDER_APPROVED_PRODUCTS = 'provider_approved_products';
    public const string EVENT_PROVIDER_APPROVED_BUDGET = 'provider_approved_budget';
    public const string EVENT_PROVIDER_REVOKED_PRODUCTS = 'provider_revoked_products';
    public const string EVENT_PROVIDER_REVOKED_BUDGET = 'provider_revoked_budget';
    public const string EVENT_BALANCE_LOW = 'balance_low';
    public const string EVENT_BALANCE_SUPPLIED = 'balance_supplied';
    public const string EVENT_FUND_STARTED = 'fund_started';
    public const string EVENT_FUND_ENDED = 'fund_ended';
    public const string EVENT_PRODUCT_ADDED = 'fund_product_added';
    public const string EVENT_PRODUCT_APPROVED = 'fund_product_approved';
    public const string EVENT_PRODUCT_REVOKED = 'fund_product_revoked';
    public const string EVENT_FUND_EXPIRING = 'fund_expiring';
    public const string EVENT_ARCHIVED = 'archived';
    public const string EVENT_UNARCHIVED = 'unarchived';
    public const string EVENT_VOUCHERS_EXPORTED = 'vouchers_exported';
    public const string EVENT_SPONSOR_NOTIFICATION_CREATED = 'sponsor_notification_created';
    public const string EVENT_PERIOD_EXTENDED = 'period_extended';

    public const string STATE_ACTIVE = 'active';
    public const string STATE_CLOSED = 'closed';
    public const string STATE_PAUSED = 'paused';
    public const string STATE_WAITING = 'waiting';

    public const array STATES = [
        self::STATE_ACTIVE,
        self::STATE_CLOSED,
        self::STATE_PAUSED,
        self::STATE_WAITING,
    ];

    public const array STATES_PUBLIC = [
        self::STATE_ACTIVE,
        self::STATE_PAUSED,
        self::STATE_CLOSED,
    ];

    public const string DESCRIPTION_POSITION_AFTER = 'after';
    public const string DESCRIPTION_POSITION_BEFORE = 'before';
    public const string DESCRIPTION_POSITION_REPLACE = 'replace';

    public const array DESCRIPTION_POSITIONS = [
        self::DESCRIPTION_POSITION_AFTER,
        self::DESCRIPTION_POSITION_BEFORE,
        self::DESCRIPTION_POSITION_REPLACE,
    ];

    public const string RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS = 'children_same_address_nth';
    public const string RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS = 'partner_same_address_nth';
    public const string RECORD_TYPE_KEY_CHILDREN_12_17_PARTNERS_SAME_ADDRESS_GENDER_FEMALE =
        'children_age_group_12_17_gender_female_partner_female';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'organization_id', 'state', 'name', 'description', 'description_text', 'start_date',
        'end_date', 'notification_amount', 'external_payment_min_voucher_balance',
        'fund_id', 'notified_at', 'public', 'external',
        'default_validator_employee_id', 'auto_requests_validation', 'how_it_works', 'how_it_works_text',
        'criteria_editable_after_start', 'archived', 'description_short',
        'request_btn_text', 'external_link_text', 'external_link_url', 'faq_title',
        'description_position', 'external_page', 'external_page_url', 'pre_check_note',
    ];

    protected $hidden = [
        'fund_config', 'fund_formulas',
    ];

    /**
     * @var array
     */
    protected $attributes = [
        'external_payment_min_voucher_balance' => '0.00',
    ];

    protected $casts = [
        'public' => 'boolean',
        'external' => 'boolean',
        'archived' => 'boolean',
        'end_date' => 'datetime',
        'start_date' => 'datetime',
        'notified_at' => 'datetime',
        'external_page' => 'boolean',
        'auto_requests_validation' => 'boolean',
        'criteria_editable_after_start' => 'boolean',
        'external_payment_min_voucher_balance' => 'decimal:2',
    ];

    /**
     * @return array
     */
    public static function getMarkdownKeys(): array
    {
        return [
            'description',
            'how_it_works',
        ];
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
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     * @noinspection PhpUnused
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'fund_products');
    }

    /**
     * @return BelongsToMany
     */
    public function voucher_pass_types(): BelongsToMany
    {
        return $this->belongsToMany(
            VoucherPassType::class,
            'voucher_pass_type_funds',
            'fund_id',
            'voucher_pass_type_id',
        );
    }

    /**
     * @return BelongsToMany
     * @noinspection PhpUnused
     */
    public function physical_card_types(): BelongsToMany
    {
        return $this->belongsToMany(
            PhysicalCardType::class,
            'fund_physical_card_types',
            'fund_id',
            'physical_card_type_id'
        );
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function fund_physical_card_types(): HasMany
    {
        return $this->hasMany(FundPhysicalCardType::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function criteria_steps(): HasMany
    {
        return $this->hasMany(FundCriteriaStep::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function criteria_groups(): HasMany
    {
        return $this->hasMany(FundCriteriaGroup::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function fund_periods(): HasMany
    {
        return $this->hasMany(FundPeriod::class);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function fund_form(): HasOne
    {
        return $this->hasOne(FundForm::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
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
    public function criteria(): HasMany
    {
        return $this->hasMany(FundCriterion::class);
    }

    /**
     * @return Collection<int, FundCriterion>
     */
    public function awardCriteria(): Collection
    {
        return $this->criteria->loadMissing([
            'record_type.translations', 'record_type.record_type_options.translations',
            'fund_criterion_rules.record_type.record_type_options.translations',
        ]);
    }

    /**
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function logo(): MorphOne
    {
        return $this->morphOne(Media::class, 'mediable')->where([
            'type' => 'fund_logo',
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function budget_vouchers(): HasMany
    {
        return $this
            ->vouchers()
            ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
            ->whereNull('product_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function product_vouchers(): HasMany
    {
        return $this
            ->vouchers()
            ->where('voucher_type', Voucher::VOUCHER_TYPE_VOUCHER)
            ->whereNotNull('product_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function payout_vouchers(): HasMany
    {
        return $this
            ->vouchers()
            ->where('voucher_type', Voucher::VOUCHER_TYPE_PAYOUT);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function voucher_transactions(): HasManyThrough
    {
        return $this->hasManyThrough(VoucherTransaction::class, Voucher::class)
            ->whereIn('target', VoucherTransaction::TARGETS_OUTGOING);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function providers(): HasMany
    {
        return $this->hasMany(FundProvider::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function provider_invitations(): HasMany
    {
        return $this->hasMany(FundProviderInvitation::class, 'from_fund_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function providers_allowed_products(): HasMany
    {
        return $this->hasMany(FundProvider::class)->where([
            'allow_products' => true,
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
     * @return MorphToMany
     * @noinspection PhpUnused
     */
    public function tags_webshop(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->where('scope', 'webshop');
    }

    /**
     * @return MorphToMany
     * @noinspection PhpUnused
     */
    public function tags_provider(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->where('scope', 'provider');
    }

    /**
     * @throws CommonMarkException
     * @return string
     * @noinspection PhpUnused
     */
    public function getHowItWorksHtmlAttribute(): string
    {
        return $this->markdownToHtml('how_it_works');
    }

    /**
     * @return $this
     */
    public function archive(Employee $employee): self
    {
        FundArchivedEvent::dispatch(tap($this)->update([
            'archived' => true,
        ]), $employee);

        return $this;
    }

    /**
     * @return $this
     */
    public function unArchive(Employee $employee): self
    {
        FundUnArchivedEvent::dispatch(tap($this)->update([
            'archived' => false,
        ]), $employee);

        return $this;
    }

    /**
     * @param array $attributes
     * @return void
     */
    public function makeFundConfig(array $attributes = []): void
    {
        if ($this->fund_config()->exists()) {
            return;
        }

        $preApprove = $this->external && $this->organization->pre_approve_external_funds;

        $this->fund_config()->create()->forceFill($preApprove ? [
            'key' => Str::slug($this->name, '_') . '_' . resolve('token_generator')->generate(8),
            'outcome_type' => Arr::get($attributes, 'outcome_type', FundConfig::OUTCOME_TYPE_VOUCHER),
            'is_configured' => 1,
            'implementation_id' => $this->organization->implementations[0]->id ?? null,
        ] : [])->save();

        $this->updateFundsConfig($attributes);
    }

    /**
     * @param array $attributes
     * @return void
     */
    public function updateFundsConfig(array $attributes): void
    {
        $values = Arr::only($attributes, [
            'allow_fund_requests', 'allow_prevalidations', 'allow_direct_requests',
            'email_required', 'contact_info_enabled', 'contact_info_required',
            'contact_info_message_custom', 'contact_info_message_text',
            'auth_2fa_policy', 'auth_2fa_remember_ip',
            'auth_2fa_restrict_emails', 'auth_2fa_restrict_auth_sessions',
            'auth_2fa_restrict_reimbursements', 'hide_meta', 'voucher_amount_visible',
            'allow_custom_amounts', 'allow_custom_amounts_validator',
            'allow_preset_amounts', 'allow_preset_amounts_validator',
            'custom_amount_min', 'custom_amount_max', 'provider_products_required',
            'help_enabled', 'help_title', 'help_block_text', 'help_button_text',
            'help_email', 'help_phone', 'help_website', 'help_chat', 'help_description',
            'help_show_email', 'help_show_phone', 'help_show_website', 'help_show_chat',
            'custom_amount_min', 'custom_amount_max', 'criteria_label_requirement_show',
            'pre_check_excluded', 'pre_check_note', 'allow_provider_sign_up',
            'allow_physical_cards', 'fund_request_physical_card_enable', 'fund_request_physical_card_type_id',
        ]);

        $replaceValues = $this->external ? array_fill_keys([
            'allow_fund_requests', 'allow_prevalidations', 'allow_direct_requests',
        ], false) : [];

        $this->fund_config->forceFill(array_merge($values, $replaceValues))->save();
    }

    /**
     * @param array $presets
     * @return void
     */
    public function syncAmountPresets(array $presets): void
    {
        $this->amount_presets()
            ->whereNotIn('id', array_filter(Arr::pluck($presets, 'id')))
            ->delete();

        foreach ($presets as $preset) {
            $data = Arr::only($preset, ['name', 'amount']);

            $preset['id'] ?? null ?
                $this->amount_presets()->find($preset['id'])->update($data) :
                $this->amount_presets()->create($data);
        }
    }

    /**
     * @param array $tagIds
     * @param string $scope
     * @return void
     */
    public function syncTags(array $tagIds, string $scope = 'webshop'): void
    {
        $query = Tag::query();

        // Target tags of scope
        $query->where(function (Builder $builder) use ($tagIds, $scope) {
            $builder->whereIn('id', $tagIds);
            $builder->whereIn('scope', (array) $scope);
        });

        // Tags to keep from other scopes
        $query->orWhere(function (Builder $builder) use ($scope) {
            $otherScopeTags = $this->tags()->whereNotIn('scope', (array) $scope);
            $builder->whereIn('id', $otherScopeTags->select('tags.id')->getQuery());
        });

        $this->tags_webshop()->sync($query->pluck('id'));
    }

    /**
     * @param array|null $tagIds
     * @param string $scope
     * @return void
     */
    public function syncTagsOptional(?array $tagIds = null, string $scope = 'webshop'): void
    {
        if (!is_null($tagIds)) {
            $this->syncTags($tagIds, $scope);
        }
    }

    /**
     * @param bool|null $withBalance
     * @param bool|null $withEmail
     * @return Builder|Identity
     */
    public function activeIdentityQuery(
        bool $withBalance = false,
        ?bool $withEmail = null
    ): Builder|Identity {
        $builder = Identity::whereHas('vouchers', function (Builder $builder) use ($withBalance) {
            VoucherQuery::whereNotExpiredAndActive($builder->where([
                'fund_id' => $this->id,
            ]));

            if ($withBalance) {
                VoucherQuery::whereHasBalance($builder);
            }
        });

        if ($withEmail === true) {
            $builder->whereHas('primary_email');
        }

        if ($withEmail === false) {
            $builder->whereDoesntHave('primary_email');
        }

        return $builder;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function top_ups(): HasMany
    {
        return $this->hasMany(FundTopUp::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function default_validator_employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'default_validator_employee_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function top_up_transactions(): HasManyThrough
    {
        return $this->hasManyThrough(FundTopUpTransaction::class, FundTopUp::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function fund_requests(): HasMany
    {
        return $this->hasMany(FundRequest::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function fund_request_records(): HasManyThrough
    {
        return $this->hasManyThrough(FundRequestRecord::class, FundRequest::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_providers(): HasMany
    {
        return $this->hasMany(FundProvider::class);
    }

    /**
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->fund_config->is_configured ?? false;
    }

    /**
     * @return bool
     */
    public function usesHouseholdForm(): bool
    {
        return $this->fund_config->allow_fund_request_household_profiles ?? false;
    }

    /**
     * @return bool
     */
    public function blocksOrdinaryApplication(): bool
    {
        return $this->usesHouseholdForm() || HouseholdFormDefinition::containsHouseholdQuestions($this->criteria);
    }

    /**
     * @return bool
     */
    public function checksPartnerBackoffice(): bool
    {
        return $this->isBackofficeApiAvailable() && $this->fund_config->backoffice_check_partner;
    }

    /**
     * @param Product|null $product
     * @return bool
     */
    public function allowsExternalPayments(?Product $product = null): bool
    {
        return
            $product?->defaultPaymentSource() === ProductPaymentSource::External ||
            ($this->fund_config->show_payment_source ?? false);
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetValidatedAttribute(): float
    {
        return 0;
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetTotalAttribute(): float
    {
        return round($this->top_up_transactions->sum('amount'), 2);
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetUsedAttribute(): float
    {
        return round($this->voucher_transactions()
            ->where('voucher_transactions.state', VoucherTransaction::STATE_SUCCESS)
            ->sum('voucher_transactions.amount'), 2);
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetUsedActiveVouchersAttribute(): float
    {
        return round($this->voucher_transactions()
            ->where('vouchers.expire_at', '>', now())
            ->sum('voucher_transactions.amount'), 2);
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetLeftAttribute(): float
    {
        return round($this->budget_total - $this->budget_used, 2);
    }

    /**
     * @return float
     * @noinspection PhpUnused
     */
    public function getBudgetReservedAttribute(): float
    {
        return round($this->budget_vouchers()->sum('amount'), 2);
    }

    /**
     * @param int|null $year
     * @return float
     */
    public function getTransactionCosts(int $year = null): float
    {
        $costs = 0;
        $state = VoucherTransaction::STATE_SUCCESS;
        $targets = VoucherTransaction::TARGETS_OUTGOING;
        $targetCostOld = VoucherTransaction::TRANSACTION_COST_OLD;

        foreach (Bank::get() as $bank) {
            $costs += $this->voucher_transactions()
                ->where('voucher_transactions.amount', '>', 0)
                ->where('voucher_transactions.state', $state)
                ->whereIn('voucher_transactions.target', $targets)
                ->whereRelation('voucher_transaction_bulk.bank_connection', 'bank_id', $bank->id)
                ->whereYear('voucher_transactions.created_at', $year ?: now()->year)
                ->count() * $bank->transaction_cost;
        }

        $costs += $this->voucher_transactions()
            ->where('voucher_transactions.amount', '>', 0)
            ->where('voucher_transactions.state', $state)
            ->whereIn('voucher_transactions.target', $targets)
            ->whereDoesntHave('voucher_transaction_bulk')
            ->whereYear('voucher_transactions.created_at', $year ?: now()->year)
            ->count() * $targetCostOld;

        return $costs;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     * @noinspection PhpUnused
     */
    public function provider_organizations_approved(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'fund_providers')->where([
            'state' => FundProvider::STATE_ACCEPTED,
        ])->where(static function (Builder $builder) {
            $builder->where('allow_budget', true);
            $builder->orWhere('allow_products', true);
            $builder->orWhere('allow_some_products', true);
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     * @noinspection PhpUnused
     */
    public function provider_organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'fund_providers');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function employees(): HasManyThrough
    {
        return $this->hasManyThrough(
            Employee::class,
            Organization::class,
            'id',
            'organization_id',
            'organization_id',
            'id'
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function employees_validators(): HasManyThrough
    {
        return $this->hasManyThrough(
            Employee::class,
            Organization::class,
            'id',
            'organization_id',
            'organization_id',
            'id'
        )->whereHas('roles.permissions', static function (Builder $builder) {
            $builder->where('key', Permission::VALIDATE_RECORDS);
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     * @noinspection PhpUnused
     */
    public function employees_validator_managers(): HasManyThrough
    {
        return $this->hasManyThrough(
            Employee::class,
            Organization::class,
            'id',
            'organization_id',
            'organization_id',
            'id'
        )->whereHas('roles.permissions', static function (Builder $builder) {
            $builder->where('key', Permission::MANAGE_VALIDATORS);
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     * @noinspection PhpUnused
     */
    public function fund_config(): HasOne
    {
        return $this->hasOne(FundConfig::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function fund_config_records(): HasMany
    {
        return $this->hasMany(FundConfigRecord::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_formulas(): HasMany
    {
        return $this->hasMany(FundFormula::class)->orderBy('id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_payout_formulas(): HasMany
    {
        return $this->hasMany(FundPayoutFormula::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function amount_presets(): HasMany
    {
        return $this->hasMany(FundAmountPreset::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_limit_multipliers(): HasMany
    {
        return $this->hasMany(FundLimitMultiplier::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function fund_formula_products(): HasMany
    {
        return $this->hasMany(FundFormulaProduct::class)->orderBy('id');
    }

    /**
     * @return BelongsToMany
     * @noinspection PhpUnused
     */
    public function formula_products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'fund_formula_products');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function prevalidation_requests(): HasMany
    {
        return $this->hasMany(PrevalidationRequest::class);
    }

    /**
     * @param Identity|null $identity
     * @param Voucher|null $voucher
     * @param bool $fresh
     * @return float|null
     */
    public function voucherPayoutAmountForIdentity(?Identity $identity, ?Voucher $voucher = null, bool $fresh = true): ?float
    {
        $formulas = $fresh ? $this->fund_payout_formulas()->get() : $this->fund_payout_formulas;

        if ($formulas->isEmpty()) {
            return null;
        }

        return $formulas->map(function (FundPayoutFormula $formula) use ($identity, $voucher) {
            switch ($formula->type) {
                case FundPayoutFormula::TYPE_FIXED:
                    return (float) $formula->amount;
                case FundPayoutFormula::TYPE_MULTIPLY:
                    if (!$formula->record_type_key) {
                        return 0.0;
                    }

                    $value = $this->getRecordValueForPayout($identity, $voucher, $formula->record_type_key);

                    if (!is_numeric($value)) {
                        return 0.0;
                    }

                    $amount = (float) $formula->amount * (float) $value;
                    $maxAmount = $formula->getMaxAmount();

                    if ($maxAmount <= 0) {
                        return 0.0;
                    }

                    return min($amount, $maxAmount);
                default:
                    return 0.0;
            }
        })->sum();
    }

    /**
     * @param Identity|null $identity
     * @param Voucher|null $voucher
     * @return float|null
     */
    public function voucherPayoutAmountForIdentityCached(?Identity $identity, ?Voucher $voucher = null): ?float
    {
        return $this->voucherPayoutAmountForIdentity($identity, $voucher, false);
    }

    /**
     * @param Identity|null $identity
     * @param Voucher|null $voucher
     * @param string $record_type_key
     * @return string|null
     */
    public function getRecordValueForPayout(?Identity $identity, ?Voucher $voucher, string $record_type_key): ?string
    {
        $value = null;

        if ($this->fund_config?->allow_voucher_records) {
            $voucher->loadMissing('voucher_records.record_type');

            $value = $voucher->voucher_records
                ->first(fn (VoucherRecord $record) => $record->record_type->key === $record_type_key)
                ?->value;
        }

        return !is_numeric($value) && $identity
            ? $this->getTrustedRecordOfType($identity, $record_type_key)?->value
            : $value;
    }

    /**
     * @param Identity $identity
     * @param string[] $recordTypes
     * @return array<string, string|null>
     */
    public function getTrustedRecordOfTypes(Identity $identity, array $recordTypes): array
    {
        return $this->trustedRecordValues([$identity], $recordTypes)[0];
    }

    /**
     * @param Identity $identity
     * @param string $record_type
     * @return Model|Record|null
     */
    public function getTrustedRecordOfType(Identity $identity, string $record_type): Record|Model|null
    {
        $search = new RecordSearch(['type' => $record_type], $identity->records()->getQuery());

        return RecordValidationQuery::trustedRecords(
            $search->query(),
            $this,
            $this->getTrustedDays($record_type),
            $this->validatorEmployees(),
            CarbonImmutable::now(),
        )->first();
    }

    /**
     * Keep the original keys so the caller can match trusted records to each person.
     * A null identity has no stored records.
     *
     * @param array<int|string, Identity|null> $identities
     * @param string[] $recordTypes
     * @param Employee|null $validator
     * @param array<int|string, array<string, FundRequestRecord>> $proposed
     * @return array<int|string, array<string, string|null>>
     */
    public function trustedRecordValues(
        array $identities,
        array $recordTypes,
        ?Employee $validator = null,
        array $proposed = [],
    ): array {
        $empty = array_fill_keys($recordTypes, null);
        $values = array_fill_keys(array_keys($identities), $empty);

        if (!$identities || !$recordTypes) {
            return $values;
        }

        $addresses = collect($identities)->filter()->pluck('address')->unique()->all();
        $validators = $this->validatorEmployees();
        $now = CarbonImmutable::now()->startOfSecond();
        $startDate = $this->fund_config?->record_validity_start_date;

        $canValidate = $validator && $validator->organization_id === $this->organization_id &&
            in_array($validator->identity_address, $validators, true) && (!$startDate || $now->gte($startDate));

        $keys = array_keys($empty);
        $groups = $addresses ? collect($keys)->groupBy(fn (string $key) => $this->getTrustedDays($key)) : [];
        $latest = [];

        foreach ($groups as $days => $group) {
            $records = Record::query()
                ->join('record_types', 'record_types.id', '=', 'records.record_type_id')
                ->whereIn('records.identity_address', $addresses)
                ->whereIn('record_types.key', $group)
                ->select([
                    'records.id', 'records.identity_address', 'records.value', 'records.deleted_at',
                    'record_types.key as record_key',
                ]);

            $query = RecordValidationQuery::trustedRecords($records, $this, $days, $validators, $now);

            foreach ($query->toBase()->cursor() as $record) {
                $latest[$record->identity_address][$record->record_key] ??= $record;
            }
        }

        $timestamp = $now->toDateTimeString();

        foreach ($identities as $person => $identity) {
            foreach ($keys as $key) {
                $record = $latest[$identity?->address][$key] ?? null;
                $answer = $proposed[$person][$key]->value ?? null;

                // If the timestamps match, the new record takes precedence because it has a higher ID.
                $useAnswer = $canValidate && filled($answer) && (!$record || $record->validated_at <= $timestamp);
                $values[$person][$key] = $useAnswer ? $answer : $record?->value;
            }
        }

        return $values;
    }

    /**
     * @param string $recordType
     * @return int|null
     */
    public function getTrustedDays(string $recordType): ?int
    {
        /** @var FundConfigRecord $typeConfig */
        $typeConfig = $this->fund_config_records->where('record_type', $recordType)->first();
        $typeConfigValue = $typeConfig->record_validity_days ?? null;
        $fundConfigValue = $this->fund_config->record_validity_days ?? null;

        if ($typeConfigValue === 0) {
            return $typeConfigValue;
        }

        if ($typeConfigValue === null && $fundConfigValue === 0) {
            return $fundConfigValue;
        }

        return ($typeConfigValue ?: false) ?:
            ($fundConfigValue ?: false) ?:
                ((int) config('forus.funds.record_validity_days')) ?: null;
    }

    /**
     * @param ?Identity $identity
     * @param array|null $records
     * @param CarbonImmutable|null $referenceDate
     * @return float
     */
    public function amountForIdentity(
        ?Identity $identity,
        array $records = null,
        ?CarbonImmutable $referenceDate = null,
    ): float {
        $values = $records ?? $this->formulaTrustedRecordValues($identity);

        return $this->amountForRecordValues($values, $referenceDate);
    }

    /**
     * @param array<string, mixed> $values
     * @param CarbonImmutable|null $referenceDate
     * @return float
     */
    public function amountForRecordValues(array $values, ?CarbonImmutable $referenceDate = null): float
    {
        $referenceDate ??= $this->effectiveReferenceDate();

        return $this->amountForMatches(
            $values,
            $this->matchingBudgetFormulas($values, $referenceDate),
            $this->matchingProductFormulas($values, $referenceDate),
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param CarbonImmutable $referenceDate
     * @throws ValidationException
     * @return FundVoucherCalculation
     */
    public function calculateHouseholdVouchers(array $values, CarbonImmutable $referenceDate): FundVoucherCalculation
    {
        $budget = $this->matchingBudgetFormulas($values, $referenceDate);
        $products = $this->matchingProductFormulas($values, $referenceDate);

        FundFormulaProduct::validateQuantities($products, $values);

        $multipleVouchers = [];
        $separateAmount = 0;

        foreach ($budget->where('type', FundFormula::TYPE_MULTIPLY_VOUCHERS) as $formula) {
            $quantity = $formula->multipleVoucherCount($values);
            $separateAmount += $formula->amount * $quantity;

            $multipleVouchers[] = [
                'amount' => $formula->amount,
                'quantity' => $quantity,
            ];
        }

        $amount = $budget->isEmpty() ? null : $this->amountForMatches($values, $budget, $products);

        if ($amount === 0.0 && $separateAmount > 0) {
            $amount = null;
        }

        $productVouchers = [];

        foreach ($products as $formula) {
            $productVouchers[] = [
                'product_id' => $formula->product_id,
                'amount' => (float) $formula->price ?: (float) $formula->product->price,
                'quantity' => $formula->quantityForValues($values),
                'expire_at' => $formula->voucherExpireAt($this->end_date, null)->toImmutable(),
            ];
        }

        return new FundVoucherCalculation(
            fundId: $this->id,
            hasBudgetFormulas: $budget->isNotEmpty(),
            amount: $amount,
            limitMultiplier: $this->limitMultiplierForValues($this->fund_limit_multipliers, $values),
            expireAt: $this->end_date->toImmutable(),
            multipleVouchers: $multipleVouchers,
            products: $productVouchers,
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param CarbonImmutable|null $referenceDate
     * @return Collection<int, FundFormula>
     */
    public function matchingBudgetFormulas(array $values, ?CarbonImmutable $referenceDate = null): Collection
    {
        $referenceDate ??= $this->effectiveReferenceDate();

        return $this->fund_formulas->filter(function (FundFormula $formula) use ($values, $referenceDate) {
            return $formula->matchesConditions($values, $referenceDate);
        })->values();
    }

    /**
     * @param array<string, mixed> $values
     * @param CarbonImmutable|null $referenceDate
     * @return Collection<int, FundFormulaProduct>
     */
    public function matchingProductFormulas(array $values, ?CarbonImmutable $referenceDate = null): Collection
    {
        $referenceDate ??= $this->effectiveReferenceDate();

        return $this->fund_formula_products
            ->filter(function (FundFormulaProduct $formula) use ($values, $referenceDate) {
                return $formula->matchesConditions($values, $referenceDate);
            })
            ->values();
    }

    /**
     * @param Identity|null $identity
     * @return array<string, mixed>
     */
    public function formulaTrustedRecordValues(?Identity $identity): array
    {
        return $identity ? $this->getTrustedRecordOfTypes($identity, $this->formulaRecordKeys()) : [];
    }

    /**
     * @return array<string>
     */
    public function formulaRecordKeys(): array
    {
        return $this->fund_formulas->toBase()
            ->concat($this->fund_formula_products)
            ->flatMap(fn (FundFormula|FundFormulaProduct $formula) => [
                ...$formula->conditionRecordKeys(),
                $formula instanceof FundFormula ? $formula->record_type_key : $formula->record_type_key_multiplier,
            ])
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param Identity|null $identity
     * @param CarbonImmutable|null $referenceDate
     * @return float
     */
    public function amountFundFormulaMultipleVouchers(
        ?Identity $identity,
        ?CarbonImmutable $referenceDate = null,
    ): float {
        $formulas = $this->fund_formulas->where('type', FundFormula::TYPE_MULTIPLY_VOUCHERS);

        if ($formulas->isEmpty()) {
            return 0;
        }

        $referenceDate ??= $this->effectiveReferenceDate();
        $values = $this->formulaTrustedRecordValues($identity);

        return $formulas->sum(fn (FundFormula $formula) => $formula->amount * $this->getFormulaMultipleVouchersCount(
            $formula,
            $identity,
            $values,
            $referenceDate,
        ));
    }

    /**
     * @param Identity|null $identity
     * @param array $voucherFields
     * @param Carbon|null $expireAt
     * @param CarbonImmutable|null $referenceDate
     * @return array
     */
    public function makeFundFormulaMultipleVouchers(
        ?Identity $identity,
        array $voucherFields = [],
        Carbon $expireAt = null,
        ?CarbonImmutable $referenceDate = null,
    ): array {
        $formulas = $this->fund_formulas->where('type', FundFormula::TYPE_MULTIPLY_VOUCHERS);

        if ($formulas->isEmpty()) {
            return [];
        }

        $referenceDate ??= $this->effectiveReferenceDate();
        $values = $this->formulaTrustedRecordValues($identity);

        return $formulas
            ->map(function (FundFormula $formula) use ($identity, $voucherFields, $expireAt, $values, $referenceDate) {
                $voucherCount = $this->getFormulaMultipleVouchersCount($formula, $identity, $values, $referenceDate);
                $vouchers = [];

                for ($i = 0; $i < $voucherCount; $i++) {
                    $vouchers[] = $this->makeVoucher(
                        identity: $identity,
                        voucherFields: $voucherFields,
                        amount: $formula->amount,
                        expireAt: $expireAt,
                        limitMultiplier: 1,
                        isMainVoucher: false,
                    );
                }

                return array_filter($vouchers);
            })
            ->collapse()
            ->all();
    }

    /**
     * @param ?Identity $identity
     * @param array|null $records
     * @return int
     */
    public function multiplierForIdentity(?Identity $identity, array $records = null): int
    {
        /** @var FundLimitMultiplier[]|Collection $multipliers */
        $multipliers = $this->fund_limit_multipliers()->get();

        if ((!$identity?->exists() && !$records) || ($multipliers->count() === 0)) {
            return 1;
        }

        // Treat a zero multiplier as one to match the existing precheck calculation.
        $values = $records
            ? array_map(static fn ($value) => $value ?: 1, $records)
            : $this->getTrustedRecordOfTypes($identity, $multipliers->pluck('record_type_key')->all());

        return $this->limitMultiplierForValues($multipliers, $values);
    }

    /**
     * @return mixed|null
     */
    public function amountFixedByFormula(): mixed
    {
        if (!$fundFormula = $this->fund_formulas) {
            return null;
        }

        if ($fundFormula->filter(static function (FundFormula $formula) {
            return $formula->type !== FundFormula::TYPE_FIXED || $formula->conditions->isNotEmpty();
        })->count()) {
            return null;
        }

        return $fundFormula->sum('amount');
    }

    /**
     * @param bool $withOptional
     * @param array $values
     * @param bool $exceptPrefillKeys
     * @param CarbonImmutable|null $referenceDate
     * @return array
     */
    public function requiredPrevalidationKeys(
        bool $withOptional,
        array $values,
        bool $exceptPrefillKeys = false,
        ?CarbonImmutable $referenceDate = null,
    ): array {
        $referenceDate ??= $this->effectiveReferenceDate();

        $criteriaKeys = $withOptional ?
            $this->criteria
                ?->pluck('record_type_key')
                ?->toArray() ?? [] :
            $this->criteria
                ?->filter(function (FundCriterion $criterion) use ($values, $referenceDate) {
                    return !$criterion->optional &&
                        !$criterion->isExcludedByRules($values, referenceDate: $referenceDate);
                })
                ?->pluck('record_type_key')
                ?->toArray() ?? [];

        $formulaKeys = $this->matchingBudgetFormulas($values, $referenceDate)
            ->whereIn('type', [FundFormula::TYPE_MULTIPLY, FundFormula::TYPE_MULTIPLY_VOUCHERS])
            ->pluck('record_type_key')->all();

        $list = array_filter([
            $this->fund_config?->csv_primary_key,
            ...$criteriaKeys,
            ...$formulaKeys,
        ]);

        if ($exceptPrefillKeys) {
            // except criteria that must be prefilled
            // except children_age_groups record type keys
            // except custom record type keys like "partner living same address" and "children same address"
            $prefillRecordTypeKeys = $this->criteria
                ?->filter(fn (FundCriterion $criterion) => $criterion->fill_type === FundCriterion::FILL_TYPE_PREFILL)
                ?->pluck('record_type_key')
                ?->toArray() ?? [];

            $prefillRecordTypeKeys = [
                ...$prefillRecordTypeKeys,
                ...Arr::pluck(
                    Config::get("forus.children_age_groups.groups.{$this->fund_config->key}", []),
                    'record_type_key'
                ),
                static::RECORD_TYPE_KEY_CHILDREN_SAME_ADDRESS,
                static::RECORD_TYPE_KEY_PARTNERS_SAME_ADDRESS,
            ];

            $list = array_filter($list, fn ($item) => !in_array($item, $prefillRecordTypeKeys));
        }

        return array_values(array_unique($list));
    }

    /**
     * @return array
     */
    public function requiredPrevalidationKeysByGroups(): array
    {
        return $this->criteria
            ?->filter(fn (FundCriterion $criterion) => $criterion->group?->required)
            ?->pluck('record_type_key')
            ?->toArray() ?? [];
    }

    /**
     * Change fund state.
     *
     * @param string $state
     * @return $this
     */
    public function changeState(string $state): self
    {
        if (in_array($state, self::STATES)) {
            $this->update(compact('state'));
        }

        return $this;
    }

    /**
     * Send funds user count statistic to email.
     * @param string $email
     * @return void
     */
    public static function sendUserStatisticsReport(string $email): void
    {
        $funds = Fund::query()
            ->whereRelation('fund_config', 'is_configured', true)
            ->whereIn('state', [self::STATE_ACTIVE, self::STATE_PAUSED])
            ->where('external', false)
            ->get();

        foreach ($funds as $fund) {
            $organization = $fund->organization;
            $sponsorCount = $organization->employees->count();

            $providersQuery = FundProvider::query();
            $providersQuery = FundProviderQuery::whereApprovedForFundsFilter($providersQuery, $fund->id);

            $providerCount = $providersQuery->get()->map(function (FundProvider $fundProvider) {
                return $fundProvider->organization->employees->count();
            })->sum();

            if ($fund->state === self::STATE_ACTIVE) {
                $requesterCount = $fund->vouchers()->whereNull('parent_id')->count();
            } else {
                $requesterCount = 0;
            }

            resolve('forus.services.notification')->sendSystemMail($email, new FundStatisticsMail([
                'fund_name' => $fund->name,
                'sponsor_name' => $organization->name,
                'sponsor_count' => $sponsorCount,
                'provider_count' => $providerCount,
                'request_count' => $requesterCount,
                'total_count' => $sponsorCount + $providerCount + $requesterCount,
            ], $fund->getEmailFrom()));
        }
    }

    /**
     * @param Identity|null $identity
     * @param array $voucherFields
     * @param string|FundAmountPreset|null $amount
     * @param Carbon|null $expireAt
     * @param int|null $limitMultiplier
     * @param bool $dispatchCreated
     * @param bool $isMainVoucher
     * @param CarbonImmutable|null $referenceDate
     * @throws Throwable
     * @return Voucher|null
     */
    public function makeVoucher(
        ?Identity $identity = null,
        array $voucherFields = [],
        string|FundAmountPreset $amount = null,
        Carbon $expireAt = null,
        ?int $limitMultiplier = null,
        bool $dispatchCreated = true,
        bool $isMainVoucher = true,
        ?CarbonImmutable $referenceDate = null,
    ): ?Voucher {
        $presetModel = $amount instanceof FundAmountPreset ? $amount : null;

        if ($amount === null) {
            $referenceDate ??= $this->effectiveReferenceDate();
            $values = $this->formulaTrustedRecordValues($identity);

            $budget = $this->matchingBudgetFormulas($values, $referenceDate);

            if ($budget->isEmpty()) {
                return null;
            }

            $products = $this->matchingProductFormulas($values, $referenceDate);
            $amount = (string) $this->amountForMatches($values, $budget, $products);
        }

        $amount = $presetModel ? $presetModel->amount : $amount;

        // if amount is zero and identity gets additional vouchers by "multiply_vouchers" formulas - only they are created
        if (
            $isMainVoucher &&
            ($voucherFields['voucher_type'] ?? null) !== Voucher::VOUCHER_TYPE_PAYOUT &&
            (float) $amount === 0.0 &&
            $this->fund_formulas->contains('type', FundFormula::TYPE_MULTIPLY_VOUCHERS) &&
            $this->amountFundFormulaMultipleVouchers($identity, $referenceDate) > 0
        ) {
            return null;
        }

        $voucher = Voucher::createWithAddresses($this->voucherAttributes($identity, [
            'amount' => $amount,
            'expire_at' => $expireAt ?: $this->end_date,
            'limit_multiplier' => $limitMultiplier ?: $this->multiplierForIdentity($identity),
            'fund_amount_preset_id' => $presetModel?->id,
            ...$voucherFields,
        ]));

        if ($dispatchCreated) {
            $voucher->dispatchCreated();
        }

        return $voucher;
    }

    /**
     * Issue the calculated vouchers for one household member within the approval transaction.
     *
     * @param Identity $identity
     * @param FundVoucherCalculation $calculation
     * @param FundRequestMember $member
     * @param Employee $employee
     * @param int|null $fundRequestId
     * @throws Throwable
     * @return void
     */
    public function makeHouseholdVouchers(
        Identity $identity,
        FundVoucherCalculation $calculation,
        FundRequestMember $member,
        Employee $employee,
        ?int $fundRequestId,
    ): void {
        if (!$identity->exists || $calculation->fundId !== $this->id) {
            throw new LogicException('Voucher issuance requires a saved identity and a calculation for this fund.');
        }

        $budgets = $calculation->multipleVouchers;

        if ($calculation->amount !== null) {
            array_unshift($budgets, [
                'amount' => (string) $calculation->amount,
                'quantity' => 1,
                'limit_multiplier' => $calculation->limitMultiplier,
            ]);
        }

        foreach ($budgets as $budget) {
            for ($i = 0; $i < $budget['quantity']; $i++) {
                $attributes = $this->voucherAttributes($identity, [
                    'amount' => $budget['amount'],
                    'expire_at' => $calculation->expireAt,
                    'limit_multiplier' => $budget['limit_multiplier'] ?? 1,
                    'fund_request_id' => $fundRequestId,
                ]);

                Voucher::createWithAddressesInTransaction($attributes, $member, $employee)->dispatchCreated();
            }
        }

        foreach ($calculation->products as $product) {
            for ($i = 0; $i < $product['quantity']; $i++) {
                $attributes = $this->voucherAttributes($identity, [
                    'amount' => $product['amount'],
                    'expire_at' => $product['expire_at'],
                    'product_id' => $product['product_id'],
                    'fund_request_id' => $fundRequestId,
                ]);

                Voucher::createWithAddressesInTransaction($attributes, $member, $employee)
                    ->dispatchCreated(notifyRequesterReserved: false, notifyProviderReserved: false);
            }
        }
    }

    /**
     * @param Identity|null $identity
     * @param FundAmountPreset|string|null $amount
     * @param Employee $employee
     * @param BankAccount $bankAccount
     * @param array $voucherFields
     * @param array $transactionFields
     * @param CarbonImmutable|null $referenceDate
     * @throws Throwable
     * @return VoucherTransaction|null
     */
    public function makePayout(
        Identity|null $identity,
        FundAmountPreset|string|null $amount,
        Employee $employee,
        BankAccount $bankAccount,
        array $voucherFields = [],
        array $transactionFields = [],
        ?CarbonImmutable $referenceDate = null,
    ): ?VoucherTransaction {
        $voucher = $this->makeVoucher(
            identity: $identity,
            voucherFields: [
                'voucher_type' => Voucher::VOUCHER_TYPE_PAYOUT,
                'employee_id' => $employee->id,
                ...$voucherFields,
            ],
            amount: $amount,
            referenceDate: $referenceDate,
        );

        return $voucher?->makeTransactionBySponsor($employee, [
            'amount' => $voucher->amount,
            'target' => VoucherTransaction::TARGET_PAYOUT,
            'target_iban' => $bankAccount->getIban(),
            'target_name' => $bankAccount->getName(),
            'employee_id' => $employee->id,
            'transfer_at' => now()->addDay(),
            ...$transactionFields,
        ]);
    }

    /**
     * @param ?Identity $identity
     * @param array $voucherFields
     * @param Carbon|null $expireAt
     * @param CarbonImmutable|null $referenceDate
     * @throws Throwable
     * @return Voucher[]
     */
    public function makeFundFormulaProductVouchers(
        ?Identity $identity = null,
        array $voucherFields = [],
        Carbon $expireAt = null,
        ?CarbonImmutable $referenceDate = null,
    ): array {
        $vouchers = [];
        $fundEndDate = $this->end_date;
        $values = $this->formulaTrustedRecordValues($identity);

        foreach ($this->matchingProductFormulas($values, $referenceDate) as $formulaProduct) {
            $voucherExpireAt = $formulaProduct->voucherExpireAt($fundEndDate, $expireAt);
            $multiplier = $formulaProduct->getIdentityMultiplier($identity, $values);

            $vouchers = array_merge(
                $vouchers,
                array_map(
                    fn () => $this->makeProductVoucher(
                        identity: $identity,
                        voucherFields: $voucherFields,
                        productId: $formulaProduct->product->id,
                        expireAt: $voucherExpireAt,
                        price: $formulaProduct->price,
                        dispatchCreated: false
                    )->dispatchCreated(
                        notifyRequesterReserved: false,
                        notifyProviderReserved: false,
                    ),
                    array_fill(0, $multiplier, null),
                )
            );
        }

        return $vouchers;
    }

    /**
     * @param Identity|null $identity
     * @param array $voucherFields
     * @param int|null $productId
     * @param Carbon|null $expireAt
     * @param float|null $price
     * @param bool $dispatchCreated
     * @throws Throwable
     * @return Voucher
     */
    public function makeProductVoucher(
        ?Identity $identity = null,
        array $voucherFields = [],
        int $productId = null,
        Carbon $expireAt = null,
        float $price = null,
        bool $dispatchCreated = true,
    ): Voucher {
        $voucher = Voucher::createWithAddresses($this->voucherAttributes($identity, [
            'amount' => $price ?: Product::findOrFail($productId)->price,
            'expire_at' => $expireAt ?: $this->end_date,
            'product_id' => $productId,
            ...$voucherFields,
        ]));

        if ($dispatchCreated) {
            $voucher->dispatchCreated(notifyRequesterReserved: false);
        }

        return $voucher;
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
    public function isActive(): bool
    {
        return ($this->state === static::STATE_ACTIVE) && !$this->isExpired();
    }

    /**
     * @return bool
     */
    public function canCreateVouchersFromProfiles(): bool
    {
        return FundQuery::whereVoucherCreationFromProfilesFilter(self::query()->whereKey($this->id))->exists();
    }

    /**
     * @return bool
     */
    public function isClosed(): bool
    {
        return $this->state === static::STATE_CLOSED;
    }

    /**
     * @return bool
     */
    public function isExpired(): bool
    {
        return $this->end_date->clone()->endOfDay()->isPast();
    }

    /**
     * @return bool
     */
    public function isWaiting(): bool
    {
        return $this->state === static::STATE_WAITING;
    }

    /**
     * @return bool
     */
    public function isPaused(): bool
    {
        return $this->state === static::STATE_PAUSED;
    }

    /**
     * @return array
     */
    public function validatorEmployees(): array
    {
        return $this->employees_validators()->pluck('employees.identity_address')->toArray();
    }

    /**
     * @param Identity $identity
     * @param array $records
     * @param string|null $contactInformation
     * @param array|null $iConnectPrefills
     * @param bool $isHousehold
     * @throws RuntimeException
     * @return FundRequest
     */
    public function makeFundRequest(
        Identity $identity,
        array $records,
        ?string $contactInformation = null,
        ?array $iConnectPrefills = null,
        bool $isHousehold = false,
    ): FundRequest {
        /** @var FundRequest $fundRequest */
        $fundRequest = $this->fund_requests()->make([
            'identity_id' => $identity->id,
            'expire_at' => $this->end_date,
            ...($this->fund_config->contact_info_enabled ? [
                'contact_information' => $contactInformation,
            ] : []),
        ]);

        $fundRequest->is_household = $isHousehold;

        if (!$fundRequest->save()) {
            throw new RuntimeException('Could not save the fund request.');
        }

        $criteria = $this->criteria->keyBy('id');

        foreach ($records as $record) {
            $criterion = $criteria->get((int) $record['fund_criterion_id']);
            $value = $record['value'] ?? ($isHousehold ? '' : null);

            if (!$isHousehold && $criterion->optional && ($value === '' || $value === null)) {
                continue;
            }

            /** @var FundRequestRecord $requestRecord */
            $requestRecord = $fundRequest->records()->create([
                'fund_criterion_id' => $criterion->id,
                'value' => $value,
                'record_type_key' => $criterion->record_type_key,
                'source' => $criterion->fill_type === $criterion::FILL_TYPE_PREFILL
                    ? FundRequestRecord::SOURCE_BRP
                    : FundRequestRecord::SOURCE_FORM,
            ]);

            if (!$requestRecord->exists) {
                throw new RuntimeException('Could not save the fund request answer.');
            }

            if ($files = $record['files'] ?? []) {
                $requestRecord->appendFilesByUid($files);

                if (
                    $isHousehold &&
                    $requestRecord->files()->whereIn('uid', $files)->count() !== count($files)
                ) {
                    throw new RuntimeException('Could not attach all files to the fund request answer.');
                }
            }
        }

        if ($iConnectPrefills) {
            $data = [
                ...Arr::get($iConnectPrefills, 'person', []),
                ...Arr::get($iConnectPrefills, 'partner', []),
                ...Arr::collapse(Arr::get($iConnectPrefills, 'children', [])),
                ...Arr::get($iConnectPrefills, 'children_groups_counts', []),
            ];

            // Criteria use the validated answers above or the trusted values that allowed their omission.
            $criteriaByKey = $this->criteria->keyBy('record_type_key');

            foreach ($data as $item) {
                if ($criteriaByKey->has($item['record_type_key'])) {
                    continue;
                }

                $fundRequest->records()->firstOrCreate([
                    'record_type_key' => $item['record_type_key'],
                    'value' => Arr::get($item, 'value') ?? '',
                    'source' => FundRequestRecord::SOURCE_BRP,
                ]);
            }

            $fundRequest->storeMissedFields(
                FundRequestMissedRecord::TYPE_INFO,
                Arr::get($iConnectPrefills, 'missed_fields.info', []),
            );

            $fundRequest->storeMissedFields(
                FundRequestMissedRecord::TYPE_WARNING,
                Arr::get($iConnectPrefills, 'missed_fields.warning', []),
            );
        }

        return $fundRequest;
    }

    /**
     * @param array $criteria
     * @throws Throwable
     * @return $this
     */
    public function syncCriteria(array $criteria): self
    {
        $this->loadMissing('fund_config');

        return DB::transaction(function () use ($criteria): self {
            HouseholdFormDefinition::prepareCriteriaUpdate($this, $criteria);

            if ($this->criteriaIsEditable()) {
                $this->criteria()->whereNotIn('id', array_filter(Arr::pluck($criteria, 'id')))->delete();
            }

            foreach ($criteria as $criterion) {
                $this->syncCriterion($criterion);
            }

            if ($this->usesHouseholdForm()) {
                HouseholdFormDefinition::forFund($this->unsetRelation('criteria'));
            }

            return $this;
        });
    }

    /**
     * @param Identity $identity
     * @param FundCriterion $criterion
     * @param CarbonImmutable|null $referenceDate
     * @return bool
     */
    public function checkFundCriteria(
        Identity $identity,
        FundCriterion $criterion,
        ?CarbonImmutable $referenceDate = null,
    ): bool {
        $referenceDate ??= $this->effectiveReferenceDate();
        $values = $this->getTrustedRecordOfTypes($identity, $criterion->recordKeys());

        return $criterion->isSatisfiedBy($values, $referenceDate);
    }

    /**
     * @return CarbonImmutable
     */
    public function effectiveReferenceDate(): CarbonImmutable
    {
        return $this->fund_config?->reference_date?->toImmutable() ?? CarbonImmutable::today();
    }

    /**
     * @param Profile $profile
     * @param CarbonImmutable $referenceDate
     * @return bool
     */
    public function checkProfileCriteria(Profile $profile, CarbonImmutable $referenceDate): bool
    {
        $values = $profile->getCurrentRecordsForVoucherAward()->mapWithKeys(function (ProfileRecord $record) {
            return [$record->record_type->key => filled($record->value) ? $record->value : null];
        })->all();

        $criteria = $this->criteria->loadMissing('fund_criterion_rules')->reject(
            fn (FundCriterion $criterion) => $criterion->isExcludedByRules($values, referenceDate: $referenceDate),
        );

        foreach ($criteria as $criterion) {
            $value = $values[$criterion->record_type_key] ?? null;

            if (BaseFundRequestRule::validateRecordValue($criterion, $value, referenceDate: $referenceDate)->fails()) {
                return false;
            }
        }

        foreach ($this->criteria_groups->where('required', true) as $group) {
            $groupCriteria = $criteria->where('fund_criteria_group_id', $group->id);

            if (
                $groupCriteria->isNotEmpty() &&
                !$groupCriteria->contains(
                    fn (FundCriterion $criterion) => filled($values[$criterion->record_type_key] ?? null),
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array $items
     * @throws Throwable
     * @return $this
     */
    public function updateFormulaProducts(array $items): self
    {
        return DB::transaction(function () use ($items) {
            $products = array_map(function (array $item) {
                $attributes = [
                    'product_id' => Arr::get($item, 'product_id'),
                    'record_type_key_multiplier' => Arr::get($item, 'record_type_key_multiplier'),
                ];

                if ($id = Arr::get($item, 'id')) {
                    $formula = $this->fund_formula_products()->findOrFail($id);
                    $formula->update($attributes);

                    return $formula->id;
                }

                return $this->fund_formula_products()->create($attributes)->id;
            }, $items);

            $this->fund_formula_products()
                ->whereNotIn('id', $products)
                ->whereDoesntHave('conditions')
                ->delete();

            return $this;
        });
    }

    /**
     * @param string $uri
     * @return string|null
     */
    public function urlWebshop(string $uri = '/'): string|null
    {
        return $this->fund_config?->implementation?->urlWebshop($uri);
    }

    /**
     * @param string $uri
     * @return string|null
     */
    public function urlSponsorDashboard(string $uri = '/'): string|null
    {
        return $this->fund_config?->implementation?->urlSponsorDashboard($uri);
    }

    /**
     * @param string $uri
     * @return string|null
     */
    public function urlProviderDashboard(string $uri = '/'): string|null
    {
        return $this->fund_config?->implementation?->urlProviderDashboard($uri);
    }

    /**
     * @param string $uri
     * @return string|null
     */
    public function urlValidatorDashboard(string $uri = '/'): string|null
    {
        return $this->fund_config?->implementation?->urlValidatorDashboard($uri);
    }

    /**
     * @return Implementation
     */
    public function getImplementation(): Implementation
    {
        return $this->fund_config->implementation ?? Implementation::general();
    }

    /**
     * @return \App\Models\FundTopUp
     * @noinspection PhpUnused
     */
    public function getOrCreateTopUp(): FundTopUp
    {
        /** @var FundTopUp $topUp */
        if ($this->top_ups()->count() > 0) {
            $topUp = $this->top_ups()->first();
        } else {
            $topUp = $this->top_ups()->create([
                'code' => FundTopUp::generateCode(),
            ]);
        }

        return $topUp;
    }

    /**
     * @return bool
     */
    public function criteriaIsEditable(): bool
    {
        return ($this->state === self::STATE_WAITING) || (
            ($this->state === self::STATE_ACTIVE) && $this->criteria_editable_after_start
        );
    }

    /**
     * @return EmailFrom
     */
    public function getEmailFrom(): EmailFrom
    {
        return $this->fund_config?->implementation->getEmailFrom() ??
            EmailFrom::createDefault();
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function isTakenByPartner(Identity $identity): bool
    {
        return $this->isTakenByPartnerVoucher($identity) || $this->isTakenByPartnerPendingFundRequest($identity);
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function isTakenByPartnerVoucher(Identity $identity): bool
    {
        $builder = Identity::query()
            ->whereHas('vouchers', fn (Builder $q) => VoucherQuery::whereNotExpired($q->where('fund_id', $this->id)));

        return IdentityQuery::whereHasPartnerBsnRecord($builder, $identity, $this)->exists();
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function isTakenByPartnerPendingFundRequest(Identity $identity): bool
    {
        $partnerIds = Identity::query()
            ->where(function (Builder $builder) use ($identity) {
                $builder->where(function (Builder $builder) use ($identity) {
                    IdentityQuery::whereHasPartnerBsnRecord($builder, $identity, $this);
                });

                $builder->orWhere(function (Builder $builder) use ($identity) {
                    IdentityQuery::whereHasPendingFundRequestPartnerBsnRecord($builder, $identity, $this);
                });
            })
            ->pluck('id')
            ->all();

        return count($partnerIds) > 0 && $this->fund_requests()->where(function (Builder $builder) use ($partnerIds) {
            FundRequestQuery::wherePendingOrApprovedAndVoucherIsActive($builder, $partnerIds);
        })->exists();
    }

    /**
     * @return bool
     */
    public function isAutoValidatingRequests(): bool
    {
        return $this->auto_requests_validation && $this->default_validator_employee !== null;
    }

    /**
     * @return float
     */
    public function getMaxAmountPerVoucher(): float
    {
        return min(
            $this->fund_config->limit_generator_amount,
            $this->fund_config->limit_voucher_total_amount,
            $this->fund_config->generator_ignore_fund_budget ? 1_000_000 : $this->budget_left,
        );
    }

    /**
     * @return float
     */
    public function getMaxAmountSumVouchers(): float
    {
        return $this->fund_config->generator_ignore_fund_budget ? 1_000_000 : $this->budget_left;
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function identityHasActiveVoucher(Identity $identity): bool
    {
        return $this->unexpiredVouchersQuery()->where('identity_id', $identity->id)->exists();
    }

    /**
     * @return Builder<Voucher>
     */
    public function unexpiredVouchersQuery(): Builder
    {
        $builder = VoucherQuery::whereNotExpired($this->vouchers()->getQuery());

        if (DB::transactionLevel() > 0) {
            $builder->lockForUpdate();
        }

        return $builder;
    }

    /**
     * @param Identity $identity
     * @throws Throwable
     * @return ResidencyResponse|PartnerBsnResponse|EligibilityResponse|null
     */
    public function checkBackofficeIfAvailable(
        Identity $identity,
    ): EligibilityResponse|ResidencyResponse|PartnerBsnResponse|null {
        // Skip the backoffice check because it could issue a voucher before household approval.
        if ($this->blocksOrdinaryApplication()) {
            return null;
        }

        return $identity->transactionWithFundAwardLock(function (
            Identity $identity,
        ): EligibilityResponse|ResidencyResponse|PartnerBsnResponse|null {
            if (!$identity->canReceiveVouchers()) {
                return null;
            }

            $bsn = $identity->bsn;
            $alreadyHasActiveVoucher = $this->identityHasActiveVoucher($identity);

            if ($bsn && !$alreadyHasActiveVoucher && $this->isBackofficeApiAvailable()) {
                // check for residency
                $backofficeApi = $this->getBackofficeApi();
                $residencyResponse = $backofficeApi->residencyCheck($bsn);

                if (!$residencyResponse->getLog()->success() || !$residencyResponse->isResident()) {
                    return $residencyResponse;
                }

                // check if taken by partner
                if ($this->fund_config->backoffice_check_partner) {
                    $partnerBsnResponse = $backofficeApi->partnerBsn($bsn);
                    $partner = Identity::findByBsn($partnerBsnResponse->getBsn() ?: null);

                    if (!$partnerBsnResponse->getLog()->success() ||
                        ($partner && $this->identityHasActiveVoucher($partner)) ||
                        $this->isTakenByPartner($identity)) {
                        return $partnerBsnResponse;
                    }
                }

                // check again for active vouchers
                $response = $backofficeApi->eligibilityCheck($bsn, $residencyResponse->getLog()->response_id);

                if ($response->isEligible() && !$this->identityHasActiveVoucher($identity)) {
                    $extraFields = ['fund_backoffice_log_id' => $response->getLog()->id];
                    $referenceDate = $this->load('fund_config')->effectiveReferenceDate();

                    $voucher = $this->makeVoucher(
                        identity: $identity,
                        voucherFields: $extraFields,
                        referenceDate: $referenceDate,
                    );

                    $this->makeFundFormulaMultipleVouchers(
                        identity: $identity,
                        voucherFields: $extraFields,
                        referenceDate: $referenceDate,
                    );

                    $this->makeFundFormulaProductVouchers($identity, $extraFields, referenceDate: $referenceDate);

                    $response->getLog()->update([
                        'voucher_id' => $voucher?->id,
                    ]);
                }

                return $response;
            }

            return null;
        });
    }

    /**
     * @param ResidencyResponse|PartnerBsnResponse|EligibilityResponse|null $response
     * @return array|null
     */
    public function backofficeResponseToData(
        ResidencyResponse|PartnerBsnResponse|EligibilityResponse|null $response
    ): ?array {
        // backoffice not available
        if ($response === null) {
            return null;
        }

        // backoffice not responding
        if (!$response->getLog()->success()) {
            return $this->backofficeError('no_response', $this->fund_config->backoffice_fallback);
        }

        // not resident
        if ($response instanceof ResidencyResponse && !$response->isResident()) {
            return $this->backofficeError('not_resident');
        }

        // is partner bsn
        if ($response instanceof PartnerBsnResponse) {
            return $this->backofficeError('taken_by_partner');
        }

        // not eligible
        if ($response instanceof EligibilityResponse && !$response->isEligible()) {
            if ($this->fund_config->shouldRedirectOnIneligibility()) {
                return [
                    'backoffice_redirect' => $this->fund_config->backoffice_ineligible_redirect_url,
                ];
            }

            // should show error
            return $this->backofficeError('not_eligible', true);
        }

        return null;
    }

    /**
     * @param bool $skipEnabledCheck
     * @return ?BackofficeApi
     */
    public function getBackofficeApi(bool $skipEnabledCheck = false): ?BackofficeApi
    {
        if ($this->isBackofficeApiAvailable($skipEnabledCheck)) {
            return new BackofficeApi($this);
        }

        return null;
    }

    /**
     * @param bool $skipEnabledCheck
     * @return bool
     */
    public function isBackofficeApiAvailable(bool $skipEnabledCheck = false): bool
    {
        return
            $this->organization->bsn_enabled &&
            $this->organization->backoffice_available &&
            ($this->fund_config?->backoffice_enabled || $skipEnabledCheck);
    }

    /**
     * @param string $default
     * @return string
     * @noinspection PhpUnused
     */
    public function communicationType(string $default = 'formal'): string
    {
        if ($this->fund_config && $this->fund_config->implementation) {
            return $this->fund_config->implementation->communicationType();
        }

        return $default;
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function identityRequireBsnConfirmation(Identity $identity): bool
    {
        $record = $identity->record_bsn;
        $recordTime = $record?->created_at?->diffInSeconds(now());

        if ($this->fund_config && $this->fund_config->bsn_confirmation_api_time === null) {
            return false;
        }

        return empty($record) || $recordTime > $this->fund_config?->bsn_confirmation_api_time;
    }

    /**
     * @return bool
     */
    public function generatorDirectPaymentsAllowed(): bool
    {
        return
            $this->fund_config?->allow_direct_payments &&
            $this->fund_config?->allow_generator_direct_payments;
    }

    /**
     * @return ?string
     */
    public function getResolvingError(): ?string
    {
        if ($this->fund_config->isPayoutOutcome()) {
            if (!$this->fund_config->iban_record_key || !$this->fund_config->iban_name_record_key) {
                return 'invalid_iban_record_keys';
            }

            if ($this->organization->fund_request_resolve_policy ===
                Organization::FUND_REQUEST_POLICY_MANUAL) {
                return 'invalid_fund_request_manual_policy';
            }
        }

        return null;
    }

    /**
     * @param bool $excluded
     * @param string $note
     * @return void
     */
    public function updatePreCheckExclusion(bool $excluded, string $note): void
    {
        $this->updateFundsConfig([
            'pre_check_note' => $note,
            'pre_check_excluded' => $excluded,
        ]);
    }

    /**
     * @return void
     */
    public function removePreCheckExclusion(): void
    {
        $this->updateFundsConfig([
            'pre_check_note' => null,
            'pre_check_excluded' => false,
        ]);
    }

    /**
     * @param string $error
     * @param array $data
     * @return void
     */
    public function logError(string $error, array $data = []): void
    {
        Log::channel('funds')->error(json_pretty([
            'error' => "[$error]",
            'fund_id' => $this->id,
            ...$data,
        ]));
    }

    /**
     * @param SupportCollection $records
     * @return array
     */
    public function getRecordGroups(SupportCollection $records): array
    {
        $groups = RecordGroup::getCachedList()
            ->filter(function (RecordGroup $group) {
                return
                    // global scope
                    (!$group->organization_id && !$group->fund_id) ||
                    // organization scope
                    ($group->organization_id === $this->organization_id && !$group->fund_id) ||
                    // organization and fund scope
                    ($group->organization_id === $this->organization_id && $group->fund_id === $this->id);
            })
            ->values();

        $groupsPriority = $groups
            ->sortBy(fn (RecordGroup $group) => $group->fund_id ? 0 : ($group->organization_id ? 1 : 2))
            ->values();

        $groupRecordTypes = $groupsPriority
            ->mapWithKeys(fn (RecordGroup $group) => [
                $group->id => $group->record_group_record_types->pluck('record_type_key')->values()->toArray(),
            ])
            ->toArray();

        $recordIdsByGroup = $groupsPriority
            ->pluck('id')
            ->mapWithKeys(fn (int $groupId) => [$groupId => []])
            ->toArray();

        $ungroupedRecordIds = [];

        foreach ($records as $record) {
            $assigned = false;

            foreach ($groupsPriority as $group) {
                if (in_array($record->record_type_key, $groupRecordTypes[$group->id] ?? [], true)) {
                    $recordIdsByGroup[$group->id][] = $record->id;
                    $assigned = true;
                    break;
                }
            }

            if (!$assigned) {
                $ungroupedRecordIds[] = $record->id;
            }
        }

        $recordGroups = $groups
            ->map(fn (RecordGroup $group) => [
                ...$group->only([
                    'id', 'title', 'organization_id', 'fund_id', 'order',
                ]),
                'record_ids' => $recordIdsByGroup[$group->id] ?? [],
            ])
            ->filter(fn (array $group) => count($group['record_ids']) > 0)
            ->values()
            ->toArray();

        if (!empty($ungroupedRecordIds)) {
            $recordGroups[] = [
                'id' => 0,
                'title' => 'Overige gegevens',
                'organization_id' => null,
                'fund_id' => null,
                'order' => 999,
                'record_ids' => $ungroupedRecordIds,
            ];
        }

        return $recordGroups;
    }

    /**
     * @param array $data
     * @return bool
     */
    public function recordsIsValidByCriteria(array $data): bool
    {
        $this->criteria->loadMissing('fund_criterion_rules');

        $referenceDate = $this->effectiveReferenceDate();
        $criteriaByKey = $this->criteria->pluck('id', 'record_type_key')->toArray();

        // get optional criteria to prefill them for validation
        $optionalCriteria = array_fill_keys(
            $this->criteria
                ->filter(fn (FundCriterion $criterion) =>
                    !$criterion->isExcludedByRules($data, referenceDate: $referenceDate))
                ->where('optional', true)
                ->pluck('record_type_key')
                ->toArray(),
            null
        );

        $data = [
            ...$optionalCriteria,
            ...$data,
        ];

        $records = array_values(array_filter(array_map(function ($value, $record_type_key) use ($criteriaByKey) {
            return Arr::has($criteriaByKey, $record_type_key) ? [
                'value' => $value,
                'fund_criterion_id' => Arr::get($criteriaByKey, $record_type_key),
            ] : null;
        }, $data, array_keys($data))));

        $rules = new FundRequestRecordRules($this, $records, $referenceDate);

        return Validator::make([
            'records' => $records,
            'criteria_groups' => $this->criteria_groups->pluck('id', 'id')->all(),
        ], $rules->forStandalone())->passes();
    }

    /**
     * @param array $fundPrefills
     * @return array|null
     */
    public static function preparePrefillRecords(array $fundPrefills): ?array
    {
        return Arr::mapWithKeys([
            ...Arr::get($fundPrefills, 'person', []),
            ...Arr::get($fundPrefills, 'partner', []),
            ...Arr::collapse(Arr::get($fundPrefills, 'children', [])),
            ...Arr::get($fundPrefills, 'children_groups_counts', []),
        ], fn (array $item) => [$item['record_type_key'] => $item['value']]);
    }

    /**
     * @param FundFormula $formula
     * @param Identity|null $identity
     * @param array|null $records
     * @param CarbonImmutable|null $referenceDate
     * @return int
     */
    public function getFormulaMultipleVouchersCount(
        FundFormula $formula,
        ?Identity $identity,
        ?array $records = null,
        ?CarbonImmutable $referenceDate = null,
    ): int {
        $values = $records ?? $this->formulaTrustedRecordValues($identity);

        if (!$formula->matchesConditions($values, $referenceDate ?? $this->effectiveReferenceDate())) {
            return 0;
        }

        return $formula->multipleVoucherCount($values);
    }

    /**
     * Update existing or create new fund criterion.
     *
     * @param array $criterion
     */
    protected function syncCriterion(array $criterion): void
    {
        $fundCriterion = $this->criteria()->find($criterion['id'] ?? null);

        if (!$fundCriterion && !$this->criteriaIsEditable()) {
            return;
        }

        /** @var FundCriterion|null $db_criteria */
        $data_criterion = Arr::only($criterion, $this->criteriaIsEditable() ? [
            'record_type_key', 'operator', 'value', 'compare_as_completed_years', 'show_attachment',
            'description', 'title', 'optional', 'min', 'max', 'label',
            'extra_description',
        ] : ['show_attachment', 'description', 'title', 'extra_description']);

        if ($this->criteriaIsEditable()) {
            $data_criterion['value'] = $data_criterion['value'] ?? '';
            $data_criterion['operator'] = Arr::get($data_criterion, 'operator', '') ?: '';

            $completedYears = $data_criterion['compare_as_completed_years'] ?? null;

            if ($completedYears !== null &&
                (bool) $completedYears !== (bool) $fundCriterion?->compare_as_completed_years) {
                $data_criterion += ['min' => null, 'max' => null];
            }
        }

        if ($fundCriterion) {
            $fundCriterion->update($data_criterion);
        } else {
            $this->criteria()->create($data_criterion);
        }
    }

    /**
     * @param string $error_key
     * @param bool $fallback
     * @return array
     */
    protected function backofficeError(string $error_key, bool $fallback = false): array
    {
        return [
            'backoffice_error' => 1,
            'backoffice_error_key' => $error_key,
            'backoffice_fallback' => $fallback ? 1 : 0,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param Collection<int, FundFormula> $budget
     * @param Collection<int, FundFormulaProduct> $products
     * @return float
     */
    private function amountForMatches(array $values, Collection $budget, Collection $products): float
    {
        $budgetAmount = $budget->sum(fn (FundFormula $formula) => $formula->calculateAmount($values));

        return $budgetAmount + $products->sum('price');
    }

    /**
     * @param Collection<int, FundLimitMultiplier> $multipliers
     * @param array<string, mixed> $values
     * @return int
     */
    private function limitMultiplierForValues(Collection $multipliers, array $values): int
    {
        if ($multipliers->isEmpty()) {
            return 1;
        }

        return $multipliers->sum(function (FundLimitMultiplier $multiplier) use ($values) {
            return (int) ($values[$multiplier->record_type_key] ?? 1) * $multiplier->multiplier;
        });
    }

    /**
     * @param Identity|null $identity
     * @param array $fields
     * @return array
     */
    private function voucherAttributes(?Identity $identity, array $fields): array
    {
        return [
            'number' => Voucher::makeUniqueNumber(),
            'identity_id' => $identity?->id,
            'fund_id' => $this->id,
            'returnable' => false,
            ...$fields,
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnusedPrivateMethodInspection
     */
    private function providers_declined_products(): HasMany
    {
        return $this->hasMany(FundProvider::class)->where([
            'allow_products' => false,
        ]);
    }
}
