<?php

namespace App\Models;

use App\Enums\RecordValidationKey;
use App\Models\Traits\Translations\RecordTranslationsTrait;
use App\Services\TranslationService\Traits\HasTranslationCaches;
use Astrotomic\Translatable\Translatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection as SupportCollection;

/**
 * App\Models\RecordType.
 *
 * @property int $id
 * @property string $key
 * @property string $type
 * @property string $control_type
 * @property int|null $organization_id
 * @property bool $system
 * @property bool $criteria
 * @property bool $vouchers
 * @property bool $pre_check
 * @property bool $requester_imports
 * @property bool $profile_records
 * @property int|null $profile_record_group_id
 * @property int $profile_sort_order
 * @property-read ProfileRecordGroup|null $profile_record_group
 * @property bool $profile_requester_editable
 * @property RecordValidationKey|null $validation_key
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Collection|\App\Models\FundCriterion[] $fund_criteria
 * @property-read int|null $fund_criteria_count
 * @property-read \App\Models\Organization|null $organization
 * @property-read Collection|\App\Models\PreCheckRecord[] $pre_check_records
 * @property-read int|null $pre_check_records_count
 * @property-read Collection|\App\Models\RecordTypeOption[] $record_type_options
 * @property-read int|null $record_type_options_count
 * @property-read \App\Models\RecordTypeTranslation|null $translation
 * @property-read Collection|\App\Services\TranslationService\Models\TranslationCache[] $translation_caches
 * @property-read int|null $translation_caches_count
 * @property-read Collection|\App\Models\RecordTypeTranslation[] $translations
 * @property-read int|null $translations_count
 * @method static Builder<static>|RecordType listsTranslations(string $translationField)
 * @method static Builder<static>|RecordType newModelQuery()
 * @method static Builder<static>|RecordType newQuery()
 * @method static Builder<static>|RecordType notTranslatedIn(?string $locale = null)
 * @method static Builder<static>|RecordType orWhereTranslation(string $translationField, $value, ?string $locale = null)
 * @method static Builder<static>|RecordType orWhereTranslationLike(string $translationField, $value, ?string $locale = null)
 * @method static Builder<static>|RecordType orderByTranslation(string $translationField, string $sortMethod = 'asc')
 * @method static Builder<static>|RecordType query()
 * @method static Builder<static>|RecordType translated()
 * @method static Builder<static>|RecordType translatedIn(?string $locale = null)
 * @method static Builder<static>|RecordType whereControlType($value)
 * @method static Builder<static>|RecordType whereCreatedAt($value)
 * @method static Builder<static>|RecordType whereCriteria($value)
 * @method static Builder<static>|RecordType whereId($value)
 * @method static Builder<static>|RecordType whereKey($value)
 * @method static Builder<static>|RecordType whereOrganizationId($value)
 * @method static Builder<static>|RecordType wherePreCheck($value)
 * @method static Builder<static>|RecordType whereSystem($value)
 * @method static Builder<static>|RecordType whereTranslation(string $translationField, $value, ?string $locale = null, string $method = 'whereHas', string $operator = '=')
 * @method static Builder<static>|RecordType whereTranslationLike(string $translationField, $value, ?string $locale = null)
 * @method static Builder<static>|RecordType whereType($value)
 * @method static Builder<static>|RecordType whereUpdatedAt($value)
 * @method static Builder<static>|RecordType whereVouchers($value)
 * @method static Builder<static>|RecordType withTranslation(?string $locale = null)
 * @mixin \Eloquent
 */
class RecordType extends Model
{
    use Translatable;
    use RecordTranslationsTrait;
    use HasTranslationCaches;

    public const string KEY_BSN = 'bsn';

    public const string TYPE_BOOL = 'bool';
    public const string TYPE_IBAN = 'iban';
    public const string TYPE_DATE = 'date';
    public const string TYPE_EMAIL = 'email';
    public const string TYPE_STRING = 'string';
    public const string TYPE_NUMBER = 'number';
    public const string TYPE_SELECT = 'select';
    public const string TYPE_SELECT_NUMBER = 'select_number';

    public const string CONTROL_TYPE_TEXT = 'text';
    public const string CONTROL_TYPE_NUMBER = 'number';
    public const string CONTROL_TYPE_DATE = 'date';
    public const string CONTROL_TYPE_CHECKBOX = 'checkbox';
    public const string CONTROL_TYPE_SELECT = 'select';
    public const string CONTROL_TYPE_CURRENCY = 'currency';
    public const string CONTROL_TYPE_STEP = 'step';

    public const string TYPE_BOOL_OPTION_YES = 'Ja';
    public const string TYPE_BOOL_OPTION_NO = 'Nee';

    public const array TYPES = [
        self::TYPE_BOOL,
        self::TYPE_IBAN,
        self::TYPE_DATE,
        self::TYPE_EMAIL,
        self::TYPE_STRING,
        self::TYPE_NUMBER,
        self::TYPE_SELECT,
        self::TYPE_SELECT_NUMBER,
    ];

    /**
     * The attributes that are translatable.
     *
     * @var array
     * @noinspection PhpUnused
     */
    public array $translatedAttributes = [
        'name',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'key', 'type', 'system', 'criteria', 'vouchers', 'organization_id', 'control_type', 'pre_check',
        'requester_imports', 'profile_records', 'profile_requester_editable', 'validation_key',
        'profile_record_group_id', 'profile_sort_order',
    ];

    protected $perPage = 100;

    protected $casts = [
        'system' => 'bool',
        'criteria' => 'bool',
        'vouchers' => 'bool',
        'pre_check' => 'bool',
        'requester_imports' => 'bool',
        'profile_records' => 'bool',
        'profile_sort_order' => 'integer',
        'profile_requester_editable' => 'bool',
        'validation_key' => RecordValidationKey::class,
    ];

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function fund_criteria(): HasMany
    {
        return $this->hasMany(FundCriterion::class, 'record_type_key', 'key');
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function pre_check_records(): HasMany
    {
        return $this->hasMany(PreCheckRecord::class, 'record_type_key', 'key');
    }

    /**
     * @param string $key
     * @return bool
     */
    public static function isBsnKey(string $key): bool
    {
        return in_array($key, [self::KEY_BSN, 'partner_bsn'], true) || self::isHouseholdBsnKey($key);
    }

    /**
     * @param string $key
     * @return bool
     */
    public static function isHouseholdBsnKey(string $key): bool
    {
        return $key === 'household_partner_bsn' || preg_match('/^household_child_[1-9][0-9]*_bsn$/D', $key);
    }

    /**
     * @param string $key
     * @return RecordType|null
     */
    public static function findByKey(string $key): ?RecordType
    {
        return static::where('key', $key)->first();
    }

    /**
     * An organization filter includes global definitions. Null flags leave availability unrestricted.
     *
     * @param int|null $organizationId
     * @param bool|null $profileRecords
     * @param bool|null $requesterImports
     * @param bool|null $requesterEditable
     * @param string[]|null $includeKeys Null includes all keys, an empty array includes none.
     * @param string[] $excludeKeys
     * @return SupportCollection<string, RecordType>
     */
    public static function searchRecordTypes(
        ?int $organizationId = null,
        ?bool $profileRecords = null,
        ?bool $requesterImports = null,
        ?bool $requesterEditable = null,
        ?array $includeKeys = null,
        array $excludeKeys = [],
    ): SupportCollection {
        $query = static::query()->with(['translations', 'record_type_options.translations']);

        if ($organizationId !== null) {
            $query->where(function (Builder $query) use ($organizationId) {
                $query->whereNull('organization_id');
                $query->orWhere('organization_id', $organizationId);
            });
        }

        if ($profileRecords !== null) {
            $query->where('profile_records', $profileRecords);
        }

        if ($requesterImports !== null) {
            $query->where('requester_imports', $requesterImports);

            if ($requesterImports) {
                $query->where('key', '!=', self::KEY_BSN);
            }
        }

        if ($requesterEditable !== null) {
            $query->where('profile_requester_editable', $requesterEditable);
        }

        if ($includeKeys !== null) {
            $query->whereIn('key', $includeKeys);
        }

        return $query->whereNotIn('key', $excludeKeys)->get()->keyBy('key');
    }

    /**
     * @return BelongsTo
     * @noinspection PhpUnused
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo
     */
    public function profile_record_group(): BelongsTo
    {
        return $this->belongsTo(ProfileRecordGroup::class);
    }

    /**
     * @return HasMany
     * @noinspection PhpUnused
     */
    public function record_type_options(): HasMany
    {
        return $this->hasMany(RecordTypeOption::class);
    }

    /**
     * @return bool
     */
    public function isTypeDate(): bool
    {
        return $this->type === self::TYPE_DATE;
    }

    /**
     * Both number inputs and numeric selects accept numeric answers.
     *
     * @return bool
     */
    public function isTypeNumeric(): bool
    {
        return in_array($this->type, [self::TYPE_NUMBER, self::TYPE_SELECT_NUMBER], true);
    }

    /**
     * @return array
     */
    public function getValidations(): array
    {
        return array_keys(array_filter([
            'date' => $this->type == 'date',
            'email' => $this->type == 'email',
            'iban' => $this->type == 'iban',
            'min' => in_array($this->type, ['string', 'number', 'date'], true),
            'max' => in_array($this->type, ['string', 'number', 'date'], true),
        ]));
    }

    /**
     * @return array
     */
    public function getOperators(): array
    {
        return match ($this->type) {
            self::TYPE_DATE,
            self::TYPE_NUMBER => ['<', '<=', '=', '>=', '>', '*'],
            self::TYPE_SELECT_NUMBER => ['<=', '=', '>=', '*'],
            self::TYPE_BOOL,
            self::TYPE_STRING,
            self::TYPE_SELECT => ['=', '*'],
            self::TYPE_IBAN,
            self::TYPE_EMAIL => ['*'],
            default => [],
        };
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        if ($this->type == 'bool') {
            return [
                ['value' => static::TYPE_BOOL_OPTION_YES, 'name' => trans('record_types.options.yes')],
                ['value' => static::TYPE_BOOL_OPTION_NO, 'name' => trans('record_types.options.no')],
            ];
        }

        return $this->record_type_options->map(fn (RecordTypeOption $option) => $option->only([
            'value', 'name',
        ]))->toArray();
    }
}
