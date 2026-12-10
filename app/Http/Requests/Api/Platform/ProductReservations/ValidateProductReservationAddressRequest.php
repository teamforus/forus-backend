<?php

namespace App\Http\Requests\Api\Platform\ProductReservations;

class ValidateProductReservationAddressRequest extends StoreProductReservationRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'product_id' => [
                'sometimes',
                ...$this->idRules('product_id'),
            ],
            ...$this->addressRules($this->getProduct()),
        ];
    }
}
