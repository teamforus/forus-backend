<?php

namespace App\Rules;

use App\Models\Product;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

class ProductOriginalPriceRule implements DataAwareRule, ValidationRule
{
    public bool $implicit = true;

    private array $data = [];

    /**
     * @param Product|null $product
     */
    public function __construct(private readonly ?Product $product = null)
    {
    }

    /**
     * @param array $data
     * @return static
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param string $attribute
     * @param mixed $value
     * @param Closure $fail
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $priceType = Arr::get($this->data, 'price_type', $this->product?->price_type);
        $enabled = Arr::get($this->data, 'price_discounted', $this->product?->price_discounted ?? false);

        if ($priceType !== Product::PRICE_TYPE_REGULAR || !in_array($enabled, [true, 1, '1'], true)) {
            return;
        }

        $originalPrice = Arr::get($this->data, 'price_original', $this->product?->price_original);
        $sellingPrice = Arr::get($this->data, 'price', $this->product?->price);

        if ($originalPrice === null || $originalPrice === '') {
            $fail(trans('validation.required', ['attribute' => $attribute]));

            return;
        }

        if (is_numeric($originalPrice) && is_numeric($sellingPrice) &&
            round((float) $sellingPrice, 2) >= (float) $originalPrice) {
            $fail(trans('validation.gt.numeric', [
                'attribute' => $attribute, 'value' => $sellingPrice,
            ]));
        }
    }
}
