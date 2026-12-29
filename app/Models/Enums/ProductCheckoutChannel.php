<?php

namespace App\Models\Enums;

use App\Models\Product;

enum ProductCheckoutChannel
{
    case LegacyProvider;
    case DashboardReservation;
    case ProviderApp;

    /**
     * @return string[]
     */
    public function externalPriceTypes(): array
    {
        return match ($this) {
            self::LegacyProvider => Product::PRICE_DISCOUNT_TYPES,
            self::DashboardReservation, self::ProviderApp => Product::PRICE_TYPES,
        };
    }
}
