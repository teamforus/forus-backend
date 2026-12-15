<?php

namespace App\Services\MeAppApiService\Documentation\Schemas;

use App\Modules\Voucher\Data\ProviderProductQuote;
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

        $quotedAmount = ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]*)[.][0-9]{2}$'];
        $quoteFields = [
            'payment_source' => ['$ref' => '#/components/schemas/ProductPaymentSource'],
            'user_price' => $quotedAmount,
            'amount_voucher' => $quotedAmount,
            'amount_extra' => $quotedAmount,
            'amount_external' => [...$quotedAmount, 'type' => ['string', 'null']],
        ];

        $maximum = ProviderProductQuote::maxCheckoutPrice();
        $checkoutAmount = $amount;
        $checkoutAmount['anyOf'][0]['minimum'] = 0;
        $checkoutAmount['anyOf'][0]['maximum'] = $maximum;
        $checkoutAmount['anyOf'][1]['pattern'] = $this->checkoutAmountPattern($maximum);

        $reservationOverrides = [
            ['required' => ['identity_id']], ['required' => ['voucher_pass_id']], ['required' => ['pass_id']],
            ['required' => ['voucher_id']], ['required' => ['product_id']], ['required' => ['product_category_id']],
            ['required' => ['amount']], ['required' => ['quote']],
        ];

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
                'quote' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'properties' => $quoteFields,
                    'required' => array_keys($quoteFields),
                    'if' => ['properties' => ['payment_source' => ['const' => 'voucher']]],
                    'then' => ['properties' => ['amount_external' => ['type' => 'null']]],
                    'else' => ['properties' => [
                        'amount_voucher' => ['const' => '0.00'],
                        'amount_extra' => ['const' => '0.00'],
                        'amount_external' => ['type' => 'string'],
                    ]],
                ],
                'amount_extra' => $extraCash,
                'amount_external' => $checkoutAmount,
                'amount_extra_payment_method' => $method,
                'amount_external_payment_method' => $method,
                'checkout_price' => $checkoutAmount,
                'note' => ['type' => ['string', 'null'], 'minLength' => 2, 'maxLength' => 255],
            ],
            'required' => ['organization_id'],
            'if' => ['required' => ['product_id']],
            'then' => ['allOf' => [
                $this->quotePaymentMethodRule('amount_extra'),
                $this->quotePaymentMethodRule('amount_external'),
            ]],
            'else' => ['dependentRequired' => [
                'amount_extra' => ['amount_extra_payment_method'],
                'amount_extra_payment_method' => ['amount_extra'],
            ]],
            'not' => ['anyOf' => [
                ['required' => ['payment_source']],
                ['required' => ['amount_voucher']],
                ...($this->selectVoucher ? [] : [['required' => ['voucher_id']]]),
            ]],
            'oneOf' => [
                [
                    'title' => 'Manual charge',
                    'description' => 'Charge a budget voucher for the entered amount and selected product category.',
                    'required' => [...$voucherId, 'amount', 'product_category_id'],
                    'not' => ['anyOf' => [
                        ['required' => ['product_id']], ['required' => ['reservation_id']],
                        ['required' => ['quote']],
                        ['required' => ['checkout_price']], ['required' => ['amount_external']],
                        ['required' => ['amount_external_payment_method']],
                    ]],
                ],
                [
                    'title' => 'Known-price reservation',
                    'description' => 'Send amount_external_payment_method when the saved external amount is positive.',
                    'required' => ['reservation_id'],
                    'not' => ['anyOf' => [
                        ...$reservationOverrides,
                        ['required' => ['amount_extra']],
                        ['required' => ['checkout_price']], ['required' => ['amount_external']],
                    ]],
                ],
                [
                    'title' => 'Reservation priced at checkout and paid with a voucher',
                    'description' => 'Send the checkout price. Add amount_extra and its method for a shortfall.',
                    'required' => ['reservation_id', 'checkout_price'],
                    'not' => ['anyOf' => [
                        ...$reservationOverrides,
                        ['required' => ['amount_external']],
                        ['required' => ['amount_external_payment_method']],
                    ]],
                ],
                [
                    'title' => 'Reservation priced at checkout and paid externally',
                    'description' => 'Confirm amount_external even when zero. Send its method only if positive.',
                    'required' => ['reservation_id', 'checkout_price', 'amount_external'],
                    'not' => ['anyOf' => [...$reservationOverrides, ['required' => ['amount_extra']]]],
                    ...$externalMethodRule,
                ],
                [
                    'title' => 'Product purchase',
                    'description' => 'Return the quote unchanged. Send checkout_price for discount and informational '
                        . 'offers. Include the payment method separately for a positive collection.',
                    'required' => [...$voucherId, 'product_id', 'quote'],
                    'not' => ['anyOf' => [
                        ['required' => ['amount']], ['required' => ['reservation_id']],
                        ['required' => ['product_category_id']],
                        ['required' => ['amount_extra']], ['required' => ['amount_external']],
                    ]],
                ],
            ],
        ];
    }

    /**
     * @param string $amount
     * @return array
     */
    private function quotePaymentMethodRule(string $amount): array
    {
        $method = ['required' => [$amount . '_payment_method']];

        return [
            'if' => ['properties' => ['quote' => ['properties' => [$amount => ['enum' => [null, '0.00']]]]]],
            'then' => ['not' => $method],
            'else' => $method,
        ];
    }

    /**
     * OpenAPI applies maximum only to numbers. Decimal strings need the same upper bound.
     *
     * @param float $maximum
     * @return string
     */
    private function checkoutAmountPattern(float $maximum): string
    {
        [$euros, $cents] = explode('.', number_format($maximum, 2, '.', ''));
        $digits = strlen($euros);
        $lower = [];

        if ($digits > 1) {
            $lower[] = '[0-9]{1,' . ($digits - 1) . '}';
        }

        // any smaller whole euro amount permits all cent values
        foreach (str_split($euros) as $index => $digit) {
            if ($digit > 0) {
                $prefix = substr($euros, 0, $index) . '[0-' . ($digit - 1) . ']';
                $lower[] = $prefix . str_repeat('[0-9]', $digits - $index - 1);
            }
        }

        $fraction = $cents[0] . '[0-' . $cents[1] . ']?';

        if ($cents[0] > 0) {
            $fraction .= '|[0-' . ($cents[0] - 1) . '][0-9]?';
        }

        $patterns = $lower
            ? ['(?:' . implode('|', $lower) . ')(?:[.][0-9]{0,2})?', '[.][0-9]{1,2}']
            : ['[.](?:' . $fraction . ')'];

        $patterns[] = $euros . '(?:[.](?:' . $fraction . ')?)?';

        return '^[+]?0*(?:' . implode('|', $patterns) . ')$';
    }
}
