<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses;

class IndexPassProductVoucherChoicesRequest extends IndexPassCheckoutRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'checkout_price' => $this->checkoutPriceRule(),
        ];
    }
}
