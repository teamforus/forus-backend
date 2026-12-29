<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Vouchers;

class IndexVoucherCheckoutRequest extends CheckoutVoucherRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
        ];
    }
}
