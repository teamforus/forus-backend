<?php

namespace App\Http\Resources;

use App\Models\Enums\ProductDiscountDisplay;
use App\Models\Product;
use Illuminate\Http\Request;

/**
 * @property-read Product $resource
 */
class ProductUserDiscountResource extends BaseJsonResource
{
    /**
     * @param Product $product
     * @return self|null
     */
    public static function forProduct(Product $product): ?self
    {
        return $product->price_discounted && $product->price_type === Product::PRICE_TYPE_REGULAR
            ? new self($product)
            : null;
    }

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $product = $this->resource;
        $discount = bcsub($product->price_original, $product->price, 2);

        /** @noinspection PhpRedundantOptionalArgumentInspection */
        return [
            'type' => $product->price_discount_display,
            'value' => $product->price_discount_display === ProductDiscountDisplay::Percentage
                ? bcdiv(bcmul($discount, '100', 2), $product->price_original, scale: 0) . '%'
                : currency_format_locale($discount),
        ];
    }
}
