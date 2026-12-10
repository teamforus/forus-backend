<?php

namespace App\Models\Data;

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
}
