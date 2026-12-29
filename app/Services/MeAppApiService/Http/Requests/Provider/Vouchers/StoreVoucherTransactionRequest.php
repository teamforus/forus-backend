<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Vouchers;

use App\Services\MeAppApiService\Http\Requests\Provider\Traits\ValidatesCheckoutPayment;

class StoreVoucherTransactionRequest extends CheckoutVoucherRequest
{
    use ValidatesCheckoutPayment;

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'voucher_id' => ['missing'],
            'payment_source' => ['missing'],
            'reservation_id' => [
                'required_without_all:amount,product_id',
                'missing_with:amount,product_id',
                'integer',
                'min:1',
            ],
            ...$this->checkoutPaymentRules(),
        ];
    }
}
