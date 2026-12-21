<?php

namespace App\Models\Enums;

use App\Models\FundProviderProduct;
use App\Models\Product;

enum ProductPriceType: string
{
    case Free = Product::PRICE_TYPE_FREE;
    case Regular = Product::PRICE_TYPE_REGULAR;
    case Informational = Product::PRICE_TYPE_INFORMATIONAL;
    case DiscountFixed = Product::PRICE_TYPE_DISCOUNT_FIXED;
    case DiscountPercentage = Product::PRICE_TYPE_DISCOUNT_PERCENTAGE;

    /**
     * @param Product $product
     * @return self
     */
    public static function forProduct(Product $product): self
    {
        return self::from($product->price_type);
    }

    /**
     * @return bool
     */
    public function requiresCheckoutPrice(): bool
    {
        return in_array($this->value, Product::CHECKOUT_PRICE_TYPES, true);
    }

    /**
     * @param ProductPaymentSource $source
     * @param FundProviderProduct|null $approval
     * @return bool
     */
    public function allowsUnpricedDiscount(ProductPaymentSource $source, ?FundProviderProduct $approval): bool
    {
        return in_array($this->value, Product::PRICE_DISCOUNT_TYPES, true) &&
            $source === ProductPaymentSource::External &&
            (!$approval?->isPaymentTypeSubsidy() || bccomp($approval->amount ?? '0', '0', 2) === 0);
    }
}
