<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Checkout;

use App\Modules\Voucher\Data\ProviderProductQuote;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read ProviderProductQuote $resource
 */
class PaymentQuoteResource extends MobileBaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        return $this->resource->confirmation();
    }
}
