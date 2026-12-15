<?php

namespace App\Models\Data;

use App\Models\FundProviderProduct;

readonly class ProductExternalPayment
{
    /**
     * @param string $amountSponsor
     * @param string $amountExternal
     */
    public function __construct(
        public string $amountSponsor,
        public string $amountExternal,
    ) {
    }

    /**
     * @param string $price
     * @param FundProviderProduct|null $approval
     * @return self
     */
    public static function forPrice(string $price, ?FundProviderProduct $approval): self
    {
        return $approval?->externalPaymentAmounts($price) ?? new self('0.00', $price);
    }

    /**
     * @return bool
     */
    public function requiresCollection(): bool
    {
        return bccomp($this->amountExternal, '0', 2) > 0;
    }
}
