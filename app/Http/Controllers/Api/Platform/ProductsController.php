<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\SearchProductsRequest;
use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\ProductBasicResource;
use App\Http\Resources\Requester\ProductReservationOptionsResource;
use App\Http\Resources\Requester\ProductResource;
use App\Models\Enums\PassReservationProfileMode;
use App\Models\Enums\WebshopWalletMode;
use App\Models\Product;
use App\Modules\ProductReservation\Services\ProductReservationOptionsService;
use App\Searches\ProductSearch;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ProductsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param SearchProductsRequest $request
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(SearchProductsRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAnyPublic', Product::class);

        $search = new ProductSearch($request->only([
            'product_category_id', 'product_category_ids', 'fund_id', 'fund_ids', 'price_type', 'unlimited_stock',
            'organization_id', 'q', 'order_by', 'order_dir', 'postcode', 'distance',
            'qr', 'reservation', 'extra_payment', 'regular', 'discount_fixed', 'discount_percentage',
            'free', 'informational', 'payout',
        ]), Product::query());

        $query = $search->queryWebshopSearch();

        if ($request->input('bookmarked', false)) {
            $query->whereRelation('bookmarks', 'identity_address', $request->auth_address());
        }

        if (!$request->input('show_all', false)) {
            $query->where('show_on_webshop', true);
        }

        if ($request->has('simplified') && $request->input('simplified')) {
            return ProductBasicResource::queryCollection($query, $request);
        }

        $priceField = 'price_min';
        $priceQuery = (clone $query);

        $priceMax = DB::table(DB::raw("({$priceQuery->toSql()}) as sub"))
            ->mergeBindings($priceQuery->getQuery())
            ->max($priceField);

        if (($from = $request->input('from')) !== null) {
            $query = $query->having($priceField, '>=', $from);
        }

        if (($to = $request->input('to')) !== null) {
            $query = $query->having($priceField, '<=', $to);
        }

        return ProductResource::queryCollection($query, $request)->additional([
            'meta' => ['price_max' => currency_format($priceMax)],
        ]);
    }

    /**
     * @param SearchProductsRequest $request
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function sample(SearchProductsRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAnyPublic', Product::class);

        $per_page = $request->input('per_page', 6);

        $resultProducts = Product::implementationSample()
            ->whereHas('medias')
            ->where('show_on_webshop', true)
            ->take($per_page)->groupBy('organization_id')->distinct()
            ->get();

        if ($resultProducts->count() < 6) {
            $resultProducts = $resultProducts->merge(
                Product::implementationSample()->whereKeyNot($resultProducts->pluck('id'))
                    ->take($per_page - $resultProducts->count())
                    ->where('show_on_webshop', true)
                    ->get()
            );
        }

        return ProductResource::createCollection($resultProducts);
    }

    /**
     * @param Product $product
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ProductResource
     */
    public function show(Product $product): ProductResource
    {
        $this->authorize('showPublic', $product);

        return ProductResource::create($product);
    }

    /**
     * List usable vouchers and passes for this offer.
     *
     * @param BaseFormRequest $request
     * @param Product $product
     * @param ProductReservationOptionsService $options
     * @throws AuthorizationException
     * @throws Exception
     * @return ProductReservationOptionsResource
     */
    public function reservationOptions(
        BaseFormRequest $request,
        Product $product,
        ProductReservationOptionsService $options,
    ): ProductReservationOptionsResource {
        $this->authorize('showPublic', $product);

        $implementation = $request->implementation();

        return new ProductReservationOptionsResource($options->forProduct(
            $product,
            $request->identity(),
            $implementation?->webshop_reservation_mode ?? WebshopWalletMode::VouchersOnly,
            $implementation?->pass_reservation_profile_mode ?? PassReservationProfileMode::Prefill,
        ));
    }

    /**
     * @param BaseFormRequest $request
     * @param Product $product
     * @throws AuthorizationException
     * @return ProductResource
     */
    public function bookmark(BaseFormRequest $request, Product $product): ProductResource
    {
        $this->authorize('bookmark', $product);

        return ProductResource::create($product->addBookmark($request->identity()));
    }

    /**
     * @param BaseFormRequest $request
     * @param Product $product
     * @throws AuthorizationException
     * @return ProductResource
     */
    public function removeBookmark(BaseFormRequest $request, Product $product): ProductResource
    {
        $this->authorize('removeBookmark', $product);

        return ProductResource::create($product->removeBookmark($request->identity()));
    }
}
