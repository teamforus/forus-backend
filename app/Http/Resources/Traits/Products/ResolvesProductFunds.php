<?php

namespace App\Http\Resources\Traits\Products;

use App\Http\Resources\Requester\ProductFundResource;
use App\Models\Fund;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Scopes\Builders\FundProviderProductQuery;
use App\Scopes\Builders\FundQuery;
use Illuminate\Support\Collection;

trait ResolvesProductFunds
{
    /**
     * @param Product $product
     * @return Collection<int, ProductFundResource>
     */
    private function getProductFunds(Product $product): Collection
    {
        $funds = FundQuery::whereProductsAreApprovedAndActiveFilter($this->fundsQuery(), $product)
            ->with(ProductFundResource::load())
            ->get();

        $providerIds = $product->organization->fund_providers
            ->whereIn('fund_id', $funds->modelKeys())
            ->pluck('id', 'fund_id');

        $deals = collect();

        if ($providerIds->isNotEmpty()) {
            $deals = FundProviderProductQuery::whereCurrentForProduct(FundProviderProduct::query(), $product->id)
                ->whereIn('fund_provider_id', $providerIds)
                ->get()
                ->keyBy('fund_provider_id');
        }

        return $funds->map(function (Fund $fund) use ($product, $providerIds, $deals): ProductFundResource {
            /** @var FundProviderProduct|null $fundProviderProduct */
            $fundProviderProduct = $deals->get($providerIds->get($fund->id));

            return new ProductFundResource(
                $fund,
                $product,
                $fundProviderProduct,
                $this->productFundFeatures($product, $fund, $fundProviderProduct),
            );
        })->values();
    }
}
