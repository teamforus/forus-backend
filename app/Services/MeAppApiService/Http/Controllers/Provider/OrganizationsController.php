<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Scopes\Builders\OrganizationQuery;
use App\Services\MeAppApiService\Http\Resources\Provider\ProviderOrganizationResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizationsController extends Controller
{
    /**
     * List organizations where you can scan vouchers.
     *
     * @param BaseFormRequest $request
     * @return AnonymousResourceCollection
     */
    public function index(BaseFormRequest $request): AnonymousResourceCollection
    {
        $organizations = OrganizationQuery::queryForVoucherScanning($request->auth_address())
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return ProviderOrganizationResource::createCollection($organizations);
    }
}
