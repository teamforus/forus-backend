<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\Small\MediaSmallResource;
use App\Modules\VoucherPass\Enums\VoucherPassAccessType;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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

    protected ?array $webshopFundIds = null;

    /**
     * @param string|null $append
     * @return array
     */
    public static function load(?string $append = null): array
    {
        $loads = parent::load($append);
        $prefix = $append ? "$append." : '';

        $loads[$prefix . 'owner_identity.profiles.profile_records'] = static function (HasMany $query) {
            VoucherPassQuery::loadOwnerProfileRecords($query);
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
        $fundIds = $pass->effectiveFundIds();

        if ($this->webshopFundIds !== null) {
            $fundIds = array_values(array_intersect($fundIds, $this->webshopFundIds));
        }

        return [
            'id' => $pass->id,
            'fund_ids' => $fundIds,
            'state' => $state,
            'state_locale' => trans('states.voucher_passes.' . $state),
            'can_deactivate' => $canUpdate && !$pass->deactivated_by_owner,
            'can_reactivate' => $canUpdate && $pass->deactivated_by_owner,
            'code' => $state === VoucherPass::STATE_ACTIVE ? $pass->code : null,
            'how_it_works_html' => $pass->issuerType()?->how_it_works_html,
            ...Arr::except($this->cardFields($identityId, $pass->holderProfileData()), ['first_name', 'last_name']),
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
     * @param int|null $identityId
     * @param array $holder
     * @return array
     */
    public function cardFields(?int $identityId, array $holder): array
    {
        $pass = $this->resource;
        $type = $pass->issuerType();

        return [
            'label' => filled($pass->print_label) ? $pass->print_label : $type?->name,
            'style' => [
                'background_color' => $type?->background_color ?? '#1600B8',
                'text_color' => $type?->text_color ?? '#FFFFFF',
                'label_background_color' => $type?->label_background_color ?? '#FF5A20',
                'label_text_color' => $type?->label_text_color ?? '#000000',
            ],
            'access_type' => $pass->owner_identity_id === $identityId
                ? VoucherPassAccessType::Owned
                : VoucherPassAccessType::Shared,
            ...$this->ownerProfileFields($holder),
        ];
    }

    /**
     * @param array $profile
     * @return array
     */
    private function ownerProfileFields(array $profile): array
    {
        $birthDate = $profile['birth_date'];
        $municipalityCode = $profile['municipality_code'];

        return [
            ...Arr::only($profile, [
                'owner_name', 'first_name', 'last_name',
            ]),
            ...$this->makeTimestamps([
                'owner_birth_date' => $birthDate && Carbon::hasFormat($birthDate, 'Y-m-d')
                    ? Carbon::createFromFormat('!Y-m-d', $birthDate)
                    : null,
            ], dateOnly: true),
            'owner_municipality_code' => filled($municipalityCode) ? $municipalityCode : null,
        ];
    }
}
