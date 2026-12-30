<?php

namespace App\Modules\VoucherPass\Models;

use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundRequestMember;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Profile;
use App\Models\Traits\HasDbTokens;
use App\Modules\DCP\Contracts\DCPOrderable;
use App\Modules\DCP\Models\DCPOrder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Random\RandomException;

/**
 * @property int $id
 * @property int|null $voucher_pass_type_id
 * @property int|null $fund_request_member_id
 * @property int $organization_id
 * @property string|null $external_id
 * @property int $owner_identity_id
 * @property int $target_identity_id
 * @property string $code
 * @property string $print_label
 * @property string $state
 * @property bool $deactivated_by_owner
 * @property-read string $state_locale
 * @property bool $print_requested
 * @property int|null $employee_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Identity $owner_identity
 * @property-read Identity $target_identity
 * @property-read Employee|null $employee
 * @property-read FundRequestMember|null $fund_request_member
 * @property-read VoucherPassType|null $type
 * @property-read Collection<int, Fund> $explicit_funds
 */
class VoucherPass extends Model implements DCPOrderable
{
    use HasDbTokens;

    public const string STATE_ACTIVE = 'active';
    public const string STATE_DEACTIVATED = 'deactivated';

    public const array STATES = [
        self::STATE_ACTIVE,
        self::STATE_DEACTIVATED,
    ];

    protected $fillable = [
        'organization_id', 'external_id', 'owner_identity_id', 'target_identity_id', 'code',
        'print_label', 'state', 'print_requested', 'employee_id', 'voucher_pass_type_id',
    ];

    protected $hidden = ['fund_request_member_id', 'fund_request_member'];

    protected $casts = [
        'deactivated_by_owner' => 'boolean',
        'print_requested' => 'boolean',
    ];

    protected $perPage = 10;

    /**
     * @throws RandomException
     * @return string
     */
    public static function generateCode(): string
    {
        return strtoupper(static::makeUniqueTokenCallback(function (string $value): bool {
            return static::query()->where('code', strtoupper($value))->doesntExist();
        }, 4, 4));
    }

    /**
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo
     */
    public function owner_identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class, 'owner_identity_id');
    }

    /**
     * @return BelongsTo
     */
    public function target_identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class, 'target_identity_id');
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
    public function fund_request_member(): BelongsTo
    {
        return $this->belongsTo(FundRequestMember::class);
    }

    /**
     * @return BelongsTo
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(VoucherPassType::class, 'voucher_pass_type_id');
    }

    /**
     * @return BelongsToMany
     */
    public function explicit_funds(): BelongsToMany
    {
        return $this->belongsToMany(Fund::class, 'voucher_pass_funds', 'voucher_pass_id', 'fund_id');
    }

    /**
     * @return VoucherPassType|null
     */
    public function issuerType(): ?VoucherPassType
    {
        return $this->type?->organization_id === $this->organization_id ? $this->type : null;
    }

    /**
     * @return array<string, string|null>
     */
    public function holderProfileValues(): array
    {
        return $this->profileValuesFor($this->owner_identity);
    }

    /**
     * @param Identity $identity
     * @return string|null
     */
    public function profileName(Identity $identity): ?string
    {
        return self::holderDataFromValues($this->profileValuesFor($identity))['owner_name'];
    }

    /**
     * @return array{
     *     owner_name: ?string,
     *     first_name: ?string,
     *     last_name: ?string,
     *     birth_date: ?string,
     *     municipality_code: ?string,
     * }
     */
    public function holderProfileData(): array
    {
        return self::holderDataFromValues($this->holderProfileValues());
    }

    /**
     * @param array<string, string|null> $records
     * @return array<string, string|null>
     */
    public static function holderDataFromValues(array $records): array
    {
        $firstName = $records['given_name'] ?? null;

        $family = [
            $records['family_name_prefix'] ?? null,
            $records['family_name'] ?? null,
        ];

        $lastName = trim(implode(' ', array_filter($family, filled(...))));
        $name = trim(implode(' ', array_filter([$firstName, ...$family], filled(...))));

        return [
            'owner_name' => $name !== '' ? $name : null,
            'first_name' => filled($firstName) ? trim($firstName) : null,
            'last_name' => $lastName !== '' ? $lastName : null,
            'birth_date' => $records['birth_date'] ?? null,
            'municipality_code' => $records['municipality_code'] ?? null,
        ];
    }

    /**
     * @return list<int>
     */
    public function effectiveFundIds(): array
    {
        $funds = $this->explicit_funds;

        if ($funds->isEmpty() && ($type = $this->issuerType())) {
            $funds = $type->funds;
        }

        return $funds
            ->where('organization_id', $this->organization_id)
            ->pluck('id')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return MorphMany
     */
    public function dcp_orders(): MorphMany
    {
        return $this->morphMany(DCPOrder::class, 'orderable');
    }

    /**
     * @return int
     */
    public function dcpOrganizationId(): int
    {
        return $this->organization_id;
    }

    /**
     * @return bool
     */
    public function dcpPrintRequested(): bool
    {
        return $this->print_requested;
    }

    /**
     * @return string
     */
    public function dcpPrintCode(): string
    {
        return $this->code;
    }

    /**
     * @return bool
     */
    public function canChangeRecipient(): bool
    {
        return $this->fund_request_member_id === null;
    }

    /**
     * @return string
     */
    public function effectiveState(): string
    {
        return $this->deactivated_by_owner ? self::STATE_DEACTIVATED : $this->state;
    }

    /**
     * @return string
     */
    public function getStateLocaleAttribute(): string
    {
        return trans('states.voucher_passes.' . $this->state);
    }

    /**
     * @param string|null $value
     * @return void
     */
    public function setExternalIdAttribute(?string $value): void
    {
        $value = trim($value ?? '');
        $this->attributes['external_id'] = $value !== '' ? $value : null;
    }

    /**
     * @param string $value
     * @return void
     */
    public function setCodeAttribute(string $value): void
    {
        $this->attributes['code'] = strtoupper(trim($value));
    }

    /**
     * @param string $value
     * @return void
     */
    public function setPrintLabelAttribute(string $value): void
    {
        $this->attributes['print_label'] = trim($value);
    }

    /**
     * @param Identity $identity
     * @return array<string, string|null>
     */
    private function profileValuesFor(Identity $identity): array
    {
        $profile = $identity->profiles->first(
            fn (Profile $profile) => $profile->organization_id === $this->organization_id,
        );

        return $profile?->profile_records->unique('record_type.key')->pluck('value', 'record_type.key')->all() ?? [];
    }
}
