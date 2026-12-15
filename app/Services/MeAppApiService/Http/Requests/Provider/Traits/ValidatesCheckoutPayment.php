<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Traits;

use App\Exceptions\AuthorizationJsonException;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;

trait ValidatesCheckoutPayment
{
    /**
     * @throws AuthorizationJsonException
     * @return void
     */
    public function throttlePayment(): void
    {
        $this->maxAttempts = 1;
        $this->decayMinutes = Config::get('forus.transactions.hard_limit') / 60;
        $this->throttleWithKey('to_many_attempts', $this, 'make_transaction', null, 403);
    }

    /**
     * @return array
     */
    protected function checkoutPaymentRules(): array
    {
        $extraRestrictions = $this->has('checkout_price') ? [] : ['missing_with:reservation_id'];

        return [
            'identity_id' => ['missing_with:reservation_id'],
            'voucher_pass_id' => ['missing_with:reservation_id'],
            'pass_id' => ['missing_with:reservation_id'],
            'product_id' => [
                'required_without_all:reservation_id,amount',
                'missing_with:reservation_id,amount',
                'integer',
                'min:1',
            ],
            'amount' => [
                'required_without_all:reservation_id,product_id',
                'missing_with:reservation_id,product_id',
                'numeric',
                'decimal:0,2',
                'min:0.02',
            ],
            'product_category_id' => [
                'bail',
                'required_with:amount',
                'missing_with:product_id,reservation_id',
                'integer',
                'min:1',
                Rule::exists('product_categories', 'id')
                    ->whereNull('parent_id')
                    ->whereNotIn('id', Config::get('forus.product_categories.disabled_top_categories', [])),
            ],
            'quote' => ['required_with:product_id', 'missing_with:amount,reservation_id', 'array'],
            'amount_extra' => [
                'sometimes',
                'missing_with:product_id',
                ...$extraRestrictions,
                'numeric',
                'decimal:0,2',
                'min:0.02',
                'max:' . Config::get('forus.transactions.max_amount_extra_cash'),
            ],
            'checkout_price' => [
                ...$this->checkoutPriceRule(),
                'missing_with:amount',
            ],
            'amount_extra_payment_method' => [
                'sometimes', 'required', 'string', Rule::enum(VoucherTransactionPaymentMethod::class),
                ...$extraRestrictions,
            ],
            'amount_external_payment_method' => [
                'sometimes', 'required', 'string', Rule::enum(VoucherTransactionPaymentMethod::class),
                'missing_with:amount',
            ],
            'amount_voucher' => ['missing'],
            'amount_external' => [
                ...$this->checkoutPriceRule(),
                'missing_with:amount,amount_extra,product_id',
            ],
            'note' => [
                'nullable',
                'string',
                'between:2,255',
            ],
        ];
    }
}
