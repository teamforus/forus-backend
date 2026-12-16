<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Vouchers;

class QuoteReservationRequest extends CheckoutVoucherRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'checkout_price' => $this->checkoutPriceRule(required: true),
        ];
    }
}
