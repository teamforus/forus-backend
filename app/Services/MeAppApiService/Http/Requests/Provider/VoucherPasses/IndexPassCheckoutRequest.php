<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses;

class IndexPassCheckoutRequest extends CheckoutVoucherPassRequest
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
