<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers;

use App\Http\Controllers\Api\Platform\Provider\Vouchers\ProductsController as LegacyProductsController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Provider\Vouchers\Products\IndexProductsRequest;
use App\Http\Resources\Provider\App\ProviderAppProductResource as LegacyProviderAppProductResource;
use App\Models\Product;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Resources\Provider\ProviderProductResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductsController extends Controller
{
    /**
     * List products available for this voucher.
     *
     * @param IndexProductsRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(IndexProductsRequest $request, Voucher $voucher): AnonymousResourceCollection
    {
        $response = resolve(LegacyProductsController::class)->index($request, $voucher);
        $paginator = $response->resource;

        $paginator->setCollection($response->collection->map(
            static fn (LegacyProviderAppProductResource $resource): Product => $resource->resource,
        ));

        $collection = ProviderProductResource::collection($paginator);

        $collection->collection->each(fn (ProviderProductResource $resource) => $resource->setAttributes([
            'voucher' => $voucher,
        ]));

        return $collection;
    }
}
