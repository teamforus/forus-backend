<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses;

use App\Services\MeAppApiService\Http\Requests\Provider\Traits\ValidatesCheckoutPayment;

class StorePassTransactionRequest extends CheckoutVoucherPassRequest
{
    use ValidatesCheckoutPayment;

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'payment_source' => [
                'missing',
            ],
            'reservation_id' => [
                'required_without:voucher_id',
                'missing_with:voucher_id,amount,product_id',
                'integer',
                'min:1',
            ],
            'voucher_id' => [
                'required_without:reservation_id',
                'missing_with:reservation_id',
                'integer',
                'min:1',
            ],
            ...$this->checkoutPaymentRules(),
        ];
    }
}
