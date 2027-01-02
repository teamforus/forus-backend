<?php

namespace App\Http\Resources\Validator;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\BaseJsonResource;
use App\Http\Resources\FileResource;
use App\Http\Resources\FundRequestClarificationResource;
use App\Models\Employee;
use App\Models\FundRequestRecord;
use App\Models\Organization;
use Illuminate\Http\Request;

/**
 * @property FundRequestRecord $resource
 */
class ValidatorFundRequestRecordResource extends BaseJsonResource
{
    public const array LOAD = [
        'fund_request',
        'logs',
        'record_type.translations',
        'record_type.record_type_options.translations',
    ];

    public const array LOAD_NESTED = [
        'files' => FileResource::class,
        'fund_request_clarifications' => FundRequestClarificationResource::class,
    ];

    protected ?Employee $viewer = null;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        /** @var Organization $organization */
        $organization = $request->route('organization') or abort(403);
        $employee = $this->viewer ?? BaseFormRequest::createFrom($request)->employee($organization) or abort(403);

        return ValidatorFundRequestResource::recordToArray($this->resource, $employee, $organization->bsn_enabled);
    }
}
