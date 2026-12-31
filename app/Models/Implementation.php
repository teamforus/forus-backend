<?php

namespace App\Models;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\AnnouncementResource;
use App\Http\Resources\ImplementationPageResource;
use App\Http\Resources\MediaResource;
use App\Models\Enums\PassReservationProfileMode;
use App\Models\Enums\WebshopWalletMode;
use App\Models\Traits\ValidatesValues;
use App\Modules\DCP\Models\DCPConnection;
use App\Modules\DecisionTree\Models\DecisionTree;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\ImplementationQuery;
use App\Scopes\Builders\VoucherQuery;
use App\Searches\AnnouncementSearch;
use App\Services\DigIdService\Models\DigIdSession;
use App\Services\DigIdService\TvsService;
use App\Services\FileService\FileUploadConfigService;
use App\Services\Forus\Notification\EmailFrom;
use App\Services\IdentityProviderService\Services\IdentityProviderAccessService;
use App\Services\MediaService\MediaImageConfig;
use App\Services\MediaService\MediaImagePreset;
use App\Services\MediaService\MediaPreset;
use App\Services\MediaService\MediaService;
use App\Services\MediaService\Models\Media;
use App\Services\MediaService\Traits\HasMedia;
use App\Services\TranslationService\Traits\HasOnDemandTranslations;
use App\Traits\HasMarkdownFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * App\Models\Implementation.
 *
 * @property int $id
 * @property int|null $organization_id
 * @property string $key
 * @property string $name
 * @property string|null $title
 * @property string|null $description
 * @property string $description_alignment
 * @property string|null $page_title_suffix
 * @property int|null $root_product_category_id
 * @property int|null $voucher_payout_informational_product_id
 * @property bool $overlay_enabled
 * @property string $overlay_type
 * @property int $overlay_opacity
 * @property string $banner_color
 * @property string $banner_background
 * @property bool $banner_background_mobile
 * @property bool $banner_button
 * @property string $banner_button_url
 * @property string $banner_button_text
 * @property string $banner_button_target
 * @property string $banner_button_type
 * @property string $banner_position
 * @property bool $banner_wide
 * @property bool $banner_collapse
 * @property string $url_webshop
 * @property string $url_sponsor
 * @property string $url_provider
 * @property string $url_validator
 * @property string $url_app
 * @property float|null $lon
 * @property float|null $lat
 * @property bool $informal_communication
 * @property string|null $email_from_address
 * @property string|null $email_from_name
 * @property string|null $email_color
 * @property string|null $email_signature
 * @property bool $show_home_map
 * @property bool $show_home_products
 * @property bool $show_providers_map
 * @property bool $show_provider_map
 * @property bool $show_office_map
 * @property WebshopWalletMode $webshop_wallet_mode
 * @property WebshopWalletMode $webshop_reservation_mode
 * @property PassReservationProfileMode $pass_reservation_profile_mode
 * @property bool $webshop_fund_filter_in_wallet
 * @property bool $start_with_decision_tree
 * @property bool $show_voucher_map
 * @property bool $show_product_map
 * @property bool $show_fund_image_list
 * @property bool $show_fund_partners_page
 * @property bool $show_privacy_checkbox
 * @property bool $show_terms_checkbox
 * @property bool $allow_per_fund_notification_templates
 * @property bool $digid_enabled
 * @property bool $digid_required
 * @property bool $digid_sign_up_allowed
 * @property string $digid_connection_type
 * @property array<array-key, mixed>|null $digid_saml_context
 * @property string $digid_env
 * @property string|null $digid_app_id
 * @property string|null $digid_shared_secret
 * @property string|null $digid_a_select_server
 * @property string|null $digid_forus_api_url
 * @property string|null $digid_trusted_cert
 * @property string|null $digid_cgi_tls_key
 * @property string|null $digid_cgi_tls_cert
 * @property string|null $digid_tvs_idp_cert
 * @property string|null $digid_tvs_idp_cert_data
 * @property string|null $digid_tvs_sp_cert
 * @property string|null $digid_tvs_sp_private_key
 * @property bool $pre_check_enabled
 * @property string $pre_check_title
 * @property string $pre_check_banner_title
 * @property string $pre_check_description
 * @property string $pre_check_banner_description
 * @property string|null $pre_check_banner_label
 * @property string $pre_check_banner_state
 * @property string $products_default_sorting
 * @property array<array-key, mixed>|null $custom_mailer_config
 * @property string $auth_page_title
 * @property string $auth_page_login_title
 * @property bool $auth_page_login_email
 * @property bool $auth_page_login_digid
 * @property bool $auth_page_login_qr
 * @property bool $auth_page_info_enabled
 * @property string|null $auth_page_info_title
 * @property string|null $auth_page_info_description
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read EloquentCollection|\App\Models\Announcement[] $announcements_webshop
 * @property-read int|null $announcements_webshop_count
 * @property-read Media|null $banner
 * @property-read Media|null $email_logo
 * @property-read EloquentCollection|\App\Models\FundConfig[] $fund_configs
 * @property-read int|null $fund_configs_count
 * @property-read EloquentCollection|\App\Models\Fund[] $funds
 * @property-read int|null $funds_count
 * @property-read string $auth_page_info_description_html
 * @property-read string $description_html
 * @property-read EloquentCollection|\App\Models\ImplementationLanguage[] $implementation_languages
 * @property-read int|null $implementation_languages_count
 * @property-read EloquentCollection|\App\Models\Language[] $languages
 * @property-read int|null $languages_count
 * @property-read EloquentCollection|\App\Models\NotificationTemplate[] $mail_templates
 * @property-read int|null $mail_templates_count
 * @property-read EloquentCollection|Media[] $medias
 * @property-read int|null $medias_count
 * @property-read \App\Models\Organization|null $organization
 * @property-read \App\Models\ImplementationPage|null $page_accessibility
 * @property-read \App\Models\ImplementationPage|null $page_explanation
 * @property-read \App\Models\ImplementationPage|null $page_privacy
 * @property-read \App\Models\ImplementationPage|null $page_provider
 * @property-read \App\Models\ImplementationPage|null $page_terms_and_conditions
 * @property-read EloquentCollection|\App\Models\ImplementationPage[] $pages
 * @property-read int|null $pages_count
 * @property-read EloquentCollection|\App\Models\ImplementationPage[] $pages_public
 * @property-read int|null $pages_public_count
 * @property-read Media|null $pre_check_banner
 * @property-read EloquentCollection|\App\Models\PreCheck[] $pre_checks
 * @property-read int|null $pre_checks_count
 * @property-read EloquentCollection|\App\Models\PreCheckRecord[] $pre_checks_records
 * @property-read int|null $pre_checks_records_count
 * @property-read EloquentCollection|\App\Models\ImplementationSocialMedia[] $social_medias
 * @property-read int|null $social_medias_count
 * @property-read EloquentCollection|\App\Services\TranslationService\Models\TranslationValue[] $translation_values
 * @property-read int|null $translation_values_count
 * @method static Builder<static>|Implementation newModelQuery()
 * @method static Builder<static>|Implementation newQuery()
 * @method static Builder<static>|Implementation query()
 * @method static Builder<static>|Implementation whereAllowPerFundNotificationTemplates($value)
 * @method static Builder<static>|Implementation whereAuthPageInfoDescription($value)
 * @method static Builder<static>|Implementation whereAuthPageInfoEnabled($value)
 * @method static Builder<static>|Implementation whereAuthPageInfoTitle($value)
 * @method static Builder<static>|Implementation whereAuthPageLoginDigid($value)
 * @method static Builder<static>|Implementation whereAuthPageLoginEmail($value)
 * @method static Builder<static>|Implementation whereAuthPageLoginQr($value)
 * @method static Builder<static>|Implementation whereAuthPageLoginTitle($value)
 * @method static Builder<static>|Implementation whereAuthPageTitle($value)
 * @method static Builder<static>|Implementation whereBannerBackground($value)
 * @method static Builder<static>|Implementation whereBannerBackgroundMobile($value)
 * @method static Builder<static>|Implementation whereBannerButton($value)
 * @method static Builder<static>|Implementation whereBannerButtonTarget($value)
 * @method static Builder<static>|Implementation whereBannerButtonText($value)
 * @method static Builder<static>|Implementation whereBannerButtonType($value)
 * @method static Builder<static>|Implementation whereBannerButtonUrl($value)
 * @method static Builder<static>|Implementation whereBannerCollapse($value)
 * @method static Builder<static>|Implementation whereBannerColor($value)
 * @method static Builder<static>|Implementation whereBannerPosition($value)
 * @method static Builder<static>|Implementation whereBannerWide($value)
 * @method static Builder<static>|Implementation whereCreatedAt($value)
 * @method static Builder<static>|Implementation whereDescription($value)
 * @method static Builder<static>|Implementation whereDescriptionAlignment($value)
 * @method static Builder<static>|Implementation whereDigidASelectServer($value)
 * @method static Builder<static>|Implementation whereDigidAppId($value)
 * @method static Builder<static>|Implementation whereDigidCgiTlsCert($value)
 * @method static Builder<static>|Implementation whereDigidCgiTlsKey($value)
 * @method static Builder<static>|Implementation whereDigidConnectionType($value)
 * @method static Builder<static>|Implementation whereDigidEnabled($value)
 * @method static Builder<static>|Implementation whereDigidEnv($value)
 * @method static Builder<static>|Implementation whereDigidForusApiUrl($value)
 * @method static Builder<static>|Implementation whereDigidRequired($value)
 * @method static Builder<static>|Implementation whereDigidSamlContext($value)
 * @method static Builder<static>|Implementation whereDigidSharedSecret($value)
 * @method static Builder<static>|Implementation whereDigidSignUpAllowed($value)
 * @method static Builder<static>|Implementation whereDigidTrustedCert($value)
 * @method static Builder<static>|Implementation whereDigidTvsIdpCert($value)
 * @method static Builder<static>|Implementation whereDigidTvsIdpCertData($value)
 * @method static Builder<static>|Implementation whereDigidTvsSpCert($value)
 * @method static Builder<static>|Implementation whereDigidTvsSpPrivateKey($value)
 * @method static Builder<static>|Implementation whereEmailColor($value)
 * @method static Builder<static>|Implementation whereEmailFromAddress($value)
 * @method static Builder<static>|Implementation whereEmailFromName($value)
 * @method static Builder<static>|Implementation whereEmailSignature($value)
 * @method static Builder<static>|Implementation whereId($value)
 * @method static Builder<static>|Implementation whereInformalCommunication($value)
 * @method static Builder<static>|Implementation whereKey($value)
 * @method static Builder<static>|Implementation whereLat($value)
 * @method static Builder<static>|Implementation whereLon($value)
 * @method static Builder<static>|Implementation whereCustomMailerConfig($value)
 * @method static Builder<static>|Implementation whereName($value)
 * @method static Builder<static>|Implementation whereOrganizationId($value)
 * @method static Builder<static>|Implementation whereOverlayEnabled($value)
 * @method static Builder<static>|Implementation whereOverlayOpacity($value)
 * @method static Builder<static>|Implementation whereOverlayType($value)
 * @method static Builder<static>|Implementation wherePageTitleSuffix($value)
 * @method static Builder<static>|Implementation wherePreCheckBannerDescription($value)
 * @method static Builder<static>|Implementation wherePreCheckBannerLabel($value)
 * @method static Builder<static>|Implementation wherePreCheckBannerState($value)
 * @method static Builder<static>|Implementation wherePreCheckBannerTitle($value)
 * @method static Builder<static>|Implementation wherePreCheckDescription($value)
 * @method static Builder<static>|Implementation wherePreCheckEnabled($value)
 * @method static Builder<static>|Implementation wherePreCheckTitle($value)
 * @method static Builder<static>|Implementation whereProductsDefaultSorting($value)
 * @method static Builder<static>|Implementation whereRootProductCategoryId($value)
 * @method static Builder<static>|Implementation whereShowFundImageList($value)
 * @method static Builder<static>|Implementation whereShowFundPartnersPage($value)
 * @method static Builder<static>|Implementation whereShowHomeMap($value)
 * @method static Builder<static>|Implementation whereShowHomeProducts($value)
 * @method static Builder<static>|Implementation whereShowOfficeMap($value)
 * @method static Builder<static>|Implementation whereShowPrivacyCheckbox($value)
 * @method static Builder<static>|Implementation whereShowProductMap($value)
 * @method static Builder<static>|Implementation whereShowProviderMap($value)
 * @method static Builder<static>|Implementation whereShowProvidersMap($value)
 * @method static Builder<static>|Implementation whereShowTermsCheckbox($value)
 * @method static Builder<static>|Implementation whereShowVoucherMap($value)
 * @method static Builder<static>|Implementation whereTitle($value)
 * @method static Builder<static>|Implementation whereUpdatedAt($value)
 * @method static Builder<static>|Implementation whereUrlApp($value)
 * @method static Builder<static>|Implementation whereUrlProvider($value)
 * @method static Builder<static>|Implementation whereUrlSponsor($value)
 * @method static Builder<static>|Implementation whereUrlValidator($value)
 * @method static Builder<static>|Implementation whereUrlWebshop($value)
 * @method static Builder<static>|Implementation whereVoucherPayoutInformationalProductId($value)
 * @property bool $entra_login_enabled
 * @method static Builder<static>|Implementation whereEntraLoginEnabled($value)
 * @mixin \Eloquent
 */
class Implementation extends Model
{
    use HasMedia;
    use HasMarkdownFields;
    use ValidatesValues;
    use HasOnDemandTranslations;

    public const string KEY_GENERAL = 'general';

    public const string FRONTEND_WEBSHOP = 'webshop';
    public const string FRONTEND_SPONSOR_DASHBOARD = 'sponsor';
    public const string FRONTEND_PROVIDER_DASHBOARD = 'provider';
    public const string FRONTEND_VALIDATOR_DASHBOARD = 'validator';

    public const string FRONTEND_WEBSITE = 'website';
    public const string FRONTEND_PIN_CODE = 'pin_code-auth';

    public const string ME_APP_IOS = 'me_app-ios';
    public const string ME_APP_ANDROID = 'me_app-android';
    public const string ME_APP_DEPRECATED = 'app-me_app';
    public const string ME_APP_REQUESTER_ANDROID = 'me_app.requester.android';
    public const string ME_APP_REQUESTER_IOS = 'me_app.requester.ios';
    public const string ME_APP_PROVIDER_ANDROID = 'me_app.provider.android';
    public const string ME_APP_PROVIDER_IOS = 'me_app.provider.ios';

    public const array FRONTEND_KEYS = [
        self::FRONTEND_WEBSHOP,
        self::FRONTEND_SPONSOR_DASHBOARD,
        self::FRONTEND_PROVIDER_DASHBOARD,
        self::FRONTEND_VALIDATOR_DASHBOARD,
    ];

    protected $perPage = 20;

    /** @var self[] */
    protected static array $instances = [];

    /**
     * @var string[]
     */
    protected $fillable = [
        'id', 'key', 'name', 'url_webshop', 'url_sponsor', 'url_provider',
        'url_validator', 'lon', 'lat', 'email_from_address', 'email_from_name',
        'title', 'description', 'description_alignment', 'informal_communication',
        'digid_app_id', 'digid_shared_secret', 'digid_a_select_server', 'digid_enabled',
        'entra_login_enabled',
        'overlay_enabled', 'overlay_type', 'overlay_opacity',
        'show_home_map', 'show_home_products', 'show_providers_map', 'show_provider_map',
        'show_office_map', 'show_voucher_map', 'show_product_map', 'email_color', 'email_signature',
        'digid_cgi_tls_key', 'digid_cgi_tls_cert',
        'pre_check_enabled', 'pre_check_title', 'pre_check_banner_state', 'pre_check_banner_title',
        'pre_check_description', 'pre_check_banner_description', 'pre_check_banner_label',
        'page_title_suffix', 'show_privacy_checkbox', 'show_terms_checkbox',
        'banner_color', 'banner_position', 'banner_wide', 'banner_collapse', 'banner_button',
        'banner_button_url', 'banner_button_text', 'banner_button_target', 'banner_button_type',
        'banner_background', 'banner_background_mobile', 'products_default_sorting',
        'auth_page_title', 'auth_page_login_title', 'auth_page_login_email', 'auth_page_login_digid',
        'auth_page_login_qr', 'auth_page_info_enabled', 'auth_page_info_title', 'auth_page_info_description',
    ];

    /**
     * @var string[]
     */
    protected $hidden = [
        'digid_enabled', 'digid_env', 'digid_app_id', 'digid_shared_secret',
        'digid_a_select_server', 'digid_tvs_idp_cert', 'digid_tvs_idp_cert_data',
        'digid_tvs_sp_cert', 'digid_tvs_sp_private_key',
    ];

    /**
     * @var string[]
     */
    protected $casts = [
        'lon' => 'float',
        'lat' => 'float',
        'digid_enabled' => 'boolean',
        'entra_login_enabled' => 'boolean',
        'digid_required' => 'boolean',
        'overlay_opacity' => 'int',
        'overlay_enabled' => 'boolean',
        'digid_sign_up_allowed' => 'boolean',
        'informal_communication' => 'boolean',
        'show_home_map' => 'boolean',
        'show_home_products' => 'boolean',
        'show_providers_map' => 'boolean',
        'show_provider_map' => 'boolean',
        'show_office_map' => 'boolean',
        'digid_saml_context' => 'json',
        'show_voucher_map' => 'boolean',
        'webshop_wallet_mode' => WebshopWalletMode::class,
        'webshop_reservation_mode' => WebshopWalletMode::class,
        'pass_reservation_profile_mode' => PassReservationProfileMode::class,
        'webshop_fund_filter_in_wallet' => 'boolean',
        'start_with_decision_tree' => 'boolean',
        'show_product_map' => 'boolean',
        'show_fund_image_list' => 'boolean',
        'show_fund_partners_page' => 'boolean',
        'allow_per_fund_notification_templates' => 'boolean',
        'currency_round' => 'boolean',
        'pre_check_enabled' => 'boolean',
        'show_privacy_checkbox' => 'boolean',
        'show_terms_checkbox' => 'boolean',
        'auth_page_login_email' => 'boolean',
        'auth_page_login_digid' => 'boolean',
        'auth_page_login_qr' => 'boolean',
        'auth_page_info_enabled' => 'boolean',
        'banner_wide' => 'boolean',
        'banner_button' => 'boolean',
        'banner_collapse' => 'boolean',
        'banner_background_mobile' => 'boolean',
        'root_product_category_id' => 'integer',
        'voucher_payout_informational_product_id' => 'integer',
        'custom_mailer_config' => 'array',
    ];

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function pages(): HasMany
    {
        return $this->hasMany(ImplementationPage::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function pages_public(): HasMany
    {
        return $this->hasMany(ImplementationPage::class)->where([
            'implementation_pages.state' => ImplementationPage::STATE_PUBLIC,
        ]);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function page_explanation(): HasOne
    {
        return $this->hasOne(ImplementationPage::class)->where([
            'page_type' => ImplementationPage::TYPE_EXPLANATION,
        ]);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function mail_templates(): HasMany
    {
        return $this->hasMany(NotificationTemplate::class);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function page_provider(): HasOne
    {
        return $this->hasOne(ImplementationPage::class)->where([
            'page_type' => ImplementationPage::TYPE_PROVIDER,
        ]);
    }

    /**
     * Get fund banner.
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function banner(): MorphOne
    {
        return $this->morphOne(Media::class, 'mediable')->where([
            'type' => 'implementation_banner',
        ]);
    }

    /**
     * Get fund banner.
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function pre_check_banner(): MorphOne
    {
        return $this->morphOne(Media::class, 'mediable')->where([
            'type' => 'pre_check_banner',
        ]);
    }

    /**
     * @return HasMany
     */
    public function pre_checks(): HasMany
    {
        return $this->hasMany(PreCheck::class);
    }

    /**
     * @return HasMany
     */
    public function pre_checks_records(): HasMany
    {
        return $this->hasMany(PreCheckRecord::class);
    }

    /**
     * Get fund banner.
     * @return MorphOne
     * @noinspection PhpUnused
     */
    public function email_logo(): MorphOne
    {
        return $this->morphOne(Media::class, 'mediable')->where([
            'type' => 'email_logo',
        ]);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function page_privacy(): HasOne
    {
        return $this->hasOne(ImplementationPage::class)->where([
            'page_type' => ImplementationPage::TYPE_PRIVACY,
        ]);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function page_accessibility(): HasOne
    {
        return $this->hasOne(ImplementationPage::class)->where([
            'page_type' => ImplementationPage::TYPE_ACCESSIBILITY,
        ]);
    }

    /**
     * @return HasOne
     * @noinspection PhpUnused
     */
    public function page_terms_and_conditions(): HasOne
    {
        return $this->hasOne(ImplementationPage::class)->where([
            'page_type' => ImplementationPage::TYPE_TERMS_AND_CONDITIONS,
        ]);
    }

    /**
     * @return HasManyThrough
     */
    public function funds(): HasManyThrough
    {
        return $this->hasManyThrough(
            Fund::class,
            FundConfig::class,
            'implementation_id',
            'id',
            'id',
            'fund_id'
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany
     */
    public function dcp_connections(): HasMany
    {
        return $this->hasMany(DCPConnection::class);
    }

    /**
     * @return HasMany
     */
    public function announcements_webshop(): HasMany
    {
        return $this->hasMany(Announcement::class)->where('scope', 'webshop');
    }

    /**
     * Define a one-to-many relationship with ImplementationLanguage.
     *
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function implementation_languages(): HasMany
    {
        return $this->hasMany(ImplementationLanguage::class);
    }

    /**
     * Define a many-to-many relationship with Language through the pivot table.
     *
     * @return BelongsToMany
     */
    public function languages(): BelongsToMany
    {
        return $this->belongsToMany(
            Language::class,
            'implementation_languages',
            'implementation_id',
            'language_id',
        );
    }

    /**
     * @return array|string|null
     */
    public static function activeKey(): array|string|null
    {
        return BaseFormRequest::createFromBase(request())->implementation_key();
    }

    /**
     * @return Implementation|null
     */
    public static function active(): ?Implementation
    {
        return self::findAndMemo(self::activeKey());
    }

    /**
     * @return Implementation
     */
    public static function general(): Implementation
    {
        return self::findAndMemo(self::KEY_GENERAL);
    }

    /**
     * @return bool
     */
    public function isGeneral(): bool
    {
        return $this->key === self::KEY_GENERAL;
    }

    /**
     * @param $key
     * @return Implementation|null
     */
    public static function byKey($key): ?Implementation
    {
        return self::where(compact('key'))->first();
    }

    /**
     * @param string|null $key
     * @return Implementation|null
     */
    public static function findAndMemo(?string $key): ?Implementation
    {
        return self::$instances[$key] ??= self::byKey($key);
    }

    /**
     * @return void
     */
    public static function clearMemo(): void
    {
        self::$instances = [];
    }

    /**
     * @param $key
     * @return bool
     */
    public static function isValidKey($key): bool
    {
        return self::implementationKeysAvailable()->search($key) !== false;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function fund_configs(): HasMany
    {
        return $this->hasMany(FundConfig::class);
    }

    /**
     * @return HasMany
     */
    public function social_medias(): HasMany
    {
        return $this->hasMany(ImplementationSocialMedia::class);
    }

    /**
     * @return Builder|Fund
     */
    public static function activeFundsQuery(): Builder|Fund
    {
        return ImplementationQuery::queryFundsByState('active');
    }

    /**
     * @return int[]
     */
    public static function activeFundsForWebshop(): array
    {
        $fundIds = self::activeFundsQuery()->pluck('funds.id')->toArray();
        $fundIdsFiltered = Implementation::getIdentityFilteredProductFunds();

        return !empty($fundIdsFiltered) ? array_intersect($fundIds, $fundIdsFiltered) : $fundIds;
    }

    /**
     * @return int[]|null
     */
    public static function getIdentityFilteredProductFunds(): ?array
    {
        $request = BaseFormRequest::createFrom(request());
        $identity = $request->identity();

        if (!$identity) {
            return null;
        }

        $vouchersQuery = $identity->vouchers()->whereHas('fund', function ($query) {
            $query->whereRelation('fund_config', 'filters_visible_products', true);
        });

        return VoucherQuery::whereNotExpiredAndActive($vouchersQuery)->pluck('fund_id')->unique()->toArray() ?: null;
    }

    /**
     * @return Collection
     */
    public static function implementationKeysAvailable(): Collection
    {
        return self::query()->pluck('key');
    }

    /**
     * @return Collection
     */
    public static function keysAvailable(): Collection
    {
        return self::implementationKeysAvailable()->map(static function ($key) {
            return [
                $key . '_webshop',
                $key . '_sponsor',
                $key . '_provider',
                $key . '_validator',
                $key . '_website',
            ];
        })->flatten()->merge(config('forus.clients.mobile'))->values();
    }

    /**
     * @return bool
     */
    public function digidEnabled(): bool
    {
        if ($this->digid_connection_type == DigIdSession::CONNECTION_TYPE_SAML) {
            return $this->digid_enabled && !empty($this->getDigidSamlContext());
        }

        if ($this->digid_connection_type == DigIdSession::CONNECTION_TYPE_TVS) {
            return $this->digid_enabled;
        }

        return
            $this->digid_enabled &&
            !empty($this->digid_app_id) &&
            !empty($this->digid_shared_secret) &&
            !empty($this->digid_a_select_server);
    }

    /**
     * @param string $frontend
     * @param string $uri
     * @param array $params
     * @return string|null
     */
    public function urlFrontend(string $frontend, string $uri = '', array $params = []): ?string
    {
        return match ($frontend) {
            'webshop' => $this->urlWebshop($uri, $params),
            'sponsor' => $this->urlSponsorDashboard($uri, $params),
            'provider' => $this->urlProviderDashboard($uri, $params),
            'validator' => $this->urlValidatorDashboard($uri, $params),
            default => null,
        };
    }

    /**
     * @param string $uri
     * @param array $params
     * @return string
     */
    public function urlWebshop(string $uri = '/', array $params = []): string
    {
        return $this->buildFrontendUrl(http_resolve_url($this->url_webshop, $uri), $params);
    }

    /**
     * @param string $uri
     * @param array $params
     * @return string
     */
    public function urlSponsorDashboard(string $uri = '/', array $params = []): string
    {
        return $this->buildFrontendUrl(http_resolve_url($this->url_sponsor, $uri), $params);
    }

    /**
     * @param string $uri
     * @param array $params
     * @return string
     */
    public function urlProviderDashboard(string $uri = '/', array $params = []): string
    {
        return $this->buildFrontendUrl(http_resolve_url($this->url_provider, $uri), $params);
    }

    /**
     * @param string $uri
     * @param array $params
     * @return string
     */
    public function urlValidatorDashboard(string $uri = '/', array $params = []): string
    {
        return $this->buildFrontendUrl(http_resolve_url($this->url_validator, $uri), $params);
    }

    /**
     * @return string
     */
    public function communicationType(): string
    {
        return $this->informal_communication ? 'informal' : 'formal';
    }

    /**
     * @return array
     */
    public static function getMarkdownKeys(): array
    {
        return [
            'description',
            'auth_page_info_description',
        ];
    }

    /**
     * @throws \League\CommonMark\Exception\CommonMarkException
     * @return string
     * @noinspection PhpUnused
     */
    public function getAuthPageInfoDescriptionHtmlAttribute(): string
    {
        return $this->markdownToHtml('auth_page_info_description');
    }

    /**
     * @return array
     */
    public function authPageLoginOptions(): array
    {
        return $this->authPageUsableLoginOptions([
            'email' => $this->auth_page_login_email,
            'digid' => $this->auth_page_login_digid,
            'qr' => $this->auth_page_login_qr,
            'entra' => $this->entra_login_enabled,
        ]);
    }

    /**
     * @param array $loginFlags
     * @return array
     */
    public function authPageUsableLoginOptions(array $loginFlags): array
    {
        return array_keys(array_filter([
            'email' => $loginFlags['email'] ?? false,
            'digid' => ($loginFlags['digid'] ?? false) && $this->digidEnabled(),
            'qr' => $loginFlags['qr'] ?? false,
            'entra' => ($loginFlags['entra'] ?? false) && $this->entraLoginAvailable(),
        ]));
    }

    /**
     * @return bool
     */
    public function entraLoginConfigured(): bool
    {
        return Config::get('identity_providers.enabled') &&
            $this->organization?->allow_identity_providers &&
            $this->organization->identity_provider_connection;
    }

    /**
     * @return bool
     */
    public function entraLoginAvailable(): bool
    {
        return $this->entraLoginConfigured() && $this->organization->identity_provider_connection->isEnabled();
    }

    /**
     * @return bool
     */
    public function entraLoginEnabled(): bool
    {
        return $this->entra_login_enabled && $this->entraLoginAvailable();
    }

    /**
     * @return array
     */
    public function authPageConfig(): array
    {
        return [
            'title' => $this->auth_page_title,
            'login_title' => $this->auth_page_login_title,
            'login_options' => $this->authPageLoginOptions(),
            'info_enabled' => $this->auth_page_info_enabled,
            'info_title' => $this->auth_page_info_title,
            'info_description' => $this->auth_page_info_description,
            'info_description_html' => $this->auth_page_info_description_html,
        ];
    }

    /**
     * @param string $configKey
     * @return array
     */
    public static function platformConfig(string $configKey): array
    {
        if (!self::isValidKey(self::activeKey())) {
            abort(403, 'unknown_implementation_key');
        }

        $config = match ($configKey) {
            'ios' => Config::get('forus.features.ios'),
            'me_app' => Config::get('forus.features.me_app'),
            'website' => Config::get('forus.features.website'),
            'webshop' => Config::get('forus.features.webshop'),
            'android' => Config::get('forus.features.android'),
            'dashboard' => Config::get('forus.features.dashboard'),
            default => null,
        };

        if (!is_array($config)) {
            return [];
        }

        $implementation = self::active() ?? abort(403);
        $banner = $implementation->banner;
        $request = BaseFormRequest::createFromBase(request());
        $pages = ImplementationPageResource::queryCollection($implementation->pages_public())->toArray($request);

        $digidUseTvs = $implementation->digid_connection_type === DigIdSession::CONNECTION_TYPE_TVS;
        $digidTvsOrganizations = $configKey === self::FRONTEND_WEBSHOP ? $implementation->digidTvsOrganizations() : [];

        $digidAvailable = $configKey === self::FRONTEND_WEBSHOP && $digidUseTvs
            ? !empty($digidTvsOrganizations)
            : $implementation->digidEnabled();

        return [
            ...$config,
            'organization_id' => $implementation->organization_id,
            'files' => self::getPlatformFileConfig(),
            'media' => self::getPlatformMediaConfig(),
            'has_internal_funds' => self::hasInternalFunds(),
            'has_reimbursements' => $implementation->hasReimbursements(),
            'has_payouts' => $implementation->hasPayouts(),
            'has_physical_cards' => $implementation->organization()
                ->where('allow_physical_cards', true)
                ->whereRelation('funds.fund_config', 'allow_physical_cards', true)
                ->exists(),
            'announcements' => AnnouncementResource::collection((new AnnouncementSearch([
                'client_type' => $request->client_type(),
                'implementation_id' => $implementation->id,
            ], Announcement::query()))->query()->get())->toArray($request),
            'entra_dashboard_login_available' => $configKey === 'dashboard' &&
                resolve(IdentityProviderAccessService::class)->isLoginConfigured(),
            ...($configKey === self::FRONTEND_WEBSHOP ? [
                'has_provider_sign_up' => self::hasProviderSignUp(),
                'has_funds_accepting_requests' => self::hasFundsAcceptingRequests(),
                'webshop_wallet_mode' => $implementation->webshop_wallet_mode?->value ?? WebshopWalletMode::VouchersOnly->value,
                'webshop_reservation_mode' => $implementation->webshop_reservation_mode?->value
                    ?? WebshopWalletMode::VouchersOnly->value,
                'pass_reservation_profile_mode' => $implementation->pass_reservation_profile_mode?->value
                    ?? PassReservationProfileMode::Prefill->value,
                'webshop_fund_filter_in_wallet' => $implementation->webshop_fund_filter_in_wallet ?? false,
                'auth_page' => $implementation->authPageConfig(),
                'decision_tree' => DecisionTree::webshopConfig($implementation, $digidTvsOrganizations),
            ] : []),
            'digid' => $digidAvailable,
            'digid_tvs' => $digidAvailable && $digidUseTvs,
            'digid_tvs_organizations' => $digidTvsOrganizations,
            'digid_sign_up_allowed' => $implementation->digid_sign_up_allowed,
            'digid_mandatory' => $implementation->digid_required ?? true,
            'digid_api_url' => rtrim($implementation->digid_forus_api_url ?: url('/'), '/') . '/api/v1',
            'communication_type' => $implementation->communicationType(),
            'settings' => [
                ...$implementation->only([
                    'description', 'description_alignment', 'overlay_enabled', 'overlay_type',
                    'banner_button', 'banner_button_url', 'banner_button_text', 'banner_button_target',
                    'banner_position', 'banner_color', 'banner_wide', 'banner_collapse', 'banner_button_type',
                    'banner_background', 'banner_background_mobile',
                ]),
                ...$implementation->translateColumns($implementation->only([
                    'title', 'description_html',
                ])),
                'overlay_opacity' => min(max($implementation->overlay_opacity, 0), 100) / 100,
            ],
            'fronts' => [
                ...$implementation->only([
                    'url_webshop', 'url_sponsor', 'url_provider', 'url_validator', 'url_app',
                ]),
                'url_sponsor_sign_up' => $implementation->urlSponsorDashboard('aanmelden'),
                'url_provider_sign_up' => $implementation->urlProviderDashboard('aanmelden'),
                'url_validator_sign_up' => $implementation->urlValidatorDashboard('aanmelden'),
            ],
            'map' => $implementation->only('lon', 'lat'),
            'banner' => $banner ? Arr::only((new MediaResource($banner))->toArray(request()), [
                'dominant_color', 'ext', 'sizes', 'uid', 'is_bright',
            ]) : null,
            'languages' => $implementation->getAvailableLanguages(),
            'implementation' => [
                ...$implementation->translateColumns($implementation->only([
                    'name',
                ])),
                'root_product_category_id' => $implementation->root_product_category_id,
                'voucher_payout_informational_product_id' => $implementation->voucher_payout_informational_product_id,
            ],
            'products_hard_limit' => config('forus.features.dashboard.organizations.products.hard_limit'),
            'products_soft_limit' => config('forus.features.dashboard.organizations.products.soft_limit'),
            // 'pages' => ImplementationPageResource::collection($implementation->pages_public->keyBy('page_type')),
            'pages' => Arr::keyBy($pages, 'page_type'),
            'social_medias' => $implementation->social_medias->map(fn (ImplementationSocialMedia $media) => $media->only([
                'url', 'type', 'title',
            ])),
            ...$implementation->isGeneral() ? [] : $implementation->getPreCheckFields(),
            ...$implementation->only([
                'show_home_map', 'show_home_products', 'show_providers_map', 'show_provider_map',
                'show_office_map', 'show_voucher_map', 'show_product_map', 'page_title_suffix',
                'show_privacy_checkbox', 'show_terms_checkbox', 'products_default_sorting',
                'show_fund_image_list', 'show_fund_partners_page',
            ]),
        ];
    }

    /**
     * @return array
     */
    public function getAvailableLanguages(): array
    {
        $languages = Language::getAllLanguages();

        if (!$this->organization?->allow_translations || !$this?->organization->translations_enabled) {
            return $languages->where('base', true)->values()->toArray();
        }

        return $languages->filter(function (Language $language) {
            return $language->base || $this->languages->contains('id', $language->id);
        })->map(fn (Language $language) => $language->only([
            'id', 'locale', 'name', 'base',
        ]))->values()->toArray();
    }

    /**
     * @return bool
     */
    public static function hasInternalFunds(): bool
    {
        return FundQuery::whereIsInternal(self::activeFundsQuery())->exists();
    }

    /**
     * @return bool
     */
    public static function hasFundsAcceptingRequests(): bool
    {
        return FundQuery::whereActiveFilter(ImplementationQuery::queryFunds())
            ->where('archived', false)
            ->where('external', false)
            ->whereRelation('fund_config', 'allow_fund_requests', true)
            ->exists();
    }

    /**
     * @return bool
     */
    public static function hasProviderSignUp(): bool
    {
        return self::activeFundsQuery()
            ->where('archived', false)
            ->where('external', false)
            ->whereRelation('fund_config', 'allow_provider_sign_up', true)
            ->exists();
    }

    /**
     * @return bool
     */
    public function hasReimbursements(): bool
    {
        return ImplementationQuery::queryFunds()->whereRelation('fund_config', [
            'allow_reimbursements' => true,
        ])->exists();
    }

    /**
     * @return bool
     */
    public function hasPayouts(): bool
    {
        $payoutFunds = ImplementationQuery::queryFunds()->whereRelation('fund_config', [
            'outcome_type' => FundConfig::OUTCOME_TYPE_PAYOUT,
        ]);

        $payoutVoucherFunds = ImplementationQuery::queryFunds()->whereRelation('fund_config', [
            'allow_voucher_payouts' => true,
        ]);

        return $this->organization?->allow_payouts && ($payoutVoucherFunds->exists() || $payoutFunds->exists());
    }

    /**
     * @param string|null $key
     * @return EmailFrom
     */
    public static function emailFrom(?string $key = null): EmailFrom
    {
        if ($implementation = ($key ? self::byKey($key) : self::active())) {
            return $implementation->getEmailFrom();
        }

        return EmailFrom::createDefault();
    }

    /**
     * @return EmailFrom
     */
    public function getEmailFrom(): EmailFrom
    {
        return new EmailFrom($this);
    }

    /**
     * @param array $attributes
     * @param bool $replace
     * @return Announcement
     */
    public function addWebshopAnnouncement(array $attributes, bool $replace = false): Announcement
    {
        if ($replace) {
            $this->announcements_webshop()->delete();
        }

        /** @var Announcement $announcement */
        $announcement = $this->announcements_webshop()->firstOrCreate([], [
            'active' => false,
            'scope' => 'webshop',
        ]);

        $announcement->update(Arr::only($attributes, [
            'type', 'title', 'description', 'expire_at', 'active',
        ]));

        return $announcement;
    }

    /**
     * @param Identity $identity
     * @throws Throwable
     * @return array|Voucher[]
     */
    public function makeVouchersInApplicableFunds(Identity $identity): array
    {
        $funds = FundQuery::whereIsInternalConfiguredAndActive($this->funds())
            ->whereNotIn('funds.id', VoucherQuery::whereNotExpired($identity->vouchers()->select('fund_id')))
            ->get();

        return $funds->reduce(function (array $vouchers, Fund $fund) use ($identity) {
            return $identity->transactionWithFundAwardLock(function (Identity $identity) use ($vouchers, $fund): array {
                $referenceDate = $fund->load('fund_config')->effectiveReferenceDate();

                if (Gate::forUser($identity)->denies('apply', [$fund, 'apply', $referenceDate])) {
                    return $vouchers;
                }

                if ($voucher = $fund->makeVoucher(identity: $identity, referenceDate: $referenceDate)) {
                    $vouchers[] = $voucher;
                }

                return [
                    ...$vouchers,
                    ...$fund->makeFundFormulaProductVouchers($identity, referenceDate: $referenceDate),
                    ...$fund->makeFundFormulaMultipleVouchers($identity, referenceDate: $referenceDate),
                ];
            });
        }, []);
    }

    /**
     * @param string|null $frontend
     * @return string|null
     */
    public function makePreferencesLink(?string $frontend): ?string
    {
        $uri = '/preferences/notifications';

        if (!in_array($frontend, static::FRONTEND_KEYS)) {
            return null;
        }

        if ($frontend == self::FRONTEND_WEBSHOP) {
            return !$this->isGeneral() ? $this->urlWebshop($uri) : null;
        }

        return Implementation::general()->urlFrontend($frontend, $uri);
    }

    /**
     * @param array $pre_checks
     * @return void
     */
    public function syncPreChecks(array $pre_checks): void
    {
        $this->pre_checks()
            ->whereNotIn('id', array_filter(Arr::pluck($pre_checks, 'id')))
            ->delete();

        foreach ($pre_checks as $order => $preCheck) {
            $preCheckData = [
                ...Arr::only($preCheck, ['title', 'title_short', 'description', 'default']),
                'order' => $order,
            ];

            /** @var PreCheck $pre_check */
            if ($pre_check = $this->pre_checks()->find($preCheck['id'] ?? null)) {
                $pre_check->update($preCheckData);
            } else {
                $pre_check = $this->pre_checks()->create($preCheckData);
            }

            foreach (Arr::get($preCheck, 'record_types', []) as $order2 => $preCheckRecordType) {
                /** @var PreCheckRecord $preCheckRecord */
                $preCheckRecord = $this->pre_checks_records()->updateOrCreate([
                    'record_type_key' => $preCheckRecordType['record_type_key'],
                ], [
                    'order' => $order2,
                    'pre_check_id' => $pre_check->id,
                    ...Arr::only($preCheckRecordType, ['title', 'title_short', 'description']),
                ]);

                foreach (Arr::get($preCheckRecordType, 'record_settings', []) as $recordSetting) {
                    $preCheckRecord->settings()->updateOrCreate([
                        'pre_check_record_id' => $preCheckRecord->id,
                        'fund_id' => $recordSetting['fund_id'],
                    ], Arr::only($recordSetting, ['description', 'impact_level', 'is_knock_out']));
                }
            }
        }

        /** @var ?PreCheck $defaultPreCheck */
        if ($defaultPreCheck = $this->pre_checks()->where('default', true)->first()) {
            $this->pre_checks()->where('id', '!=', $defaultPreCheck->id)->update([
                'default' => false,
            ]);
        }
    }

    /**
     * @return bool
     */
    public function hasCustomMailer(): bool
    {
        return $this->custom_mailer_config !== null;
    }

    /**
     * @throws ValidationException
     * @return array|null
     */
    public function getCustomMailerConfig(): ?array
    {
        if (!$this->hasCustomMailer()) {
            return null;
        }

        return Validator::make($this->custom_mailer_config, [
            'transport' => 'required|string|in:microsoft-graph',
            'tenant_id' => 'required|string',
            'client_id' => 'required|string',
            'client_secret' => 'required|string',
            'from_email' => 'required|email',
            'from_name' => 'nullable|string|max:200',
        ])->validate();
    }

    /**
     * @return array|null
     */
    public function getDigidSamlContext(): ?array
    {
        return $this->digid_saml_context ?: Implementation::general()->digid_saml_context;
    }

    /**
     * @param string $url
     * @param array $getParams
     * @return string
     */
    protected function buildFrontendUrl(string $url, array $getParams = []): string
    {
        return implode('?', array_filter([$url, http_build_query($getParams)]));
    }

    /**
     * @return array<int, array{id: int, name: string, logo_url: string|null}>
     */
    private function digidTvsOrganizations(): array
    {
        if ($this->digid_connection_type !== DigIdSession::CONNECTION_TYPE_TVS || !$this->digidEnabled()) {
            return [];
        }

        return resolve(TvsService::class)->eligibleOrganizationsQuery(self::activeFundsQuery())
            ->with('logo.presets')
            ->orderBy('created_at')
            ->get(['id', 'name'])
            ->map(fn (Organization $organization) => [
                'id' => $organization->id,
                'name' => $organization->name,
                'logo_url' => $organization->logo?->findPreset('thumbnail')?->urlPublic(),
            ])->all();
    }

    /**
     * @return array
     */
    private static function getPlatformFileConfig(): array
    {
        $config = [];
        $fileUploadConfigService = resolve(FileUploadConfigService::class);

        foreach ($fileUploadConfigService->getAllowedTypes() as $type) {
            $config[$type] = [
                'source_extensions' => $fileUploadConfigService->getAllowedExtensions($type),
            ];
        }

        return $config;
    }

    /**
     * @return array
     */
    private static function getPlatformMediaConfig(): array
    {
        return array_map(function (MediaImageConfig $config) {
            $sizes = array_filter($config->getPresets(), function (MediaPreset $mediaPreset) {
                return get_class($mediaPreset) === MediaImagePreset::class;
            });

            $sizes = array_map(fn (MediaImagePreset $preset) => [
                $preset->width,
                $preset->height,
                $preset->preserve_aspect_ratio,
            ], $sizes);

            return [
                'aspect_ratio' => $config->getPreviewAspectRatio(),
                'source_extensions' => $config->getSourceExtensions(),
                'size' => $sizes,
            ];
        }, MediaService::getMediaConfigs());
    }

    /**
     * @return array
     */
    private function getPreCheckFields(): array
    {
        return [
            'pre_check_banner' => new MediaResource($this->pre_check_banner),
            'pre_check_enabled' => $this->pre_check_enabled,
            'pre_check_banner_state' => $this->pre_check_banner_state,
            ...$this->translateColumns($this->only([
                'pre_check_title', 'pre_check_description', 'pre_check_banner_title',
                'pre_check_banner_description', 'pre_check_banner_label',
            ])),
        ];
    }
}
