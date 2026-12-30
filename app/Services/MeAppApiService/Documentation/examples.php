<?php

use App\Services\MeAppApiService\Http\Resources\MobileAnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;

/*
 * Put examples under 'shared', 'requester' or 'provider'. Each scope supports this layout:
 *
 * 'endpoints' => [
 *     'v1.vouchers.transactions.store' => [
 *         'request' => [
 *             'application/json' => [
 *                 'Budget payment' => [
 *                     'amount' => 2.5,
 *                     'organization_id' => 1,
 *                 ],
 *             ],
 *         ],
 *         'responses' => [
 *             422 => [
 *                 'application/json' => [
 *                     'Invalid input' => [
 *                         'message' => 'The given data was invalid.',
 *                     ],
 *                 ],
 *             ],
 *         ],
 *     ],
 * ],
 * 'schemas' => [
 *     'StoreVoucherTransactionRequest' => [
 *         'examples' => [
 *             'Product voucher' => (object) [],
 *         ],
 *         // These examples appear only on anyOf branches in the OpenAPI JSON export.
 *         'variants' => [
 *             'product_voucher' => [
 *                 'With note' => [
 *                     'note' => 'Example redemption',
 *                 ],
 *             ],
 *         ],
 *     ],
 * ],
 *
 * All sections are optional. Use the versioned route name without the mobile consumer prefix.
 * Choose a response status, media type, schema or named variant that exists in the generated API.
 *
 * Each example name maps directly to its payload. Use (object) [] for {} and [] for a JSON array.
 * A consumer entry replaces the shared example set for that target. An empty set clears its examples.
 */

$mediaUrl = 'https://api.example.org/storage/media';

$regularPrice = [
    'type' => 'regular',
    'value' => '€ 10,99',
];

$subsidizedPrice = [
    'type' => 'regular',
    'value' => '€ 5,-',
];

$regularFund = [
    'id' => 1,
    'name' => 'Mobility Fund',
    'logo' => null,
    'limit' => null,
    'user_price' => $regularPrice,
    'payment_source' => 'voucher',
    'checkout_price_required' => false,
    'external_payment_required' => false,
    'feature_scanning_enabled' => true,
    'feature_reservations_enabled' => false,
    'feature_reservation_extra_payments_enabled' => false,
    'end_at' => '2027-05-31',
    'end_at_locale' => '31 mei, 2027',
    'expire_at' => '2027-05-31',
    'expire_at_locale' => '31 mei, 2027',
];

$subsidizedFund = [
    ...$regularFund,
    'id' => 2,
    'name' => 'Bike Subsidy Fund',
    'limit' => 3,
    'end_at' => '2027-12-31',
    'end_at_locale' => '31 dec, 2027',
    'user_price' => $subsidizedPrice,
];

$externalBudgetFund = [
    ...$regularFund,
    'payment_source' => 'external',
    'external_payment_required' => true,
    'feature_scanning_enabled' => false,
    'feature_reservations_enabled' => true,
];

$externalSubsidizedFund = [
    ...$subsidizedFund,
    'payment_source' => 'external',
    'external_payment_required' => true,
    'feature_scanning_enabled' => false,
    'feature_reservations_enabled' => true,
];

$discountFund = [
    ...$regularFund,
    'checkout_price_required' => true,
    'feature_reservations_enabled' => true,
    'user_price' => ['type' => 'discount_percentage', 'value' => 'Korting: 20%'],
    'payment_source' => 'external',
];

$informationalFund = [
    ...$regularFund,
    'checkout_price_required' => true,
    'feature_reservations_enabled' => true,
    'user_price' => ['type' => 'informational', 'value' => 'Alleen in winkel'],
    'payment_source' => 'external',
];

$regularProduct = [
    'id' => 10,
    'name' => 'City bike day rental',
    'sold_out' => false,
    'organization_id' => 3,
    'alternative_text' => 'Blue city bike',
    'description_html' => '<p>City bike rental for one day.</p>',
    'info_duration' => 'One day',
    'info_when' => null,
    'info_where' => null,
    'info_more_info' => null,
    'info_attention' => null,
    'feature_scanning_enabled' => true,
    'feature_reservations_enabled' => false,
    'feature_reservation_extra_payments_enabled' => false,
    'bookmarked' => false,
    'user_price' => $regularPrice,
    'user_discount' => null,
    'photos' => [
        [
            'sizes' => [
                'thumbnail' => $mediaUrl . '/6cfc5a1be2d7493084a9d0b30782f1ce73f419620c5a8e44e4e553789312ac08.jpg',
                'small' => $mediaUrl . '/a4b79e180fcb6231b93615fe5803ac92223bd10c8ab5c073e19f4542c60d84ef.jpg',
                'large' => $mediaUrl . '/93d42bf2e8c901a6c5b8a18f307abc924de17f08a46b3d5962c4e119be523fd7.jpg',
            ],
        ],
        [
            'sizes' => [
                'thumbnail' => $mediaUrl . '/b16a4f8c2e970315fd201369c34a87752f61ce097e15ad683b40ac5d9812eb9a.jpg',
                'small' => $mediaUrl . '/82f10e5b7da921c364b01d32f9ac8457af988b1c18e635d20920bd8e75b19c43.jpg',
                'large' => $mediaUrl . '/3c78d19bf2e45c06a559819dee76c8ca81d4ef679654bf21a705573243dc0a19.jpg',
            ],
        ],
    ],
    'product_category' => null,
    'funds' => [$regularFund],
    'offices' => [],
    'organization' => [
        'id' => 3,
        'name' => 'City Bike Rentals',
        'email' => null,
        'phone' => null,
        'logo' => null,
        'business_type' => null,
    ],
    'expire_at' => '2027-05-31',
    'expire_at_locale' => '31 mei, 2027',
];

$voucherFund = [
    'id' => 1,
    'name' => 'Mobility Fund',
    'url_webshop' => 'https://webshop.example.org',
    'logo' => null,
    'organization' => [
        'id' => 8,
        'name' => 'Mobility Foundation',
        'email' => 'info@example.org',
        'phone' => null,
        'logo' => null,
    ],
];

$voucherProduct = [
    'id' => 10,
    'name' => 'City bike day rental',
    'description' => 'City bike rental for one day.',
    'price' => '10.00',
    'price_locale' => '€ 10,-',
    'organization_id' => 3,
    'photos' => [],
    'organization' => [
        'id' => 3,
        'name' => 'City Bike Rentals',
        'email' => 'info@example.org',
        'phone' => null,
        'logo' => null,
    ],
];

$childVoucher = [
    'id' => 42,
    'amount' => '10.00',
    'amount_locale' => '€ 10,-',
    'product' => [
        'id' => 10,
        'name' => 'City bike day rental',
        'organization_id' => 3,
    ],
    'created_at' => '2027-05-12 09:30:00',
    'created_at_locale' => '09:30 - 12 mei, 2027',
];

$budgetVoucher = [
    'id' => 41,
    'number' => '123456789',
    'expired' => false,
    'deactivated' => false,
    'external' => false,
    'address' => '0x8e31c681fe034192bdf63418012434215736cd21',
    'type' => 'regular',
    'used' => false,
    'amount' => '25.00',
    'amount_locale' => '€ 25,-',
    'product' => null,
    'offices' => [],
    'transactions' => [],
    'fund' => $voucherFund,
    'product_vouchers' => [$childVoucher],
    'last_active_day' => '2027-05-31',
    'last_active_day_locale' => '31 mei, 2027',
    'last_transaction_at' => null,
    'last_transaction_at_locale' => null,
    'expire_at' => '2027-05-31 00:00:00',
    'expire_at_locale' => '00:00 - 31 mei, 2027',
];

$voucherExamples = [
    'Budget voucher' => $budgetVoucher,
    'External voucher' => [
        ...$budgetVoucher,
        'external' => true,
        'address' => null,
        'product_vouchers' => [],
    ],
    'Product voucher' => [
        ...$budgetVoucher,
        'id' => $childVoucher['id'],
        'number' => '123456790',
        'address' => '0x372ca85fc4f1430390eca00cc2ee298d7bdc4712',
        'type' => 'product',
        'amount' => $childVoucher['amount'],
        'amount_locale' => $childVoucher['amount_locale'],
        'product' => $voucherProduct,
        'product_vouchers' => [],
    ],
];

$providerOrganization = [
    'id' => 3,
    'name' => 'City Bike Rentals',
    'logo' => null,
];

$providerVoucherFund = [
    'id' => 1,
    'name' => 'Mobility Fund',
    'state' => 'active',
    'organization' => $voucherFund['organization'],
    'logo' => null,
];

$creationTime = [
    'created_at' => '2027-05-12 09:30:00',
    'created_at_locale' => '09:30 - 12 mei, 2027',
];

$providerPayment = [
    'id' => 84,
    'organization_id' => 3,
    'product_id' => null,
    'state' => 'pending',
    'amount' => '10.00',
    'amount_locale' => '€ 10,-',
    'amount_extra' => '2.00',
    'amount_extra_locale' => '€ 2,-',
    'payment_source' => 'voucher',
    'amount_external' => null,
    'amount_external_locale' => null,
    'amount_extra_payment_method' => null,
    'amount_external_payment_method' => null,
    ...$creationTime,
];

$identityExamples = [
    'Signed-in user' => [
        'address' => '0x1234567890abcdef1234567890abcdef12345678',
        'email' => 'alex@example.org',
    ],
];

$categoryExamples = [
    'Learning and courses' => [
        'id' => 755053,
        'key' => 'learning-and-courses',
        'name' => 'Leren en cursussen',
        'parent_id' => null,
    ],
];

$fundExamples = [
    'Mobility Fund' => [
        'id' => 1,
        'name' => 'Mobility Fund',
    ],
];

$amountDiscount = ['type' => 'amount', 'value' => '€ 5,-'];

$productExamples = [
    'Product at regular price' => $regularProduct,
    'Regular product with a displayed discount' => [...$regularProduct, 'user_discount' => $amountDiscount],
    'Reserve a discount and pay the provider at checkout' => [
        ...$regularProduct,
        'feature_reservations_enabled' => true,
        'user_price' => $discountFund['user_price'],
        'funds' => [$discountFund],
    ],
    'Informational offer priced at checkout' => [
        ...$regularProduct,
        'id' => 15,
        'feature_reservations_enabled' => true,
        'user_price' => $informationalFund['user_price'],
        'funds' => [$informationalFund],
    ],
    'Product with a subsidized price' => [
        ...$regularProduct,
        'user_price' => $subsidizedPrice,
        'funds' => [$regularFund, $subsidizedFund],
    ],
    'Product paid directly to the provider' => [
        ...$regularProduct,
        'feature_scanning_enabled' => false,
        'feature_reservations_enabled' => true,
        'funds' => [$externalBudgetFund],
    ],
    'Product with a subsidy and direct requester payment' => [
        ...$regularProduct,
        'user_price' => $subsidizedPrice,
        'feature_scanning_enabled' => false,
        'feature_reservations_enabled' => true,
        'funds' => [$externalSubsidizedFund],
    ],
];

$providerExamples = [
    'Bicycle shop' => [
        'id' => 3,
        'name' => 'City Bike Rentals',
        'email' => 'info@example.org',
        'phone' => null,
        'logo' => null,
        'business_type' => [
            'id' => 530,
            'key' => 'bicycle-shop',
            'name' => 'Fietsenwinkel',
        ],
    ],
];

$demoPaymentExamples = [
    'Accepted demo payment' => [
        'id' => 12,
        'state' => 'accepted',
        ...$creationTime,
    ],
];

$checkoutVoucher = [
    'id' => 12,
    'fund' => ['id' => 1, 'name' => 'Mobility Fund', 'organization_name' => 'Mobility Foundation', 'logo' => null],
    'balance' => '16.50',
    'balance_locale' => '€ 16,50',
];

$checkoutSummaryExamples = [
    'Available actions' => [
        'id' => 1,
        'can_charge_amount' => true,
        'redeemable_reservations_count' => 2,
        'purchasable_products_count' => 7,
    ],
];

$checkoutReservationExamples = [
    'Redeemable reservation' => [
        'id' => 7, 'code' => '123456', 'product_id' => 10, 'product_name' => 'City bike day rental',
        'checkout_price_required' => false, 'price_type' => 'regular', 'price_discount' => '0.00',
        'payment_source' => 'external',
        'amount_external' => '29.00', 'amount_external_locale' => '€ 29,-',
        'product_photo' => $regularProduct['photos'][0],
        'fund_organization_name' => 'Gemeente Nijmegen',
        'first_name' => 'Sanne', 'last_name' => 'Jansen',
        'birth_date' => '1992-05-12', 'birth_date_locale' => '12 mei, 1992',
        'expire_at' => '2027-05-31', 'expire_at_locale' => '31 mei, 2027',
        ...$creationTime,
    ],
];

$checkoutReservationExamples['Discount reservation awaiting checkout price'] = [
    ...$checkoutReservationExamples['Redeemable reservation'],
    'id' => 9, 'product_id' => 14, 'product_name' => 'Bicycle repair',
    'checkout_price_required' => true, 'price_type' => 'discount_percentage', 'price_discount' => '20.00',
    'amount_external' => null, 'amount_external_locale' => null,
];

$checkoutReservationExamples['Voucher-funded fixed discount'] = [
    ...$checkoutReservationExamples['Discount reservation awaiting checkout price'],
    'id' => 10, 'product_id' => 16, 'payment_source' => 'voucher',
    'price_type' => 'discount_fixed', 'price_discount' => '15.00',
];

$checkoutReservationExamples['Informational reservation awaiting checkout price'] = [
    ...$checkoutReservationExamples['Redeemable reservation'],
    'id' => 14, 'product_id' => 15,
    'checkout_price_required' => true,
    'price_type' => 'informational',
    'amount_external' => null,
    'amount_external_locale' => null,
];

$voucherQuote = static fn (string $debit, string $extra = '0.00'): array => [
    'payment_source' => 'voucher',
    'user_price' => bcadd($debit, $extra, 2),
    'amount_voucher' => $debit,
    'amount_extra' => $extra,
    'amount_external' => null,
];

$externalQuote = static fn (string $amount): array => [
    'payment_source' => 'external',
    'user_price' => $amount,
    'amount_voucher' => '0.00',
    'amount_extra' => '0.00',
    'amount_external' => $amount,
];

$reservationQuoteExamples = [
    'Informational offer priced at €100 and paid externally' => [
        'quote' => $externalQuote('100.00'),
        'price_after_discount' => '100.00',
        'payment_source' => 'external',
        'user_price' => '100.00',
        'user_price_locale' => '€ 100,-',
        'amount_voucher' => '0.00',
        'amount_voucher_locale' => '€ 0,-',
        'amount_extra' => '0.00',
        'amount_extra_locale' => '€ 0,-',
        'amount_external' => '100.00',
        'amount_external_locale' => '€ 100,-',
    ],
    'Fixed discount of €15 covered by the voucher' => [
        'quote' => $voucherQuote('85.00'),
        'price_after_discount' => '85.00', 'payment_source' => 'voucher',
        'user_price' => '85.00', 'user_price_locale' => '€ 85,-',
        'amount_voucher' => '85.00', 'amount_voucher_locale' => '€ 85,-',
        'amount_extra' => '0.00', 'amount_extra_locale' => '€ 0,-',
        'amount_external' => null, 'amount_external_locale' => null,
    ],
    '20% discount with a €10 shortfall' => [
        'quote' => $voucherQuote('40.00', '10.00'),
        'price_after_discount' => '80.00', 'payment_source' => 'voucher',
        'user_price' => '50.00', 'user_price_locale' => '€ 50,-',
        'amount_voucher' => '40.00', 'amount_voucher_locale' => '€ 40,-',
        'amount_extra' => '10.00', 'amount_extra_locale' => '€ 10,-',
        'amount_external' => null, 'amount_external_locale' => null,
    ],
    '20% discount with external payment' => [
        'quote' => $externalQuote('50.00'),
        'price_after_discount' => '80.00', 'payment_source' => 'external',
        'user_price' => '50.00', 'user_price_locale' => '€ 50,-',
        'amount_voucher' => '0.00', 'amount_voucher_locale' => '€ 0,-',
        'amount_extra' => '0.00', 'amount_extra_locale' => '€ 0,-',
        'amount_external' => '50.00', 'amount_external_locale' => '€ 50,-',
    ],
    'Sponsor covers the full discounted price' => [
        'quote' => $externalQuote('0.00'),
        'price_after_discount' => '80.00', 'payment_source' => 'external',
        'user_price' => '0.00', 'user_price_locale' => '€ 0,-',
        'amount_voucher' => '0.00', 'amount_voucher_locale' => '€ 0,-',
        'amount_extra' => '0.00', 'amount_extra_locale' => '€ 0,-',
        'amount_external' => '0.00', 'amount_external_locale' => '€ 0,-',
    ],
];

$checkoutProductExamples = [
    'Informational offer priced at checkout' => [
        'id' => 15,
        'name' => 'City bike day rental',
        'price_type' => 'informational',
        'checkout_price_required' => true,
        'price' => '0.00',
        'price_locale' => 'Informatief',
        'photo' => null,
    ],
    'Available product' => [
        'id' => 10, 'name' => 'City bike day rental', 'price_type' => 'regular',
        'checkout_price_required' => false,
        'price' => '29.00', 'price_locale' => '€ 29,-', 'photo' => null,
    ],
    'Discount with a price entered at checkout' => [
        'id' => 14, 'name' => 'Bicycle repair', 'price_type' => 'discount_percentage',
        'checkout_price_required' => true,
        'price' => '0.00', 'price_locale' => '20% korting', 'photo' => null,
    ],
];

$checkoutVoucherChoiceExamples = [
    'Voucher with extra payment' => [
        ...$checkoutVoucher,
        'quote' => $voucherQuote('16.50', '12.50'),
        'type' => 'regular', 'user_price' => '29.00', 'user_price_locale' => '€ 29,-',
        'amount_voucher' => '16.50', 'amount_voucher_locale' => '€ 16,50',
        'amount_extra' => '12.50', 'amount_extra_locale' => '€ 12,50',
        'payment_source' => 'voucher', 'amount_external' => null, 'amount_external_locale' => null,
    ],
    'Externally paid offer' => [
        ...$checkoutVoucher,
        'quote' => $externalQuote('32.00'),
        'type' => 'regular', 'user_price' => '32.00', 'user_price_locale' => '€ 32,-',
        'amount_voucher' => '0.00', 'amount_voucher_locale' => '€ 0,-',
        'amount_extra' => '0.00', 'amount_extra_locale' => '€ 0,-',
        'payment_source' => 'external',
        'amount_external' => '32.00', 'amount_external_locale' => '€ 32,-',
    ],
];

$paymentMethodExamples = [
    'Cash' => ['key' => 'cash', 'name' => 'Cash'],
    'Card' => ['key' => 'card', 'name' => 'Card'],
    'Other' => ['key' => 'other', 'name' => 'Other'],
];

$employeePaymentExamples = [
    'Provider payment with a note' => [
        ...$providerPayment,
        'note' => 'Bike rental',
        'organization' => $providerOrganization,
        'product' => null,
        'fund' => [
            'id' => 1,
            'name' => 'Mobility Fund',
            'organization_id' => 8,
            'organization' => [
                'id' => 8,
                'name' => 'Mobility Foundation',
            ],
        ],
    ],
];

$employeePaymentExamples['External discount accepted without a reported price'] = [
    ...$employeePaymentExamples['Provider payment with a note'],
    'product_id' => 14,
    'product' => ['id' => 14, 'name' => 'Bicycle repair', 'organization_id' => 3, 'photos' => []],
    'amount' => '0.00',
    'amount_locale' => '€ 0,-',
    'amount_extra' => '0.00',
    'amount_extra_locale' => '€ 0,-',
    'state' => 'success',
    'payment_source' => 'external',
    'note' => null,
];

$providerPaymentExamples = [
    'Recorded provider payment' => [
        ...$providerPayment,
        'amount_extra_payment_method' => 'card',
        'state_locale' => 'In afwachting',
        'target' => 'provider',
    ],
];

$accessToken = str_repeat('0123456789abcdef0123', 10);
$qrAuthToken = str_repeat('5e6f', 16);
$authorizeTokenExamples = ['Approve a QR login' => ['auth_token' => $qrAuthToken]];
$updateDemoPaymentExamples = ['Accept a demo payment' => ['state' => 'accepted']];

$passPaymentExamples = [
    'Charge a budget voucher' => [
        'organization_id' => 3, 'voucher_id' => 12, 'amount' => '10.00', 'product_category_id' => 1,
        'note' => 'Receipt 1042',
    ],
    'Charge a budget voucher with an extra payment' => [
        'organization_id' => 3, 'voucher_id' => 12, 'amount' => '16.50', 'product_category_id' => 1,
        'amount_extra' => '12.50', 'amount_extra_payment_method' => 'card',
    ],
    'Redeem a reservation' => ['organization_id' => 3, 'reservation_id' => 8],
    'Redeem a reservation with an external payment' => [
        'organization_id' => 3, 'reservation_id' => 7, 'amount_external_payment_method' => 'card',
    ],
    'Redeem an informational reservation paid externally' => [
        'organization_id' => 3,
        'reservation_id' => 14,
        'checkout_price' => '100.00',
        'quote' => $externalQuote('100.00'),
        'amount_external_payment_method' => 'card',
    ],
    'Redeem an informational reservation at zero' => [
        'organization_id' => 3, 'reservation_id' => 14, 'checkout_price' => '0.00', 'quote' => $externalQuote('0.00'),
    ],
    'Redeem a fixed discount covered by the voucher' => [
        'organization_id' => 3, 'reservation_id' => 10, 'checkout_price' => '100.00',
        'quote' => $voucherQuote('85.00'),
    ],
    'Redeem a percentage discount with a voucher shortfall' => [
        'organization_id' => 3, 'reservation_id' => 11, 'checkout_price' => '100.00',
        'quote' => $voucherQuote('40.00', '10.00'), 'amount_extra_payment_method' => 'card',
    ],
    'Redeem a percentage discount with external payment' => [
        'organization_id' => 3, 'reservation_id' => 9, 'checkout_price' => '100.00',
        'quote' => $externalQuote('50.00'), 'amount_external_payment_method' => 'card',
    ],
    'Redeem a fully subsidized external discount' => [
        'organization_id' => 3, 'reservation_id' => 12, 'checkout_price' => '100.00', 'quote' => $externalQuote('0.00'),
    ],
    'Redeem an external discount at a zero checkout price' => [
        'organization_id' => 3, 'reservation_id' => 13, 'checkout_price' => '0.00', 'quote' => $externalQuote('0.00'),
    ],
    'Buy a free product' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 16, 'quote' => $voucherQuote('0.00'),
    ],
    'Buy a fixed-price product with a voucher' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 10, 'quote' => $voucherQuote('29.00'),
    ],
    'Buy a fixed-price product with a voucher shortfall' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 10,
        'quote' => $voucherQuote('16.50', '12.50'),
        'amount_extra_payment_method' => 'card',
    ],
    'Buy a fixed-price product with an external payment' => [
        'organization_id' => 3, 'voucher_id' => 13, 'product_id' => 10,
        'quote' => $externalQuote('29.00'), 'amount_external_payment_method' => 'card',
    ],
    'Buy a product with no external amount due' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 14,
        'checkout_price' => '0.00', 'quote' => $externalQuote('0.00'),
    ],
    'Buy a discount offer with a voucher' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 11,
        'checkout_price' => '40.00', 'quote' => $voucherQuote('32.00'),
    ],
    'Buy a discount offer with a voucher shortfall' => [
        'organization_id' => 3, 'voucher_id' => 13, 'product_id' => 11,
        'checkout_price' => '40.00', 'quote' => $voucherQuote('25.00', '7.00'),
        'amount_extra_payment_method' => 'card',
    ],
    'Buy a discount offer with an external payment' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 11,
        'checkout_price' => '40.00', 'quote' => $externalQuote('32.00'),
        'amount_external_payment_method' => 'cash',
    ],
    'Buy an informational offer with a voucher' => [
        'organization_id' => 3, 'voucher_id' => 12, 'product_id' => 15,
        'checkout_price' => '100.00', 'quote' => $voucherQuote('100.00'),
    ],
    'Buy an informational offer with a €40 shortfall' => [
        'organization_id' => 3,
        'voucher_id' => 13,
        'product_id' => 15,
        'checkout_price' => '100.00',
        'quote' => $voucherQuote('60.00', '40.00'),
        'amount_extra_payment_method' => 'card',
    ],
    'Buy an informational offer paid externally' => [
        'organization_id' => 3,
        'voucher_id' => 14,
        'product_id' => 15,
        'checkout_price' => '100.00',
        'quote' => $externalQuote('100.00'),
        'amount_external_payment_method' => 'cash',
    ],
];

$directPaymentExamples = array_map(
    static fn (array $example) => Arr::except($example, ['voucher_id']),
    $passPaymentExamples,
);

$inlineResponse = static fn (array $examples, int $status = 200): array => [
    $status => [
        'application/json' => $examples,
    ],
];

$invalidSplit = [
    'Reservation payment cannot be split' => [
        'message' => trans('validation.header', [], 'nl'),
        'errors' => ['checkout_price' => [trans('voucher_pass::validation.invalid_payment_split', [], 'nl')]],
    ],
];

$paymentValidationResponse = $inlineResponse([
    ...$invalidSplit,
    'Product or reservation quote changed' => [
        'message' => trans('validation.header', [], 'nl'),
        'errors' => ['quote' => [trans('voucher_pass::validation.product_quote_changed', [], 'nl')]],
    ],
], status: 422);

$pass = [
    'id' => 12,
    'fund_ids' => [7, 9],
    'state' => 'active',
    'state_locale' => 'Active',
    'label' => 'Family pass',
    'can_deactivate' => true,
    'can_reactivate' => false,
    'how_it_works_html' => '<p>Show your pass to the provider at checkout.</p>',
    'style' => [
        'background_color' => '#1600B8',
        'text_color' => '#FFFFFF',
        'label_background_color' => '#FF5A20',
        'label_text_color' => '#000000',
    ],
    'code' => '0123-4567-89AB-CDEF',
    'access_type' => 'owned',
    'owner_name' => 'Alex Example',
    'owner_birth_date' => '1990-05-12',
    'owner_birth_date_locale' => '12 mei, 1990',
    'owner_municipality_code' => '0363',
    'organization' => [
        'id' => 8,
        'name' => 'Mobility Foundation',
        'email' => 'support@example.org',
        'phone' => null,
        'logo' => null,
    ],
    ...$creationTime,
];

$passExamples = [
    'Your pass' => $pass,
    'Pass without covered funds' => [...$pass, 'fund_ids' => []],
    'Pass shared with you' => [...$pass, 'access_type' => 'shared', 'can_deactivate' => false],
    'Pass deactivated by you' => [
        ...$pass,
        'state' => 'deactivated',
        'state_locale' => 'Deactivated',
        'code' => null,
        'can_deactivate' => false,
        'can_reactivate' => true,
    ],
];

$passVoucherExamples = [
    'Budget voucher' => array_diff_key($budgetVoucher, [
        'address' => true,
        'offices' => true,
        'transactions' => true,
        'product_vouchers' => true,
    ]),
];

$passTransaction = [
    'id' => 84,
    'address' => '0x1234567890abcdef1234567890abcdef12345678',
    'organization_id' => 3,
    'product_id' => null,
    'state' => 'success',
    'state_locale' => 'Voltooid',
    'target' => 'provider',
    'target_locale' => 'Aanbieder',
    'direction' => 'outgoing',
    'amount' => '5.00',
    'amount_locale' => '€ 5,-',
    'amount_extra_cash' => '0.00',
    'amount_extra_cash_locale' => '€ 0,-',
    'organization' => $providerOrganization,
    'product' => null,
    'fund' => ['id' => 1, 'name' => 'Mobility Fund'],
    ...$creationTime,
    'transfer_at' => null,
    'transfer_at_locale' => null,
];

$voucherTransactionExamples = [
    'Payment to a provider' => [...$passTransaction, 'reimbursement' => null],
];

$passReservation = [
    'id' => 42,
    'code' => '78421226',
    'price_voucher_locale' => '€ 29,00',
    'external_price_locale' => null,
    'amount_extra_locale' => null,
    'state' => 'pending',
    'state_locale' => 'In afwachting',
    'expired' => false,
    'product' => [
        'id' => 9,
        'name' => 'Fietsslot',
        'photo' => null,
        'organization' => ['id' => 3, 'name' => 'Fietsmaatjes'],
    ],
    'fund' => ['id' => 7, 'name' => 'Gelrepas'],
    ...$creationTime,
];

$passReservationExamples = [
    'Owned pass' => $passReservation,
    'Shared pass' => $passReservation,
    'Expired pending reservation' => [...$passReservation, 'expired' => true],
    'Informational reservation awaiting checkout price' => [
        ...$passReservation,
        'price_voucher_locale' => 'Informatief',
    ],
    'Discount accepted without a reported price' => [
        ...$passReservation,
        'state' => 'accepted',
        'state_locale' => 'Geaccepteerd',
        'price_voucher_locale' => 'Korting: 20%',
    ],
    'Discount with a confirmed zero external amount' => [
        ...$passReservation,
        'state' => 'accepted',
        'state_locale' => 'Geaccepteerd',
        'price_voucher_locale' => 'Korting: € 5,-',
        'external_price_locale' => '€ 0,-',
    ],
    'Paid directly to the provider' => [...$passReservation, 'external_price_locale' => '€ 29,00'],
    'Voucher with extra payment' => [...$passReservation, 'amount_extra_locale' => '€ 5,00'],
];

$ownerDeactivationExamples = [
    'Deactivate your pass' => ['deactivated_by_owner' => true],
    'Reactivate your pass' => ['deactivated_by_owner' => false],
];

$passTransactionExamples = [
    'Requester payment' => $passTransaction,
    'Amount hidden' => [...$passTransaction, 'amount' => null, 'amount_locale' => null],
    'Extra payment covering the voucher shortfall' => [
        ...$passTransaction,
        'amount' => '0.00',
        'amount_locale' => '€ 0,-',
        'amount_extra_cash' => '10.00',
        'amount_extra_cash_locale' => '€ 10,-',
    ],
];

$detailResponse = static function (array $examples, array $overrides = [], int $status = 200): array {
    return [
        $status => [
            'application/json' => array_map(static fn (array $row) => [
                'data' => [...$row, ...$overrides],
            ], $examples),
        ],
    ];
};

$reservationQuoteResponses = $detailResponse($reservationQuoteExamples) + $inlineResponse($invalidSplit, status: 422);

$pageResponse = static function (
    array $examples,
    int $perPage = 15,
    array $metaByExample = [],
    ?string $emptyExample = null,
): array {
    $pages = [];

    $items = array_map(static fn (array $row) => [$row], $examples);

    if ($emptyExample !== null) {
        $items[$emptyExample] = [];
    }

    foreach ($items as $name => $rows) {
        $page = new LengthAwarePaginator($rows, count($rows), $perPage, 1);
        $pages[$name] = (new MobileAnonymousResourceCollection($page, JsonResource::class))
            ->additional(['meta' => $metaByExample[$name] ?? []])
            ->response()
            ->getData(true);
    }

    return [
        200 => [
            'application/json' => $pages,
        ],
    ];
};

$emailSignInExamples = ['Start email sign-in' => ['email' => 'alex@example.org']];
$registerPushExamples = ['Register a device token' => ['id' => 'example-device-push-token']];
$deletePushExamples = ['Remove a device token' => ['id' => 'example-device-push-token']];

$voucherFilterExamples = [
    'Active budget vouchers for selected funds' => ['archived' => 0, 'type' => 'regular', 'fund_ids' => [1, 2]],
    'Archived product vouchers' => ['archived' => 1, 'type' => 'product'],
];

$transactionFilterExamples = [
    'Outgoing payments in a date range' => ['direction' => 'outgoing', 'from' => '2026-11-01', 'to' => '2026-11-30'],
    'Largest credits first' => ['direction' => 'incoming', 'order_by' => 'amount', 'order_dir' => 'desc'],
];

return [
    'shared' => [
        'endpoints' => [
            'v1.identity.store' => [
                'request' => ['application/json' => $emailSignInExamples],
            ],
            'v1.devices.register-push' => [
                'request' => ['application/json' => $registerPushExamples],
            ],
            'v1.devices.delete-push' => [
                'request' => ['application/json' => $deletePushExamples],
            ],
            'v1.status' => [
                'responses' => $inlineResponse([
                    'API available' => [
                        'success' => true,
                    ],
                ]),
            ],
            'v1.identity.proxy.destroy' => [
                'responses' => $inlineResponse([
                    'Signed out' => ['success' => true],
                ]),
            ],
            'v1.identity.proxy.code' => [
                'responses' => $inlineResponse([
                    'PIN login request' => [
                        'access_token' => $accessToken,
                        'auth_code' => 483721,
                    ],
                ], 201),
            ],
            'v1.identity.proxy.check-token' => [
                'responses' => $inlineResponse([
                    'Pending token' => [
                        'message' => 'pending',
                    ],
                    'Active token' => [
                        'message' => 'active',
                    ],
                    'Invalid token' => [
                        'message' => 'invalid',
                    ],
                ]),
            ],
            'v1.identity.proxy.review-exchange' => [
                'request' => ['application/json' => [
                    'Reviewer sign-in' => ['email' => 'reviewer@example.org', 'password' => 'example-password'],
                ]],
                'responses' => $inlineResponse(['Reviewer session' => ['access_token' => $accessToken]])
                    + $inlineResponse(['Invalid credentials' => ['message' => trans('auth.failed', [], 'nl')]], 401),
            ],
            'v1.identity.proxy.email.exchange' => [
                'responses' => $inlineResponse([
                    'Exchanged token' => [
                        'access_token' => $accessToken,
                    ],
                ]),
            ],
            'v1.identity.proxy.confirmation.exchange' => [
                'responses' => $inlineResponse([
                    'Exchanged token' => [
                        'access_token' => $accessToken,
                    ],
                ]),
            ],
            'v1.identity.show' => [
                'responses' => $detailResponse($identityExamples),
            ],
        ],
        'schemas' => [
            'IdentityStoreRequest' => ['examples' => $emailSignInExamples],
            'RegisterDevicePushRequest' => ['examples' => $registerPushExamples],
            'DeleteDevicePushRequest' => ['examples' => $deletePushExamples],
            'IdentityResource' => [
                'examples' => $identityExamples,
            ],
            'MediaSmallResource' => [
                'examples' => [
                    'Product photo' => $regularProduct['photos'][0],
                ],
            ],
            'ProductCategoryResource' => [
                'examples' => $categoryExamples,
            ],
        ],
    ],
    'requester' => [
        'endpoints' => [
            'v1.vouchers.send-email' => [
                'responses' => $inlineResponse([
                    'Voucher emailed' => [],
                ]),
            ],
            'v1.funds.index' => [
                'responses' => $pageResponse($fundExamples),
            ],
            'v1.product-categories.index' => [
                'responses' => $pageResponse($categoryExamples),
            ],
            'v1.products.index' => [
                'responses' => $pageResponse(
                    $productExamples,
                    metaByExample: [
                        'Product at regular price' => ['price_max' => '10.99'],
                        'Regular product with a displayed discount' => ['price_max' => '10.99'],
                        'Reserve a discount and pay the provider at checkout' => ['price_max' => '0.00'],
                        'Informational offer priced at checkout' => ['price_max' => '0.00'],
                        'Product with a subsidized price' => ['price_max' => '5.00'],
                        'Product paid directly to the provider' => ['price_max' => '10.99'],
                        'Product with a subsidy and direct requester payment' => ['price_max' => '5.00'],
                    ],
                ),
            ],
            'v1.products.show' => [
                'responses' => $detailResponse($productExamples),
            ],
            'v1.products.bookmark' => [
                'responses' => $detailResponse($productExamples, ['bookmarked' => true]),
            ],
            'v1.products.remove-bookmark' => [
                'responses' => $detailResponse($productExamples, ['bookmarked' => false]),
            ],
            'v1.providers.index' => [
                'responses' => $pageResponse($providerExamples),
            ],
            'v1.vouchers.index' => [
                'responses' => $pageResponse($voucherExamples, perPage: 1000),
            ],
            'v1.voucher-passes.index' => [
                'responses' => $pageResponse($passExamples, emptyExample: 'No passes'),
            ],
            'v1.voucher-passes.show' => [
                'responses' => $detailResponse($passExamples),
            ],
            'v1.voucher-passes.owner-deactivation' => [
                'request' => ['application/json' => $ownerDeactivationExamples],
                'responses' => $detailResponse([
                    'Deactivated' => $passExamples['Pass deactivated by you'],
                    'Reactivated' => $pass,
                ]),
            ],
            'v1.voucher-passes.vouchers' => [
                'responses' => $pageResponse($passVoucherExamples, emptyExample: 'No vouchers'),
            ],
            'v1.voucher-passes.transactions' => [
                'responses' => $pageResponse($passTransactionExamples, perPage: 10, emptyExample: 'No transactions'),
            ],
            'v1.voucher-passes.reservations' => [
                'responses' => $pageResponse($passReservationExamples, emptyExample: 'No reservations'),
            ],
            'v1.vouchers.transactions' => [
                'responses' => $pageResponse($voucherTransactionExamples, emptyExample: 'No transactions'),
            ],
            'v1.vouchers.show' => [
                'responses' => $detailResponse($voucherExamples),
            ],
        ],
        'schemas' => [
            'UpdateOwnerDeactivationRequest' => ['examples' => $ownerDeactivationExamples],
            'IdentityAuthorizationEmailRedirectRequest' => [
                'examples' => ['Open a requester sign-in link' => [
                    'client_type' => Config::get('me-app-api.requester.client_types.0'),
                    'implementation_key' => Config::get('me-app-api.requester.client_keys.0'),
                ]],
            ],
            'OrganizationResource' => [
                'examples' => [
                    'Product provider' => [
                        'id' => 3,
                        'name' => 'City Bike Rentals',
                        'email' => 'info@example.org',
                        'phone' => null,
                        'logo' => null,
                    ],
                ],
            ],
            'IndexFundsRequest' => [
                'examples' => [
                    'Funds with approved providers' => ['has_providers' => 1],
                    'Funds in your wallet' => ['in_wallet' => 1],
                ],
            ],
            'IndexProductCategoriesRequest' => [
                'examples' => ['Categories with available offers' => ['used' => 1]],
            ],
            'IndexProvidersRequest' => [
                'examples' => ['Find a provider by name' => ['q' => 'City Bike Rentals']],
            ],
            'IndexProductsRequest' => [
                'examples' => [
                    'Offers by fund and category' => ['fund_ids' => [1], 'product_category_ids' => [755053]],
                    'Nearby offers' => ['postcode' => '6811AB', 'distance' => 10],
                    'Favorites by price' => ['bookmarked' => 1, 'order_by' => 'price', 'order_dir' => 'asc'],
                ],
            ],
            'IndexVoucherPassesRequest' => [
                'examples' => [
                    'Active passes' => ['state' => 'active'],
                    'Deactivated passes' => ['state' => 'deactivated'],
                ],
            ],
            'IndexVoucherPassVouchersRequest' => ['examples' => $voucherFilterExamples],
            'IndexVouchersRequest' => ['examples' => $voucherFilterExamples],
            'IndexVoucherTransactionsRequest' => ['examples' => $transactionFilterExamples],
            'IndexVoucherPassTransactionsRequest' => [
                'examples' => [
                    ...$transactionFilterExamples,
                    'Payments for one voucher on the pass' => ['voucher_id' => 12],
                    'Transactions across selected funds' => ['fund_ids' => [1, 2]],
                ],
            ],
            'BusinessTypeResource' => [
                'examples' => [
                    'Bicycle shop' => [
                        'id' => 530,
                        'key' => 'bicycle-shop',
                        'name' => 'Fietsenwinkel',
                    ],
                ],
            ],
            'FundResource' => [
                'examples' => $fundExamples,
            ],
            'OfficeScheduleResource' => [
                'examples' => [
                    'Monday opening hours' => [
                        'id' => 12,
                        'office_id' => 3,
                        'week_day' => 0,
                        'start_time' => '09:00',
                        'end_time' => '17:30',
                    ],
                ],
            ],
            'ProductResource' => [
                'examples' => $productExamples,
            ],
            'ProductFundResource' => [
                'examples' => [
                    'No per-person limit' => $regularFund,
                    'Zero per-person limit' => [...$regularFund, 'limit' => 0],
                    'Informational offer priced at checkout' => $informationalFund,
                    'Discount paid directly to the provider' => $discountFund,
                    'Discount paid from voucher balance' => [...$discountFund, 'payment_source' => 'voucher'],
                    'Three per person, product expires before the fund ends' => $subsidizedFund,
                    'External payment with a budget approval' => $externalBudgetFund,
                    'External payment with a subsidy approval' => $externalSubsidizedFund,
                ],
            ],
            'ProductOfficeResource' => [
                'examples' => [
                    'Bike rental office' => [
                        'id' => 7,
                        'organization_id' => 3,
                        'address' => 'Stationsstraat 12, Arnhem',
                        'phone' => null,
                        'lat' => '51.9843',
                        'lon' => '5.9001',
                        'photo' => null,
                    ],
                ],
            ],
            'ProductUserDiscountResource' => [
                'examples' => [
                    'Discount shown as an amount' => $amountDiscount,
                    'Discount shown as a percentage' => ['type' => 'percentage', 'value' => '20%'],
                ],
            ],
            'ProductUserPriceResource' => [
                'examples' => [
                    'Free' => [
                        'type' => 'free',
                        'value' => 'Gratis',
                    ],
                    'Regular price' => $regularPrice,
                    'Regular price with subsidy' => $subsidizedPrice,
                    'Informational' => [
                        'type' => 'informational',
                        'value' => 'Alleen in winkel',
                    ],
                    'Fixed discount' => [
                        'type' => 'discount_fixed',
                        'value' => 'Korting: € 5,-',
                    ],
                    'Percentage discount' => [
                        'type' => 'discount_percentage',
                        'value' => 'Korting: 20%',
                    ],
                ],
            ],
            'ProviderResource' => [
                'examples' => $providerExamples,
            ],
            'VoucherFundResource' => [
                'examples' => [
                    'Budget voucher fund' => $voucherFund,
                ],
            ],
            'VoucherOfficeResource' => [
                'examples' => [
                    'Bike rental office with Monday opening hours' => [
                        'id' => 7,
                        'organization_id' => 3,
                        'address' => 'Stationsstraat 12, Arnhem',
                        'phone' => null,
                        'lon' => '5.9001',
                        'lat' => '51.9843',
                        'postcode' => '6811 AB',
                        'postcode_number' => '6811',
                        'postcode_addition' => 'AB',
                        'photo' => null,
                        'organization' => [
                            'id' => 3,
                            'name' => 'City Bike Rentals',
                            'email' => 'info@example.org',
                            'phone' => null,
                            'logo' => null,
                        ],
                        'schedule' => [
                            [
                                'id' => 12,
                                'office_id' => 7,
                                'week_day' => 0,
                                'start_time' => '09:00',
                                'end_time' => '17:30',
                            ],
                        ],
                    ],
                ],
            ],
            'VoucherProductResource' => [
                'examples' => [
                    'City bike day rental' => $voucherProduct,
                ],
            ],
            'VoucherProductVoucherResource' => [
                'examples' => [
                    'City bike rental voucher' => $childVoucher,
                ],
            ],
            'VoucherPassResource' => [
                'examples' => $passExamples,
            ],
            'VoucherPassVoucherResource' => [
                'examples' => $passVoucherExamples,
            ],
            'VoucherPassTransactionResource' => [
                'examples' => $passTransactionExamples,
            ],
            'VoucherPassReservationResource' => [
                'examples' => $passReservationExamples,
            ],
            'VoucherResource' => [
                'examples' => $voucherExamples,
            ],
            'VoucherTransactionResource' => [
                'examples' => $voucherTransactionExamples,
            ],
        ],
    ],
    'provider' => [
        'endpoints' => [
            'v1.voucher-passes.budget-vouchers.index' => [
                'responses' => $pageResponse(['Budget voucher' => $checkoutVoucher]),
            ],
            'v1.voucher-passes.reservations.quote' => ['responses' => $reservationQuoteResponses],
            'v1.voucher-passes.reservations.index' => [
                'responses' => $pageResponse($checkoutReservationExamples),
            ],
            'v1.voucher-passes.products.index' => [
                'responses' => $pageResponse($checkoutProductExamples),
            ],
            'v1.voucher-passes.products.vouchers.index' => [
                'responses' => $pageResponse($checkoutVoucherChoiceExamples),
            ],
            'v1.voucher-passes.show' => [
                'responses' => $detailResponse($checkoutSummaryExamples),
            ],
            'v1.voucher-passes.transactions.store' => [
                'request' => ['application/json' => $passPaymentExamples],
                'responses' => $detailResponse([
                    'Voucher shortfall paid by card' => [
                        ...$providerPayment, 'state_locale' => 'In afwachting', 'target' => 'provider',
                        'amount_extra_payment_method' => 'card',
                    ],
                    'External payment' => [
                        ...$providerPayment, 'product_id' => 11, 'state' => 'success', 'state_locale' => 'Voltooid',
                        'target' => 'provider', 'amount' => '0.00', 'amount_locale' => '€ 0,-',
                        'amount_extra' => '0.00', 'amount_extra_locale' => '€ 0,-',
                        'payment_source' => 'external',
                        'amount_external' => '32.00', 'amount_external_locale' => '€ 32,-',
                        'amount_external_payment_method' => 'cash',
                    ],
                ], status: 201) + $paymentValidationResponse,
            ],

            'v1.organizations.index' => [
                'responses' => $inlineResponse([
                    'Available organizations' => ['data' => [$providerOrganization]],
                    'No available organizations' => ['data' => []],
                ]),
            ],
            'v1.identity.proxy.token' => [
                'responses' => $inlineResponse([
                    'QR login request' => [
                        'access_token' => $accessToken,
                        'auth_token' => $qrAuthToken,
                    ],
                ], 201),
            ],
            'v1.identity.proxy.authorize.token' => [
                'request' => ['application/json' => $authorizeTokenExamples],
                'responses' => $inlineResponse([
                    'QR login approved' => [
                        'success' => true,
                    ],
                ]),
            ],
            'v1.demo.transactions.update' => [
                'request' => ['application/json' => $updateDemoPaymentExamples],
                'responses' => $detailResponse($demoPaymentExamples),
            ],
            'v1.payment-methods.index' => [
                'responses' => $inlineResponse([
                    'Available payment methods' => ['data' => array_values($paymentMethodExamples)],
                ]),
            ],
            'v1.product-categories.index' => [
                'responses' => $pageResponse($categoryExamples),
            ],
            'v1.transactions.index' => [
                'responses' => $pageResponse($employeePaymentExamples),
            ],
            'v1.vouchers.show' => [
                'responses' => $detailResponse([
                    'Budget voucher' => [
                        ...$checkoutVoucher,
                        'fund' => $providerVoucherFund,
                        'type' => 'regular',
                        'can_charge_amount' => true,
                        'redeemable_reservations_count' => 1,
                        'purchasable_products_count' => 2,
                        'product' => null,
                        'reservation_id' => null,
                    ],
                ]),
            ],
            'v1.vouchers.products.index' => [
                'responses' => $pageResponse($checkoutProductExamples),
            ],
            'v1.vouchers.reservations.quote' => ['responses' => $reservationQuoteResponses],
            'v1.vouchers.reservations.index' => [
                'responses' => $pageResponse($checkoutReservationExamples),
            ],
            'v1.vouchers.products.quote' => [
                'responses' => $detailResponse(array_map(static fn (array $choice) => array_diff_key(
                    $choice,
                    $checkoutVoucher,
                    ['type' => true],
                ), $checkoutVoucherChoiceExamples)),
            ],
            'v1.vouchers.transactions.store' => [
                'request' => ['application/json' => $directPaymentExamples],
                'responses' => $detailResponse($providerPaymentExamples, status: 201) + $paymentValidationResponse,
            ],
        ],
        'schemas' => [
            'VoucherPassResource' => [
                'examples' => $checkoutSummaryExamples,
            ],
            'PaymentQuoteResource' => [
                'examples' => [
                    'Voucher with a shortfall' => $voucherQuote('40.00', '10.00'),
                    'External payment' => $externalQuote('50.00'),
                ],
            ],
            'ReservationQuoteResource' => [
                'examples' => $reservationQuoteExamples,
            ],
            'PassReservationResource' => [
                'examples' => $checkoutReservationExamples,
            ],
            'PassProductResource' => [
                'examples' => $checkoutProductExamples,
            ],
            'PassProductVoucherChoiceResource' => [
                'examples' => $checkoutVoucherChoiceExamples,
            ],
            'PassBudgetVoucherResource' => [
                'examples' => ['Budget voucher' => $checkoutVoucher],
            ],
            'PaymentMethodResource' => [
                'examples' => $paymentMethodExamples,
            ],
            'ProviderOrganizationResource' => [
                'examples' => ['Provider organization' => $providerOrganization],
            ],
            'DemoTransactionResource' => [
                'examples' => $demoPaymentExamples,
            ],
            'ProviderVoucherTransactionEmployeeResource' => [
                'examples' => $employeePaymentExamples,
            ],
            'VoucherTransactionResource' => [
                'examples' => $providerPaymentExamples,
            ],
            'IdentityAuthorizationEmailRedirectRequest' => [
                'examples' => ['Open a provider sign-in link' => [
                    'client_type' => Config::get('me-app-api.provider.client_types.0'),
                    'implementation_key' => Config::get('me-app-api.provider.client_keys.0'),
                ]],
            ],
            'IdentityAuthorizeTokenRequest' => [
                'examples' => $authorizeTokenExamples,
            ],
            'UpdateTransactionRequest' => [
                'examples' => $updateDemoPaymentExamples,
            ],
            'StorePassTransactionRequest' => [
                'examples' => $passPaymentExamples,
            ],
            'CheckoutVoucherPassRequest' => [
                'examples' => ['Scan a pass' => ['organization_id' => 3]],
            ],
            'IndexPassCheckoutRequest' => [
                'examples' => ['First page' => ['organization_id' => 3, 'page' => 1, 'per_page' => 10]],
            ],
            'IndexPassProductVoucherChoicesRequest' => [
                'examples' => [
                    'Fixed price' => ['organization_id' => 3],
                    'Discount offer' => ['organization_id' => 3, 'checkout_price' => 40],
                    'Informational offer' => ['organization_id' => 3, 'checkout_price' => 100],
                ],
            ],
            'IndexProductCategoriesRequest' => [
                'examples' => ['First page of categories' => ['page' => 1, 'per_page' => 10]],
            ],
            'IndexVoucherCheckoutRequest' => [
                'examples' => ['First page' => ['organization_id' => 3, 'page' => 1]],
            ],
            'QuoteReservationRequest' => [
                'examples' => [
                    'Informational reservation' => ['organization_id' => 3, 'checkout_price' => 100],
                    'Confirmed zero price' => ['organization_id' => 3, 'checkout_price' => 0],
                ],
            ],
            'QuoteVoucherProductRequest' => [
                'examples' => [
                    'Fixed price' => ['organization_id' => 3],
                    'Discount offer' => ['organization_id' => 3, 'checkout_price' => 40],
                    'Informational offer' => ['organization_id' => 3, 'checkout_price' => 100],
                ],
            ],
            'IndexTransactionsRequest' => [
                'examples' => [
                    'Organization transactions' => ['organization_id' => 3],
                    'Pending transactions in November' => [
                        'organization_id' => 3, 'state' => 'pending', 'from' => '2026-11-01', 'to' => '2026-11-30',
                    ],
                ],
            ],
            'StoreVoucherTransactionRequest' => [
                'examples' => $directPaymentExamples,
            ],
        ],
    ],
];
