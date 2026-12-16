<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Organization;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read Organization $resource
 */
class ProviderOrganizationResource extends MobileBaseJsonResource
{
    public const array LOAD_NESTED = [
        'logo' => MediaSmallResource::class,
    ];

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $organization = $this->resource;

        return [
            ...$organization->only([
                'id', 'name',
            ]),
            'logo' => $organization->logo ? new MediaSmallResource($organization->logo) : null,
        ];
    }
}
