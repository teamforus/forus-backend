<?php

namespace App\Exports;

use App\Exports\Base\BaseVoucherTransactionsExport;
use App\Http\Resources\Sponsor\SponsorIdentityResource;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\VoucherTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class VoucherTransactionsSponsorExport extends BaseVoucherTransactionsExport
{
    protected const string GROUP_PROFILE = 'profile';

    /**
     * @var array<string, string[]>
     */
    protected static array $exportFields = [
        'common' => [
            'id',
            'amount',
            'amount_extra_cash',
            'date_transaction',
            'date_payment',
            'fund_name',
            'product_id',
            'product_name',
            'provider',
            'date_non_cancelable',
            'state',
            'bulk_status_locale',
            'voucher_number',
        ],
        self::GROUP_PROFILE => [
            'profile_id',
            'profile_given_name',
            'profile_family_name',
            'profile_city',
            'profile_street',
            'profile_house_number',
            'profile_house_number_addition',
            'profile_postal_code',
            'profile_municipality_name',
            'profile_neighborhood_name',
        ],
    ];

    /**
     * @param Builder|Relation|VoucherTransaction $builder
     * @param array $fields
     * @param Organization $organization
     * @param bool $withProfileFields false drops the profile fields, even when they are requested
     */
    public function __construct(
        Builder|Relation|VoucherTransaction $builder,
        array $fields,
        protected Organization $organization,
        protected bool $withProfileFields = true,
    ) {
        parent::__construct($builder, $fields);
    }

    /**
     * @param Organization $organization
     * @param Identity|null $identity
     * @return bool
     */
    public static function canExportProfileFields(Organization $organization, ?Identity $identity): bool
    {
        return $identity && Gate::forUser($identity)->allows('indexSponsorIdentities', [$organization]);
    }

    /**
     * @param bool $withProfileFields
     * @return array
     */
    public static function getExportFieldGroups(bool $withProfileFields = true): array
    {
        return static::makeExportFieldGroups(static::getExportFieldKeys($withProfileFields));
    }

    /**
     * @param bool $withProfileFields
     * @return array
     */
    public static function getExportFields(bool $withProfileFields = true): array
    {
        return static::flattenExportFieldGroups(static::getExportFieldGroups($withProfileFields));
    }

    /**
     * @param bool $withProfileFields
     * @return array
     */
    public static function getExportFieldsRaw(bool $withProfileFields = true): array
    {
        return array_merge(...array_values(static::getExportFieldKeys($withProfileFields)));
    }

    /**
     * @param bool $withProfileFields
     * @return array<string, string[]>
     */
    protected static function getExportFieldKeys(bool $withProfileFields): array
    {
        return $withProfileFields ? static::$exportFields : Arr::except(static::$exportFields, self::GROUP_PROFILE);
    }

    /**
     * @return array
     */
    protected function getFieldLabels(): array
    {
        return Arr::pluck(static::getExportFields($this->withProfileFields), 'name', 'key');
    }

    /**
     * @param Model|VoucherTransaction $model
     * @return array
     */
    protected function getRow(Model|VoucherTransaction $model): array
    {
        return [
            ...parent::getRow($model),
            ...$this->hasSelectedProfileFields() ? $this->getProfileRecords($model) : [],
        ];
    }

    /**
     * @return array
     */
    protected function getBuilderWithArray(): array
    {
        if (!$this->hasSelectedProfileFields()) {
            return parent::getBuilderWithArray();
        }

        return [
            ...parent::getBuilderWithArray(),
            'voucher.identity.profiles' => fn (Builder|Relation $query) => $query->where(
                'organization_id',
                $this->organization->id,
            ),
            'voucher.identity.profiles.profile_records.record_type.translations',
            'voucher.identity.profiles.profile_records.record_type.record_type_options.translations',
            'voucher.identity.profiles.profile_records.employee.identity.primary_email',
        ];
    }

    /**
     * @return bool
     */
    protected function hasSelectedProfileFields(): bool
    {
        return $this->withProfileFields &&
            !empty(array_intersect($this->fields, static::$exportFields[self::GROUP_PROFILE]));
    }

    /**
     * @param VoucherTransaction $transaction
     * @return array
     */
    private function getProfileRecords(VoucherTransaction $transaction): array
    {
        $voucher = $transaction->voucher;
        $profile = $voucher->identity?->profiles?->firstWhere('organization_id', $this->organization->id);
        $records = SponsorIdentityResource::getProfileRecords($profile, true);

        return [
            'profile_id' => $profile?->id,
            'profile_given_name' => Arr::get($records, 'given_name.0.value_locale', '-'),
            'profile_family_name' => Arr::get($records, 'family_name.0.value_locale', '-'),
            'profile_city' => Arr::get($records, 'city.0.value_locale', '-'),
            'profile_street' => Arr::get($records, 'street.0.value_locale', '-'),
            'profile_house_number' => Arr::get($records, 'house_number.0.value_locale', '-'),
            'profile_house_number_addition' => Arr::get($records, 'house_number_addition.0.value_locale', '-'),
            'profile_postal_code' => Arr::get($records, 'postal_code.0.value_locale', '-'),
            'profile_municipality_name' => Arr::get($records, 'municipality_name.0.value_locale', '-'),
            'profile_neighborhood_name' => Arr::get($records, 'neighborhood_name.0.value_locale', '-'),
        ];
    }
}
