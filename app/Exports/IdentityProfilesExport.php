<?php

namespace App\Exports;

use App\Exports\Base\BaseExport;
use App\Http\Resources\Sponsor\SponsorIdentityResource;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class IdentityProfilesExport extends BaseExport
{
    protected static string $transKey = 'identity_profiles';

    /**
     * @var array<string, string[]>
     */
    protected static array $exportFields = [
        'common' => [
            'id',
            'type',
            'identity_provider_status',
            'email',
            'bsn',
            'last_activity',
        ],
    ];

    /**
     * @var Collection|null
     */
    private ?Collection $profileRecordTypes = null;

    /**
     * @param Builder|Relation|Model $builder
     * @param array $fields
     * @param Organization $organization
     */
    public function __construct(
        Builder|Relation|Model $builder,
        array $fields,
        protected Organization $organization,
    ) {
        parent::__construct($builder, $fields);
    }

    /**
     * Common fields + one group per profile record group (record types without a group go to "records").
     *
     * @param Organization|null $organization
     * @param Collection|null $profileRecordTypes already loaded profile record types of the organization
     * @return array
     */
    public static function getExportFieldGroups(
        ?Organization $organization = null,
        ?Collection $profileRecordTypes = null,
    ): array {
        $commonGroups = static::makeExportFieldGroups(static::filterExportFieldKeys(
            static::$exportFields,
            fn (string $key) => match ($key) {
                'bsn' => (bool) $organization?->bsn_enabled,
                'identity_provider_status' => (bool) $organization?->showsIdentityProviderProfileStatus(),
                default => true,
            },
        ));

        $recordGroups = ($profileRecordTypes ?? static::getProfileRecordTypes($organization))
            ->groupBy(fn (RecordType $type) => $type->profile_record_group ? "records_{$type->profile_record_group->key}" : 'records')
            ->map(fn (Collection $types, string $key) => static::makeExportFieldGroup(
                $key,
                $types->first()->profile_record_group?->name ?? trans('export.groups.records'),
                $types->map(fn (RecordType $type) => [
                    'key' => $type->key,
                    'name' => $type->name,
                ])->toArray(),
            ))
            ->values()
            ->toArray();

        return [...$commonGroups, ...$recordGroups];
    }

    /**
     * @param Organization|null $organization
     * @param Collection|null $profileRecordTypes already loaded profile record types of the organization
     * @return array
     */
    public static function getExportFields(
        ?Organization $organization = null,
        ?Collection $profileRecordTypes = null,
    ): array {
        return static::flattenExportFieldGroups(static::getExportFieldGroups($organization, $profileRecordTypes));
    }

    /**
     * @param Model|Identity $model
     * @return array
     */
    protected function getRow(Model|Identity $model): array
    {
        $profile = $model->profiles?->firstWhere('organization_id', $this->organization->id);
        $records = SponsorIdentityResource::getProfileRecords($profile, true);
        $membership = $model->identity_provider_managed_membership;
        $provisioningStatus = '-';

        if ($membership && $membership->connection->organization_id === $this->organization->id) {
            $provisioningStatus = $membership->isProvisioningActive()
                ? __('export.identity_profiles.identity_provider_statuses.active')
                : __('export.identity_profiles.identity_provider_statuses.disabled');
        }

        $profileRecords = $this->getProfileRecordTypesCached()->mapWithKeys(fn (RecordType $recordType) => [
            $recordType->key => Arr::get($records, "$recordType->key.0.value_locale", '-'),
        ]);

        return [
            'id' => $model->id ?: '',
            'type' => !$model->creator_organization_id || $model->creator_organization_id === $this->organization->id
                ? $model->type_locale
                : '-',
            'identity_provider_status' => $provisioningStatus,
            'email' => $model->email,
            'bsn' => $this->organization->bsn_enabled ? $model->bsn ?: '-' : '-',
            'last_activity' => format_datetime_locale($model->session_last_activity?->last_activity_at),
            ...$profileRecords,
        ];
    }

    /**
     * @return array
     */
    protected function getFieldLabels(): array
    {
        return Arr::pluck(
            static::getExportFields($this->organization, $this->getProfileRecordTypesCached()),
            'name',
            'key',
        );
    }

    /**
     * @return Collection
     */
    protected function getProfileRecordTypesCached(): Collection
    {
        return $this->profileRecordTypes ??= static::getProfileRecordTypes($this->organization);
    }

    /**
     * @return array
     */
    protected function getBuilderWithArray(): array
    {
        return [
            'primary_email',
            'record_bsn',
            'identity_provider_managed_membership.connection',
            'session_last_activity' => fn (Builder|Relation $query) => $query->withTrashed(),
            'profiles' => fn (Builder|Relation $query) => $query->where('organization_id', $this->organization->id),
            'profiles.profile_records.record_type.translations',
            'profiles.profile_records.record_type.record_type_options.translations',
            'profiles.profile_records.employee.identity.primary_email',
        ];
    }

    /**
     * Profile record types of the organization, sorted by group and by order within the group.
     *
     * @param Organization|null $organization
     * @return Collection
     */
    private static function getProfileRecordTypes(?Organization $organization): Collection
    {
        if (!$organization) {
            return collect();
        }

        $recordTypes = RecordType::searchRecordTypes(
            organizationId: $organization->id,
            profileRecords: true,
            excludeKeys: [RecordType::KEY_BSN],
        );

        return EloquentCollection::make($recordTypes->values())
            ->load('profile_record_group.translations')
            ->sortBy([
                fn (RecordType $a, RecordType $b) => static::groupSortOrder($a) <=> static::groupSortOrder($b),
                fn (RecordType $a, RecordType $b) => $a->profile_sort_order <=> $b->profile_sort_order,
                fn (RecordType $a, RecordType $b) => $a->id <=> $b->id,
            ])
            ->keyBy('key');
    }

    /**
     * Record types without a group go last.
     *
     * @param RecordType $recordType
     * @return int
     */
    private static function groupSortOrder(RecordType $recordType): int
    {
        return $recordType->profile_record_group?->sort_order ?? PHP_INT_MAX;
    }
}
