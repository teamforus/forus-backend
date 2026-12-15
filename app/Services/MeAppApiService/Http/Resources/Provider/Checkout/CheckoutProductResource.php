<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Checkout;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Enums\ProductPriceType;
use App\Models\Product;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;

/**
 * @property-read Product $resource
 */
#[SchemaName('PassProductResource')]
class CheckoutProductResource extends MobileBaseJsonResource
{
    public const array LOAD_NESTED = [
        'photos' => MediaSmallResource::class,
    ];

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $product = $this->resource;

        return [
            ...$product->only([
                'id', 'name', 'price_type',
            ]),
            'checkout_price_required' => ProductPriceType::forProduct($product)->requiresCheckoutPrice(),
            'price' => currency_format($product->price),
            'price_locale' => $product->price_locale,
            'photo' => $product->photos->first() ? new MediaSmallResource($product->photos->first()) : null,
        ];
    }
}
