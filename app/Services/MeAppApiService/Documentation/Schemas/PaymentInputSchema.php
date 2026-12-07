<?php

namespace App\Services\MeAppApiService\Documentation\Schemas;

use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Illuminate\Support\Facades\Config;

class PaymentInputSchema extends ObjectType
{
    /**
     * @param bool $selectVoucher
     */
    public function __construct(private readonly bool $selectVoucher)
    {
        parent::__construct();
    }

    /**
     * @return array
     */
    public function serializeAs31(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $voucherId = $this->selectVoucher ? ['voucher_id'] : [];
        $method = ['type' => 'string', 'description' => 'A key from GET /api/mobile/provider/v1/payment-methods.'];
        $amount = [
            'anyOf' => [
                ['type' => 'number', 'minimum' => 0.02, 'multipleOf' => 0.01],
                [
                    'type' => 'string',
                    'pattern' => '^[+]?(?:0*[1-9][0-9]*(?:[.][0-9]{0,2})?|0*[.](?:[1-9][0-9]?|0[2-9]))$',
                ],
            ],
        ];
        $extraCash = $amount;
        $extraCash['anyOf'][0]['maximum'] = (float) Config::get('forus.transactions.max_amount_extra_cash');
        $checkoutAmount = $amount;
        $checkoutAmount['anyOf'][0]['minimum'] = 0;
        $checkoutAmount['anyOf'][0]['maximum'] = 99999999.99;
        $checkoutAmount['anyOf'][1]['pattern'] = '^[+]?(?:0*[0-9]{1,8}(?:[.][0-9]{0,2})?|[.][0-9]{1,2})$';

        $externalMethodRule = [
            'if' => [
                'required' => ['amount_external'],
                'properties' => ['amount_external' => ['not' => ['anyOf' => [
                    ['const' => 0], ['type' => 'string', 'pattern' => '^[+]?(?:0+(?:[.]0*)?|[.]0+)$'],
                ]]]],
            ],
            'then' => ['required' => ['amount_external_payment_method']],
            'else' => ['not' => ['required' => ['amount_external_payment_method']]],
        ];

        return [
            ...$this->extensionPropertiesToArray(),
            'type' => 'object',
            'properties' => [
                'organization_id' => $id,
                ...($this->selectVoucher ? ['voucher_id' => $id] : []),
                'reservation_id' => $id,
                'product_id' => $id,
                'product_category_id' => $id,
                'amount' => $amount,
                'amount_extra' => $extraCash,
                'amount_external' => $checkoutAmount,
                'amount_extra_payment_method' => $method,
                'amount_external_payment_method' => $method,
                'checkout_price' => $checkoutAmount,
                'note' => ['type' => ['string', 'null'], 'minLength' => 2, 'maxLength' => 255],
            ],
            'required' => ['organization_id'],
            'dependentRequired' => [
                'amount_extra' => ['amount_extra_payment_method'],
                'amount_extra_payment_method' => ['amount_extra'],
            ],
            'not' => $this->selectVoucher
                ? ['required' => ['payment_source']]
                : ['anyOf' => [['required' => ['voucher_id']], ['required' => ['payment_source']]]],
            'oneOf' => [
                [
                    'title' => 'Manual charge',
                    'description' => 'Charge a budget voucher for the entered amount and selected product category.',
                    'required' => [...$voucherId, 'amount', 'product_category_id'],
                    'not' => ['anyOf' => [
                        ['required' => ['product_id']], ['required' => ['reservation_id']],
                        ['required' => ['checkout_price']], ['required' => ['amount_external']],
                        ['required' => ['amount_external_payment_method']],
                    ]],
                ],
                [
                    'title' => 'Reservation redemption',
                    'description' => 'Send amount_external_payment_method when the saved external amount is positive.',
                    'required' => ['reservation_id'],
                    'not' => ['anyOf' => [
                        ['required' => ['voucher_id']], ['required' => ['amount']],
                        ['required' => ['product_id']], ['required' => ['amount_extra']],
                        ['required' => ['checkout_price']], ['required' => ['amount_external']],
                        ['required' => ['product_category_id']],
                    ]],
                ],
                [
                    'title' => 'Discount reservation redemption',
                    'description' => 'When checkout_price_required is true, confirm the quoted external amount.',
                    'required' => ['reservation_id', 'checkout_price', 'amount_external'],
                    'not' => ['anyOf' => [
                        ['required' => ['voucher_id']], ['required' => ['amount']], ['required' => ['product_id']],
                        ['required' => ['amount_extra']], ['required' => ['product_category_id']],
                    ]],
                    ...$externalMethodRule,
                ],
                [
                    'title' => 'Product purchase',
                    'description' => 'Send checkout_price for discount offers only. Confirm the quoted external '
                        . 'amount or voucher shortfall when positive.',
                    'required' => [...$voucherId, 'product_id'],
                    ...$externalMethodRule,
                    'not' => ['anyOf' => [
                        ['required' => ['amount']], ['required' => ['reservation_id']],
                        ['required' => ['product_category_id']],
                        ['required' => ['amount_extra', 'amount_external']],
                    ]],
                ],
            ],
        ];
    }
}
