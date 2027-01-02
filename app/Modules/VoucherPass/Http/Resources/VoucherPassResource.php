<?php

namespace App\Modules\VoucherPass\Http\Resources;

use App\Http\Resources\BaseJsonResource;
use App\Models\Organization;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/**
 * @property-read VoucherPass $resource
 */
class VoucherPassResource extends BaseJsonResource
{
    public const array LOAD = [
        'owner_identity.record_bsn', 'target_identity.record_bsn', 'explicit_funds', 'employee.identity.primary_email',
    ];

    public const array LOAD_NESTED = ['type' => VoucherPassTypeResource::class];

    protected bool $canViewFundRequests = false;

    /**
     * @param string|null $append
     * @return array
     */
    public static function load(?string $append = null): array
    {
        /** @var Organization $organization */
        $organization = request()->route('organization');
        $prefix = $append ? "$append." : '';
        $loads = parent::load($append);

        foreach (['owner_identity', 'target_identity'] as $relation) {
            $loads[$prefix . $relation . '.profiles'] = static function (HasMany $query) use ($organization) {
                $query->where('organization_id', $organization->id);
            };
            $loads[$prefix . $relation . '.profiles.profile_records'] = static function (HasMany $query) {
                VoucherPassQuery::loadOwnerProfileRecords($query);
            };
        }

        $loads[$prefix . 'fund_request_member'] = static function (BelongsTo $query) use ($organization) {
            $query->select('id', 'fund_request_id')
                ->whereRelation('fund_request.fund', 'organization_id', $organization->id);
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

        return [
            ...$pass->only([
                'id', 'organization_id', 'external_id', 'owner_identity_id', 'target_identity_id',
                'code', 'print_label', 'state', 'print_requested', 'employee_id',
            ]),
            'source' => $pass->fund_request_member_id ? 'application' : 'import',
            'fund_request_id' => $this->canViewFundRequests ? $pass->fund_request_member?->fund_request_id : null,
            'owner_name' => $pass->profileName($pass->owner_identity),
            'owner_bsn' => $pass->owner_identity->bsn,
            'target_name' => $pass->profileName($pass->target_identity),
            'target_bsn' => $pass->target_identity->bsn,
            'can_change_recipient' => $pass->canChangeRecipient(),
            'employee_email' => $pass->employee?->identity?->email,
            'type' => $pass->type ? new VoucherPassTypeResource($pass->type) : null,
            'fund_ids' => $pass->explicit_funds->modelKeys(),
            ...$this->makeTimestamps($pass->only([
                'created_at', 'updated_at',
            ])),
        ];
    }
}
