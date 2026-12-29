<?php

namespace App\Http\Requests\Api\Platform\ProductReservations;

use App\Models\Product;

class ValidateProductReservationAddressRequest extends BaseProductReservationRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        $product = $this->getProduct();
        $includeAddress = !$product || $product->isReservationAddressFieldRequested();

        return [
            'product_id' => ['sometimes', ...$this->idRules()],
            ...$includeAddress ? $this->addressRules($product) : [],
        ];
    }

    /**
     * @return Product|null
     */
    private function getProduct(): ?Product
    {
        $id = filter_var($this->input('product_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : Product::find($id);
    }
}
