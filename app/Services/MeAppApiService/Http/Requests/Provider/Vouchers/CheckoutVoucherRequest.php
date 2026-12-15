<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Vouchers;

use App\Http\Requests\BaseFormRequest;
use App\Modules\Voucher\Data\ProviderProductQuote;

class CheckoutVoucherRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'organization_id' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @param bool $required
     * @return array
     */
    protected function checkoutPriceRule(bool $required = false): array
    {
        return [
            ...($required ? [] : ['sometimes']),
            'required',
            'numeric',
            'decimal:0,2',
            'between:0,' . ProviderProductQuote::maxCheckoutPrice(),
        ];
    }
}
