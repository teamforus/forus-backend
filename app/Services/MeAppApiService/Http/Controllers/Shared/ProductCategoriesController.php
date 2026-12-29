<?php

namespace App\Services\MeAppApiService\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\ProductCategory;
use App\Searches\ProductCategorySearch;
use App\Services\MeAppApiService\Http\Requests\Shared\IndexProductCategoriesRequest;
use App\Services\MeAppApiService\Http\Resources\Shared\ProductCategoryResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Config;

class ProductCategoriesController extends Controller
{
    /**
     * List top-level product categories.
     *
     * @param IndexProductCategoriesRequest $request
     * @return AnonymousResourceCollection
     */
    public function index(IndexProductCategoriesRequest $request): AnonymousResourceCollection
    {
        $disabledCategories = Config::get('forus.product_categories.disabled_top_categories', []);

        $search = new ProductCategorySearch([
            'used' => $request->validated('used', false),
            'show_on_webshop' => true,
        ], ProductCategory::whereNull('parent_id')->whereNotIn('id', $disabledCategories));

        return ProductCategoryResource::queryCollection($search->query()->orderBy('id'), $request)->preserveQuery();
    }
}
