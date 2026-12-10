<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider;

use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read VoucherTransactionPaymentMethod $resource
 */
class PaymentMethodResource extends MobileBaseJsonResource
{
    /**
     * @param Request $request
     * @return array{key: string, name: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->resource->value,
            'name' => __('transaction.payment_method.' . $this->resource->value),
        ];
    }
}
