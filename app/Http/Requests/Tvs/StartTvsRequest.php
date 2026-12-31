<?php

namespace App\Http\Requests\Tvs;

use App\Models\Implementation;
use App\Models\Organization;
use App\Services\DigIdService\Models\DigIdSession;
use App\Services\DigIdService\Objects\DigIdSessionData;
use App\Services\DigIdService\Requests\BaseStartDigIdRequest;
use App\Services\DigIdService\TvsService;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

class StartTvsRequest extends BaseStartDigIdRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $tvs = resolve(TvsService::class);
        $fundsQuery = Implementation::activeFundsQuery();
        $authRequest = $this->input('request') === DigIdSession::SESSION_REQUEST_AUTH;

        if ($this->input('request') === DigIdSession::SESSION_REQUEST_FUND_REQUEST) {
            $fundsQuery->where('funds.id', $this->input('fund_id'));
        }

        return [
            ...parent::rules(),
            'organization_id' => [
                'required',
                'integer',
                Rule::exists('organizations', 'id')->where(fn (Builder $query) => $query->whereIn(
                    'id',
                    $tvs->eligibleOrganizationsQuery($fundsQuery)->select('id'),
                )),
            ],
            'application_fund_id' => [
                'bail',
                'sometimes',
                'required',
                'integer',
                Rule::prohibitedIf(!$authRequest || !$this->isWebshop()),
                Rule::exists('funds', 'id')->where(fn (Builder $query) => $query->whereIn(
                    'id',
                    $tvs->applicationFundsQuery($this->implementation())
                        ->where('organization_id', $this->integer('organization_id'))
                        ->select('id'),
                )),
            ],
        ];
    }

    /**
     * @return DigIdSessionData
     */
    public function sessionData(): DigIdSessionData
    {
        $organization = $this->sessionOrganization();
        $configuration = $organization->getTvsDigidConfig();

        return $this->makeSessionData(
            $organization,
            DigIdSession::CONNECTION_TYPE_TVS,
            $configuration['entity_id'],
            $configuration['service_uuid'],
            $this->validated('application_fund_id'),
        );
    }

    /**
     * @return Organization
     */
    public function sessionOrganization(): Organization
    {
        return Organization::findOrFail($this->input('organization_id'));
    }
}
