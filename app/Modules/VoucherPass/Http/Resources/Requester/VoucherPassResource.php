<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Identity;
use App\Models\Profile;
use App\Modules\VoucherPass\Enums\VoucherPassAccessType;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @property-read VoucherPass $resource
 */
class VoucherPassResource extends MobileBaseJsonResource
{
    public const array LOAD = [
        'explicit_funds:id,organization_id',
        'type.funds:id,organization_id',
    ];

    public const array LOAD_NESTED = [
        'organization.logo' => MediaSmallResource::class,
    ];

    /**
     * @param string|null $append
     * @return array
     */
    public static function load(?string $append = null): array
    {
        $loads = parent::load($append);
        $prefix = $append ? "$append." : '';

        $loads[$prefix . 'owner_identity.profiles.profile_records'] = function (HasMany $query) {
            $query->whereNull('deleted_at')->whereHas('record_type', function (Builder $query) {
                $query->whereIn('key', [
                    'given_name', 'family_name_prefix', 'family_name', 'birth_date', 'municipality_code',
                ]);
            })->with('record_type');
        };

        return $loads;
    }

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $pass = $this->resource;
        $identityId = BaseFormRequest::createFrom($request)->auth_id();

        $state = $pass->effectiveState();
        $canUpdate = Gate::allows('updateOwnerDeactivation', $pass);
        $type = $pass->type?->organization_id === $pass->organization_id ? $pass->type : null;

        return [
            'id' => $pass->id,
            'fund_ids' => $pass->effectiveFundIds(),
            'state' => $state,
            'state_locale' => trans('states.voucher_passes.' . $state),
            'can_deactivate' => $canUpdate && !$pass->deactivated_by_owner,
            'can_reactivate' => $canUpdate && $pass->deactivated_by_owner,
            'label' => filled($pass->print_label) ? $pass->print_label : $type?->name,
            'how_it_works_html' => $type?->how_it_works_html,
            'style' => [
                'background_color' => $type?->background_color ?? '#1600B8',
                'text_color' => $type?->text_color ?? '#FFFFFF',
                'label_background_color' => $type?->label_background_color ?? '#FF5A20',
                'label_text_color' => $type?->label_text_color ?? '#000000',
            ],
            'code' => $state === VoucherPass::STATE_ACTIVE ? $pass->code : null,
            'access_type' => $pass->owner_identity_id === $identityId ?
                VoucherPassAccessType::Owned : VoucherPassAccessType::Shared,
            ...$this->ownerProfileFields($pass->owner_identity, $pass->organization_id),
            'organization' => [
                ...$pass->organization->only([
                    'id', 'name', 'email', 'phone',
                ]),
                'logo' => new MediaSmallResource($pass->organization->logo),
            ],
            ...$this->makeTimestamps($pass->only([
                'created_at',
            ])),
        ];
    }

    /**
     * @param Identity $identity
     * @param int $organizationId
     * @return array
     */
    private function ownerProfileFields(Identity $identity, int $organizationId): array
    {
        $profile = $identity->profiles->first(fn (Profile $profile) => $profile->organization_id === $organizationId);
        $records = $profile?->profile_records->unique('record_type.key')->keyBy('record_type.key');

        $name = trim(implode(' ', array_filter([
            $records?->get('given_name')?->value,
            $records?->get('family_name_prefix')?->value,
            $records?->get('family_name')?->value,
        ], fn (?string $value) => filled($value))));

        $birthDate = $records?->get('birth_date')?->value;
        $municipalityCode = $records?->get('municipality_code')?->value;

        return [
            'owner_name' => $name !== '' ? $name : null,
            ...$this->makeTimestamps([
                'owner_birth_date' => $birthDate && Carbon::hasFormat($birthDate, 'Y-m-d')
                    ? Carbon::createFromFormat('!Y-m-d', $birthDate)
                    : null,
            ], dateOnly: true),
            'owner_municipality_code' => filled($municipalityCode) ? $municipalityCode : null,
        ];
    }
}
