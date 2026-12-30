<?php

use Illuminate\Support\Arr;

/*
 * Put documentation text under 'shared', 'requester' or 'provider'.
 * Each scope supports the following keys. The examples use provider payment and email authentication.
 *
 * 'info' => [
 *     'title' => 'Provider API',
 *     'description' => 'API for the provider app.',
 * ],
 * 'fragments' => [
 *     'token_state' => 'the login token is expired or no longer pending',
 * ],
 * 'parameters' => [
 *     'header' => [
 *         'Client-Type' => 'Client type used by the app.',
 *     ],
 * ],
 * 'responses' => [
 *     429 => [
 *         'description' => 'Too many requests.',
 *     ],
 * ],
 * 'response_headers' => [
 *     'Retry-After' => 'Seconds to wait before trying again.',
 * ],
 * 'endpoints' => [
 *     'v1.vouchers.transactions.store' => [
 *         'summary' => 'Create a voucher payment.',
 *         'description' => 'Redeem a voucher for an amount or a product.',
 *         'parameters' => [
 *             'path' => [
 *                 'voucher_address_or_physical_code' => 'Voucher address or physical card code.',
 *             ],
 *         ],
 *         'request' => [
 *             'description' => 'Choose the payment variant for the voucher.',
 *             'fields' => [
 *                 'amount' => 'Amount to charge to the budget voucher.',
 *             ],
 *         ],
 *         'responses' => [
 *             422 => [
 *                 'description' => 'Invalid payment input.',
 *                 'fields' => [
 *                     'message' => 'Reason the payment input was rejected.',
 *                 ],
 *             ],
 *         ],
 *     ],
 *     'v1.identity.store' => [
 *         'responses' => [
 *             429 => [
 *                 'headers' => [
 *                     'Retry-After' => 'Seconds to wait before requesting another email.',
 *                 ],
 *             ],
 *         ],
 *     ],
 * ],
 * 'schemas' => [
 *     'StoreVoucherTransactionRequest' => [
 *         'title' => 'Voucher payment',
 *         'description' => 'Input for a voucher payment.',
 *         'fields' => [
 *             'product_id' => 'Product selected for a budget payment.',
 *         ],
 *         'variants' => [
 *             'budget_amount' => [
 *                 'title' => 'Budget amount payment',
 *                 'description' => 'Charge an amount to a budget voucher.',
 *                 'fields' => [
 *                     'organization_id' => 'Organization accepting the payment.',
 *                 ],
 *             ],
 *         ],
 *     ],
 * ],
 *
 * All sections are optional. Consumer text overrides shared text.
 * Use error_fields for common fields in inline JSON errors. Endpoint descriptions take precedence.
 * Omit a key to keep the existing description. Use an empty string to clear it.
 * Parameter locations are 'query', 'header', 'path' and 'cookie'.
 *
 * Field paths use dots for nested properties, [] for array items and * for dictionary values.
 * Prefix a field with anyOf[]. to describe it in every matching branch. Use named variants for different meanings.
 * Put example payloads in examples.php.
 */

$paginationResponse = static fn (array $fields = []): array => [
    200 => [
        'fields' => [
            'data' => 'Items on the current page. An empty array means this page has no results.',
            'meta' => 'Pagination details. Request the next page when `current_page` is less than `last_page`.',
            'meta.current_page' => 'Current page number, starting at 1.',
            'meta.last_page' => 'Last page number, or 1 if there are no results.',
            'meta.from' => 'Position of the first item on this page, starting at 1, or `null` if the page is empty.',
            ...$fields,
        ],
    ],
];

$inactiveCheckoutPassResponse = [
    403 => [
        'description' => 'The API returns `pass_inactive` when the owner or sponsor deactivates the pass. '
            . 'Other possible causes include {causes}.',
    ],
];

$inactivePassResponse = [
    403 => ['description' => 'Access is denied if the owner or sponsor has deactivated the pass. Other possible causes include {causes}.'],
];

$ownerDeactivationRequest = [
    'description' => 'Set whether a pass is deactivated by its owner.',
    'fields' => [
        'deactivated_by_owner' => 'Send true to deactivate the pass or false to reactivate it.',
    ],
];

$creationFields = [
    'created_at' => 'Creation date and time in `YYYY-MM-DD HH:mm:ss` format, or `null` if unavailable.',
    'created_at_locale' => 'Creation date and time formatted for display, or `null` if unavailable.',
];

$transactionFields = [
    'id' => 'Transaction ID.',
    'organization_id' => 'ID of the provider linked to the transaction, or `null` if none is linked.',
    'product_id' => 'ID of the product paid for, or `null` if none is linked.',
    'state' => 'Transaction status: `pending`, `success`, or `canceled`.',
    'amount' => 'Amount settled through the platform, as a decimal string.',
    'amount_locale' => 'Transaction amount formatted for display.',
    'amount_extra' => 'Shortfall collected separately on a voucher payment, as a decimal string.',
    'amount_extra_locale' => 'Voucher shortfall formatted for display.',
    'amount_extra_payment_method' => 'How the customer paid the voucher shortfall, or null if no method was recorded.',
    'amount_external_payment_method' => 'How the customer paid the external amount, or null if no method was recorded.',
    'payment_source' => 'Payment source recorded at checkout: `voucher` or `external`.',
    'amount_external' => 'Amount collected directly by the provider. Null for voucher payments and external discounts '
        . 'accepted without a reported price. A confirmed zero is "0.00".',
    'amount_external_locale' => 'Formatted external amount, or null when no external amount was recorded.',
    ...$creationFields,
];

$mediaFields = [
    'sizes' => 'Image URLs grouped by size. Each URL is `null` if that size is unavailable.',
    'sizes.thumbnail' => 'URL for the thumbnail image.',
    'sizes.small' => 'URL for the small image.',
    'sizes.large' => 'URL for the large image.',
];

$organizationFields = [
    'id' => 'Organization ID.',
    'name' => 'Organization name.',
    'email' => 'Contact email address, or `null` if unavailable.',
    'phone' => 'Contact phone number, or `null` if unavailable.',
    'logo' => 'Organization logo, or `null` if unavailable.',
];

$allowedOrganizationFields = [
    'id' => 'Provider organization ID.',
    'name' => 'Provider name.',
    'logo' => 'Provider logo, or `null` if unavailable.',
    ...Arr::prependKeysWith($mediaFields, 'logo.'),
];

$passVoucherFields = [
    'id' => 'Voucher ID. Send this as `voucher_id` when submitting the payment.',
    'fund' => 'Fund that issued the voucher.',
    'fund.id' => 'Fund ID.',
    'fund.name' => 'Fund name.',
    'fund.organization_name' => 'Name of the organization that sponsors the fund.',
    'fund.logo' => 'Fund logo, or `null` if unavailable.',
    'balance' => 'Available voucher balance as a decimal string, or `null` when the fund hides the balance.',
    'balance_locale' => 'Available voucher balance formatted for display, or `null` when hidden.',
];

$requesterTransactionDetails = [
    'organization' => 'Provider linked to the transaction, or `null` if none is linked.',
    'organization.id' => 'Provider organization ID.',
    'organization.name' => 'Provider name.',
    'organization.logo' => 'Provider logo, or `null` if unavailable.',
    'product' => 'Product linked to the transaction, or `null` if none is linked.',
    'product.id' => 'Product ID.',
    'product.name' => 'Product name to display.',
    'product.organization_id' => 'ID of the provider offering the product.',
    'product.product_category_id' => 'ID of the product’s category.',
    'product.description' => 'Product description.',
    'product.price' => 'Current catalog price as a decimal string, or `null` if unavailable.',
    'product.organization' => 'Provider offering the product.',
    'product.organization.id' => 'Product provider’s organization ID.',
    'product.organization.name' => 'Product provider’s name.',
    'product.photo' => 'First product photo, or `null` if unavailable.',
    'fund' => 'Fund that issued the voucher.',
    'fund.id' => 'Fund ID.',
    'fund.name' => 'Fund name.',
];

$paymentQuoteFields = [
    'user_price' => 'Requester’s total price after any applicable discount and sponsor contribution.',
    'payment_source' => 'How the requester pays for this offer with the selected voucher.',
    'amount_voucher' => 'Amount that would be deducted from this voucher. Zero for an external payment.',
    'amount_extra' => 'Amount to collect separately when the voucher balance falls short, or zero.',
    'amount_external' => 'External amount to collect. Null for a voucher payment.',
];

$productQuoteFields = [
    ...$paymentQuoteFields,
    'user_price_locale' => 'Requester’s total price formatted for display.',
    'amount_voucher_locale' => 'Voucher deduction formatted for display.',
    'amount_extra_locale' => 'Voucher shortfall to collect separately, formatted for display.',
    'amount_external_locale' => 'External amount formatted for display, or null for a voucher payment.',
];

$purchaseQuoteFields = [
    'quote.payment_source' => $productQuoteFields['payment_source'],
    'quote.user_price' => $productQuoteFields['user_price'],
    'quote.amount_voucher' => $productQuoteFields['amount_voucher'],
    'quote.amount_extra' => $productQuoteFields['amount_extra'],
    'quote.amount_external' => $productQuoteFields['amount_external'],
];

$loginRequestToken = 'Keep this token on the device that started sign-in. Use it to check whether login has been approved.';
$sessionToken = 'Access token for the session created by this sign-in.';

$checkoutPrice = implode(' ', [
    'Enter the price in euros with up to two decimal places. Zero is valid.',
    'For a fixed or percentage discount, enter the price before discount.',
    'For an informational offer, enter the final price.',
]);

$productCheckoutPrice = 'Required when `checkout_price_required` is true. Otherwise omit it. ' . $checkoutPrice;

$reservationSplitDescription = implode(' ', [
    'For voucher payments with a shortfall, the voucher must cover at least €0.02.',
    'The shortfall must be between €0.02 and €{maximum_extra_cash}, inclusive.',
    'If either limit is violated, the API returns 422 on `checkout_price`.',
]);

$reservationQuoteDescription = implode(' ', [
    'Use this endpoint when the selected reservation has `checkout_price_required: true`.',
    'For an informational offer, a €100 checkout price gives a €100 sale before any sponsor contribution.',
    'For a discount offer, suppose a customer reserves a 20% discount before the purchase price is known.',
    'If the price at checkout is €100, send `checkout_price: "100.00"`.',
    'The reserved discount brings the price to €80. With a €30 sponsor contribution the customer owes €50.',
    'For a voucher with €40 left, the quote shows a €40 debit and €10 to collect separately.',
    'For external payment, collect €50 and leave the voucher balance unchanged.',
    $reservationSplitDescription,
    'To redeem the reservation, send the same `checkout_price` and copy `data.quote` into `quote`.',
    'Quoting does not reserve funds. The API recalculates the amounts when you submit payment.',
    'When `checkout_price_required` is `false`, use the reservation’s saved amount directly.',
]);

$paymentQuoteDescription = 'Copy this entire object into `quote` when submitting payment. '
    . 'Preserve the five payment fields, including decimal strings, zeroes and nulls.';

$productPaymentDescription = implode(' ', [
    'For a direct purchase, return the selected voucher’s `quote` object unchanged.',
    'The API ignores additional fields inside `quote`, including localized amounts and voucher details.',
    'Keep the amounts inside `quote`. Send the payment method separately at the top level.',
    'Include `amount_extra_payment_method` only for a positive `quote.amount_extra` and',
    '`amount_external_payment_method` only for a positive `quote.amount_external`.',
    'If the API returns 422 with a `quote` error, get a fresh quote and confirm the new amounts.',
]);

$reservationPaymentDescription = implode(' ', [
    'To redeem a reservation, send `reservation_id`.',
    'If `checkout_price_required` is false, omit `checkout_price`, `quote` and all amounts.',
    'Include `amount_external_payment_method` only for a positive saved external amount.',
    'If `checkout_price_required` is true, return the same `checkout_price` (including zero) and `quote`.',
    'Send the payment method separately using the same rules as for direct purchases.',
    'If the API returns 422 on `quote`, get a fresh quote and confirm the new amounts.',
    $reservationSplitDescription,
]);

$passPaymentFields = [
    'organization_id' => 'ID of the provider taking the payment.',
    'voucher_id' => 'ID of the voucher selected for a charge or purchase.',
    'reservation_id' => 'ID of the reservation to redeem.',
    'product_id' => 'ID of the product being purchased.',
    'product_category_id' => 'Top-level product category for a manual charge.',
    'amount' => 'Amount to deduct from the voucher for a manual charge, in euros.',
    'quote' => 'Copy the quote unchanged for direct purchases and reservations priced at checkout.',
    ...$purchaseQuoteFields,
    'amount_extra' => 'Voucher shortfall for a manual charge. '
        . 'Send a number or decimal string between 0.02 and {maximum_extra_cash} euros, inclusive.',
    'checkout_price' => $productCheckoutPrice,
    'note' => 'Optional provider note for the transaction.',
];

return [
    'shared' => [
        'fragments' => [
            'token_state' => 'the login token is expired or no longer pending',
        ],
        'parameters' => [
            'query' => [
                'page' => 'Page number, starting at 1.',
                'per_page' => 'Number of items per page.',
                'client_type' => 'App client type for the sign-in redirect.',
                'implementation_key' => 'Implementation to open after sign-in.',
            ],
            'path' => [
                'emailToken' => 'Sign-in token from the email link.',
                'exchangeToken' => 'Exchange token from the confirmation link.',
            ],
            'header' => [
                'Client-Type' => 'Identifies the app and platform.',
                'Client-Version' => 'Client version.',
                'Client-Key' => 'Implementation key for this request.',
                'Access-Token' => implode(' ', [
                    'Send the `access_token` returned when you created the PIN or QR login request.',
                    'A missing or unknown token returns `invalid`.',
                ]),
            ],
        ],
        'error_fields' => [
            'message' => 'Reason the request failed.',
            'error' => 'Optional error code. Display the message even if the app does not recognize the code.',
            'errors' => 'Validation messages grouped by input field.',
        ],
        'responses' => [
            401 => [
                'description' => 'Session is invalid, expired, or inactive, or requires two-factor confirmation.',
                'fields' => [
                    'anyOf[].message' => 'Reason the session cannot be used for this request.',
                    'anyOf[].error' => 'The value `2fa` means the user must complete two-factor authentication.',
                ],
            ],
            403 => [
                'description' => 'Access denied. Possible causes: {causes}.',
            ],
            429 => [
                'description' => 'Too many requests.',
            ],
        ],
        'response_headers' => [
            'X-RateLimit-Limit' => 'Maximum requests allowed in the rate-limit window.',
            'X-RateLimit-Remaining' => 'Requests remaining in the rate-limit window.',
            'X-RateLimit-Reset' => 'Unix timestamp when another request is allowed.',
            'Retry-After' => 'Seconds until another request is allowed.',
        ],
        'endpoints' => [
            'v1.devices.register-push' => [
                'description' => implode(' ', [
                    'Send the device’s push notification token in `id` to receive notifications',
                    'for the signed-in account on this device.',
                ]),
            ],
            'v1.devices.delete-push' => [
                'description' => implode(' ', [
                    'Send the previously registered push token in `id` to stop notifications',
                    'for the signed-in account on that device.',
                ]),
            ],
            'v1.status' => [
                'description' => 'Check whether the configured API is available. Returns `200` with `{"success":true}` when available.',
                'responses' => [
                    200 => ['fields' => ['success' => 'True when the API is available.']],
                ],
            ],
            'v1.identity.store' => [
                'description' => 'Send a sign-in or signup link by email. Ask the user to open the link to continue.',
                'responses' => [
                    204 => [
                        'description' => 'Check your email for a sign-in or signup link.',
                    ],
                ],
            ],
            'v1.identity.proxy.destroy' => [
                'summary' => 'Sign out of the current session.',
                'description' => 'Deactivate the access token used for this request. Other sessions stay signed in.',
                'responses' => [
                    200 => ['fields' => ['success' => 'True when the API deactivates the current access token.']],
                ],
            ],
            'v1.identity.deletion-requests.store' => [
                'description' => implode(' ', [
                    'Request deletion of the signed-in account. Send an optional comment or omit the request body.',
                    'Forus processes requests after submission. The requester and provider apps share a limit',
                    'of 10 requests per account per day.',
                ]),
                'responses' => [
                    202 => [
                        'description' => 'The deletion request was saved and is pending.',
                        'fields' => [
                            'status' => 'Always `pending` on submission.',
                        ],
                    ],
                ],
            ],
            'v1.identity.proxy.code' => [
                'summary' => 'Create a PIN login request.',
                'description' => 'Display the returned `auth_code` for approval. Keep the `access_token` to check login status.',
                'responses' => [
                    201 => ['fields' => [
                        'access_token' => $loginRequestToken,
                        'auth_code' => 'PIN to display for approval on a signed-in device.',
                    ]],
                ],
            ],
            'v1.identity.proxy.check-token' => [
                'summary' => 'Check login status.',
                'description' => implode(' ', [
                    'Send the login request’s access token in the `Access-Token` header.',
                    'The response reports `pending`, `active` or `invalid`.',
                ]),
                'responses' => [
                    200 => ['fields' => [
                        'message' => 'Login status. Poll again for `pending`, use the token for `active`, '
                            . 'or restart sign-in for `invalid`.',
                    ]],
                ],
            ],
            'v1.identity.proxy.email.redirect' => [
                'description' => 'Open this URL in a browser to continue authentication.',
                'responses' => [
                    422 => [
                        'description' => 'The link has a missing or invalid `client_type` or `implementation_key`.',
                    ],
                ],
            ],
            'v1.identity.proxy.confirmation.redirect' => [
                'description' => 'Open this URL in a browser to continue authentication.',
                'responses' => [
                    422 => [
                        'description' => 'The link has a missing or invalid `client_type` or `implementation_key`.',
                    ],
                ],
            ],
            'v1.identity.proxy.review-exchange' => [
                'description' => 'For app store review only. Exchanges reviewer credentials for an access token '
                    . 'without email confirmation. Available only when reviewer authentication is enabled.',
                'request' => [
                    'fields' => [
                        'email' => 'Email address of the review account for this app.',
                        'password' => 'Review password',
                    ],
                ],
                'responses' => [
                    200 => [
                        'description' => 'The reviewer is signed in.',
                        'fields' => ['access_token' => $sessionToken],
                    ],
                    401 => ['description' => 'The credentials are invalid or the account cannot sign in to this app.'],
                    404 => ['description' => 'Reviewer sign-in is disabled.'],
                ],
            ],
            'v1.identity.proxy.email.exchange' => [
                'description' => 'Exchange the token from a sign-in email for an access token for authenticated requests.',
                'responses' => [
                    200 => ['fields' => ['access_token' => $sessionToken]],
                    404 => [
                        'description' => 'Login token not found.',
                    ],
                ],
            ],
            'v1.identity.proxy.confirmation.exchange' => [
                'description' => 'Exchange the token from a signup confirmation email for an access token for the new account.',
                'responses' => [
                    200 => ['fields' => ['access_token' => $sessionToken]],
                    404 => [
                        'description' => 'Login token not found.',
                    ],
                ],
            ],
            'v1.identity.show' => [
                'description' => 'Get the signed-in user’s identity address and email address. The email address can be null.',
                'responses' => [
                    200 => [
                        'description' => 'Your identity. Email is null when unavailable.',
                    ],
                ],
            ],
            'v1.product-categories.index' => [
                'responses' => $paginationResponse(),
                'parameters' => [
                    'query' => [
                        'used' => implode(' ', [
                            'Use 1 for categories with available products, including in descendants,',
                            'or 0 to include unused categories.',
                        ]),
                    ],
                ],
            ],
        ],
        'schemas' => [
            'StoreIdentityDeletionRequest' => [
                'description' => 'Request deletion of the signed-in account and optionally include a comment.',
                'fields' => [
                    'comment' => 'Optional note for the Forus team handling your deletion request.',
                ],
            ],
            'DeleteDevicePushRequest' => [
                'description' => 'Unregister a device from push notifications.',
                'fields' => [
                    'id' => 'Device push token to unregister.',
                ],
            ],
            'RegisterDevicePushRequest' => [
                'description' => 'Register a device for push notifications.',
                'fields' => [
                    'id' => 'Push token supplied by the device.',
                ],
            ],
            'IdentityStoreRequest' => [
                'description' => 'Request a sign-in email.',
                'fields' => [
                    'email' => 'Email address to send the sign-in link to.',
                ],
            ],
            'IdentityAuthorizationEmailRedirectRequest' => [
                'description' => 'Select the app and implementation for the sign-in redirect.',
            ],
            'IndexProductCategoriesRequest' => [
                'description' => 'List top-level product categories.',
            ],
            'ProductPaymentSource' => [
                'description' => implode(' ', [
                    'How the requester pays their share for this offer. With `voucher`, checkout uses the voucher',
                    'balance. With `external`, any amount due is paid directly to the provider.',
                ]),
            ],
            'VoucherTransactionState' => [
                'description' => 'Current status of a voucher transaction: `pending`, `success` or `canceled`.',
            ],
            'VoucherTransactionTarget' => [
                'description' => implode(' ', [
                    'What the transaction records: a provider payment (`provider`), a bank-account transfer (`iban`),',
                    'a voucher balance increase (`top_up`) or a payout (`payout`).',
                ]),
            ],
            'IdentityResource' => [
                'description' => 'The identity of the signed-in user.',
                'fields' => [
                    'address' => 'Unique identifier for this identity.',
                    'email' => 'Primary email address, or `null` if the identity has no primary email.',
                ],
            ],
            'MediaSmallResource' => [
                'description' => 'URLs for the available sizes of a photo or logo.',
                'fields' => $mediaFields,
            ],
            'ProductCategoryResource' => [
                'description' => 'A category in the product catalog. Categories can be grouped under a parent category.',
                'fields' => [
                    'id' => 'Product category ID.',
                    'key' => 'Language-independent identifier for the category.',
                    'name' => 'Localized category name for display, or `null` if unavailable.',
                    'parent_id' => 'ID of the immediate parent category, or `null` for a root category.',
                ],
            ],
        ],
    ],
    'requester' => [
        'parameters' => [
            'path' => [
                'voucher_number' => 'Number of the requester’s voucher.',
            ],
            'query' => [
                'type' => 'Filter by voucher type: regular or product.',
            ],
        ],
        'info' => [
            'title' => 'Forus Wallet Mobile App API',
            'description' => 'Forus Wallet Mobile App API.',
        ],
        'endpoints' => [
            'v1.voucher-passes.index' => [
                'description' => 'List passes you own or that someone has shared with you.',
                'responses' => $paginationResponse(),
                'parameters' => [
                    'query' => [
                        'state' =>
                            'Defaults to active. Use deactivated for archived passes without QR codes or content.',
                        'order_by' => 'Sort passes by creation date or ID.',
                        'order_dir' => 'Sort in ascending or descending order.',
                        'per_page' => 'Page size, up to 100. Defaults to 15.',
                    ],
                ],
            ],
            'v1.voucher-passes.show' => [
                'description' => 'Get details of a pass you own or that someone has shared with you.',
                'parameters' => ['path' => ['voucherPass' => 'Pass ID, not its printed code.']],
            ],
            'v1.voucher-passes.owner-deactivation' => [
                'description' => implode(' ', [
                    'Deactivate a pass you own or reactivate it when you find it.',
                    'This affects both the printed card and the digital QR code.',
                ]),
                'parameters' => ['path' => ['voucherPass' => 'Pass ID.']],
                'request' => $ownerDeactivationRequest,
                'responses' => [
                    403 => ['description' => 'Only the owner can change a pass while its sponsor state is active.'],
                ],
            ],
            'v1.voucher-passes.vouchers' => [
                'description' => implode(' ', [
                    'List the owner’s vouchers available through this pass. Requires an active pass.',
                    'Use the pass QR code for scanning.',
                ]),
                'responses' => $paginationResponse() + $inactivePassResponse,
                'parameters' => [
                    'query' => [
                        'archived' => 'Use 0 for active, unexpired vouchers or 1 for archived vouchers. Defaults to 0.',
                        'fund_ids[]' => implode(' ', [
                            'Filter by up to 50 fund IDs within the vouchers covered by this pass.',
                            'Omit to include all accessible funds. An empty array returns no vouchers.',
                        ]),
                        'order_by' => 'Sort by created_at (default) or amount (remaining budget or product voucher value).',
                        'order_dir' => 'Use desc (default) for newest or highest first, or asc for oldest or lowest first.',
                        'per_page' => 'Page size, up to 100. Defaults to 15.',
                    ],
                ],
            ],
            'v1.voucher-passes.reservations' => [
                'description' => implode(' ', [
                    'List reservations made with vouchers currently covered by this active pass.',
                    'By default, all states are included and the newest reservations appear first.',
                    'For expired reservations, oldest first, use `?state=expired&order_by=created_at&order_dir=asc`.',
                ]),
                'responses' => $paginationResponse() + $inactivePassResponse,
                'parameters' => [
                    'path' => ['voucherPass' => 'Pass ID.'],
                    'query' => [
                        'page' => 'Page number, starting at 1.',
                        'per_page' => 'Page size, up to 100. Defaults to 15.',
                        'state' => implode(' ', [
                            'Use pending for valid pending reservations, expired for expired pending reservations,',
                            'or accepted for accepted reservations. Omit for all states.',
                        ]),
                        'order_by' => 'Sort by creation time (created_at). Ties are ordered by reservation ID.',
                        'order_dir' => 'Use asc for oldest first or desc for newest first (default).',
                    ],
                ],
            ],
            'v1.voucher-passes.transactions' => [
                'description' => 'List transactions for vouchers linked to this pass. Requires an active pass.',
                'responses' => $paginationResponse() + $inactivePassResponse,
                'parameters' => [
                    'query' => [
                        'order_by' => implode(' ', [
                            'Sort by created_at (default) or amount deducted from or credited to the voucher.',
                            'External payments are not included in amount sorting.',
                        ]),
                        'order_dir' => 'Use desc (default) for newest or highest first, or asc for oldest or lowest first.',
                        'fund_ids[]' => implode(' ', [
                            'Filter transactions by up to 50 fund IDs within this pass.',
                            'Omit to include all accessible funds. An empty array returns no transactions.',
                        ]),
                        'direction' => implode(' ', [
                            'Use incoming for credits (top-ups) or outgoing for debits.',
                            'Omit to include both.',
                        ]),
                        'from' => 'Filter by creation date from this day, inclusive, in YYYY-MM-DD format.',
                        'to' => 'Filter by creation date through this day, inclusive, in YYYY-MM-DD format.',
                        'voucher_id' => implode(' ', [
                            'Filter by a voucher ID from the pass’s voucher list.',
                            'Includes transactions from reservations made with that voucher.',
                        ]),
                        'per_page' => 'Page size, up to 100. Defaults to 10.',
                    ],
                ],
            ],
            'v1.vouchers.transactions' => [
                'description' => 'List transactions for your voucher, including payments for reservations made with it.',
                'responses' => $paginationResponse(),
                'parameters' => [
                    'path' => ['voucher_number' => 'Voucher number.'],
                    'query' => [
                        'direction' => 'Use incoming for credits or outgoing for debits. Omit to include both.',
                        'from' => 'Filter by creation date from this day, inclusive, in YYYY-MM-DD format.',
                        'to' => 'Filter by creation date through this day, inclusive, in YYYY-MM-DD format.',
                        'order_by' => 'Sort by created_at (default) or amount deducted from or credited to the voucher.',
                        'order_dir' => 'Use desc (default) for newest or highest first, or asc for oldest or lowest first.',
                    ],
                ],
            ],
            'v1.vouchers.index' => [
                'description' => implode(' ', [
                    'List internal and external vouchers issued to you. Use the voucher’s `number` to open its details.',
                    'Vouchers shared through a pass are available in that pass’s voucher list.',
                ]),
                'responses' => $paginationResponse(),
                'parameters' => [
                    'query' => [
                        'fund_ids[]' => implode(' ', [
                            'Filter your vouchers by up to 50 fund IDs.',
                            'Omit to include all accessible funds. An empty array returns no vouchers.',
                        ]),
                        'order_by' => implode(' ', [
                            'Sort by created_at (default), amount (remaining budget or product voucher value),',
                            'or voucher_type.',
                        ]),
                        'order_dir' => 'Use desc (default) for newest or highest first, or asc for oldest or lowest first.',
                        'state' => 'Filter vouchers by their current status.',
                        'implementation_id' => 'Must reference an existing implementation when non-null.',
                        'implementation_key' => 'Must reference an existing implementation key when non-null.',
                        'archived' => implode(' ', [
                            'Use `1` for expired or inactive vouchers and `0` for active, unexpired vouchers.',
                            'Omit to include both.',
                        ]),
                    ],
                ],
            ],
            'v1.vouchers.show' => [
                'description' => implode(' ', [
                    'Get one of your vouchers by number, including its issuing fund, expiry date',
                    'and amount when visible.',
                ]),
            ],
            'v1.vouchers.send-email' => [
                'description' => implode(' ', [
                    'Send an internal voucher to the email address linked to your account.',
                    'Use the voucher’s `number` in the URL.',
                ]),
            ],
            'v1.product-categories.index' => [
                'description' => implode(' ', [
                    'List top-level product categories. Set `used=1` to show only categories with available offers,',
                    'including offers in their subcategories.',
                ]),
            ],
            'v1.products.index' => [
                'description' => implode(' ', [
                    'Use `meta.price_max` as the upper bound for the price filter.',
                    'It is the highest minimum product price across all pages before the `from` and `to` filters.',
                ]),
                'responses' => $paginationResponse([
                    'meta.price_max' => implode(' ', [
                        'Highest minimum price among matching products before the `from` and `to` filters.',
                        'Returned as a decimal string in euros, or `"0.00"` if no products match.',
                    ]),
                ]),
                'parameters' => [
                    'query' => [
                        'q' => 'Search the product catalog.',
                        'product_category_ids[]' => 'Match selected categories and their descendants.',
                        'fund_ids[]' => 'Filter products by selected funds.',
                        'organization_id' => 'Filter by provider organization ID.',
                        'from' => 'Minimum product price in euros, inclusive. Accepts up to two decimal places.',
                        'to' => 'Maximum product price in euros, inclusive. Accepts up to two decimal places.',
                        'postcode' => 'Used with distance to filter by provider office location.',
                        'distance' => 'Distance in kilometres, used with postcode.',
                        'bookmarked' => 'Use 1 for your bookmarked products. Guests receive an empty list.',
                        'order_by' => 'Defaults to created_at. Use price to sort by the lowest requester price.',
                        'order_dir' => 'Sort direction. Defaults to desc.',
                        'page' => 'Page number. Defaults to 1.',
                        'qr' => 'Use 1 for offers that support QR scanning.',
                        'reservation' => 'Use 1 for reservable offers. One fund must support all selected features.',
                        'extra_payment' => 'Use 1 for reservations that allow an online payment alongside the voucher.',
                        'regular' => 'Use 1 to enable this filter.',
                        'discount_fixed' => 'Use 1 to enable this filter.',
                        'discount_percentage' => 'Use 1 to enable this filter.',
                        'free' => 'Use 1 to enable this filter.',
                        'informational' => 'Use 1 to enable this filter.',
                    ],
                ],
            ],
            'v1.products.show' => [
                'description' => implode(' ', [
                    'Get an offer by product ID, including its provider, price and the funds',
                    'through which it is available.',
                ]),
            ],
            'v1.products.bookmark' => [
                'description' => implode(' ', [
                    'Save the product to your favorites and return its updated details.',
                    'Use `bookmarked=1` when listing products to see your favorites.',
                ]),
            ],
            'v1.products.remove-bookmark' => [
                'description' => 'Remove the product from your favorites and return its updated details.',
            ],
            'v1.providers.index' => [
                'parameters' => ['query' => ['q' => 'Search providers by name.']],
                'description' => implode(' ', [
                    'List providers with offers in the product catalog. Search by name with `q`,',
                    'then pass the selected provider’s `id` as `organization_id` when listing products.',
                ]),
                'responses' => $paginationResponse(),
            ],
            'v1.funds.index' => [
                'description' => implode(' ', [
                    'List active funds for the product catalog’s fund filter. By default, only funds with providers',
                    'are included. Pass the selected IDs in `fund_ids` when listing products.',
                    'When using `in_wallet=1`, hide the entire fund filter group if `meta.total` is zero.',
                ]),
                'responses' => $paginationResponse(),
                'parameters' => [
                    'query' => [
                        'has_providers' => 'Use 1 for funds with approved providers or 0 for funds without them.',
                        'in_wallet' => implode(' ', [
                            'Use 1 to show only funds for which you have an active, unexpired voucher of your own',
                            'or access to one through an active pass shared with you. A pass alone is insufficient.',
                            'Guests receive an empty list. Omit this parameter or use 0 to skip this filter.',
                        ]),
                    ],
                ],
            ],
        ],
        'schemas' => [
            'UpdateOwnerDeactivationRequest' => $ownerDeactivationRequest,
            'ProductPriceType' => [
                'description' => implode(' ', [
                    'An offer can be free, have a regular price or give a fixed or percentage discount.',
                    'For `informational` offers, the provider sets the final price at checkout.',
                    'Check the fund’s feature flags to see whether scanning or reservation is available.',
                ]),
            ],
            'OrganizationResource' => [
                'description' => 'The name, contact details, and logo of a sponsor or provider.',
                'fields' => $organizationFields,
            ],
            'IndexFundsRequest' => [
                'description' => 'Filter funds in the product catalog.',
            ],
            'IndexProductsRequest' => [
                'description' => 'Search, filter and sort offers.',
            ],
            'IndexProvidersRequest' => [
                'description' => 'Search the provider directory.',
            ],
            'IndexVoucherPassReservationsRequest' => [
                'description' => 'List reservations for a pass, filter by status and sort by creation date.',
            ],
            'IndexVoucherPassTransactionsRequest' => [
                'description' => 'Filter and sort transactions for a pass.',
            ],
            'IndexVoucherPassVouchersRequest' => [
                'description' => 'Filter and sort vouchers linked to a pass.',
            ],
            'IndexVoucherPassesRequest' => [
                'description' => 'Filter and sort passes you own or receive.',
            ],
            'IndexVoucherTransactionsRequest' => [
                'description' => 'List transactions for a voucher.',
            ],
            'IndexVouchersRequest' => [
                'description' => 'Filter and sort your vouchers.',
            ],
            'ProductDiscountDisplay' => [
                'description' => implode(' ', [
                    'How to display the saving on a regular-price product: as a monetary amount or a percentage.',
                    'The selling price already includes the discount.',
                ]),
            ],
            'VoucherPassAccessType' => [
                'description' => implode(' ', [
                    'How you have access to the pass. `owned` means it belongs to you.',
                    '`shared` means its owner shares it with you.',
                ]),
            ],
            'VoucherType' => [
                'description' => implode(' ', [
                    'What the voucher can be used for. A `regular` voucher provides spending credit.',
                    'A `product` voucher is issued for a specific product.',
                ]),
            ],
            'BusinessTypeResource' => [
                'description' => 'The type of business the provider operates.',
                'fields' => [
                    'id' => 'Business type ID.',
                    'key' => 'Language-independent identifier for the business type.',
                    'name' => 'Localized business type name for display, or `null` if unavailable.',
                ],
            ],
            'FundResource' => [
                'description' => 'A fund available in the product catalog’s fund filter.',
                'fields' => [
                    'id' => 'Fund ID to pass in `fund_ids[]` when filtering products.',
                    'name' => 'Fund name to display in the filter.',
                ],
            ],
            'OfficeScheduleResource' => [
                'description' => 'Opening hours for an office on one day of the week.',
                'fields' => [
                    'id' => 'Schedule entry ID.',
                    'office_id' => 'ID of the office these hours apply to.',
                    'week_day' => 'Day of the week, numbered from `0` (Monday) to `6` (Sunday).',
                    'start_time' => 'Opening time in 24-hour `HH:mm` format, or an empty string if unset.',
                    'end_time' => 'Closing time in 24-hour `HH:mm` format, or an empty string if unset.',
                ],
            ],
            'ProductResource' => [
                'description' => implode(' ', [
                    'Use `user_price` to display the product’s catalog price',
                    'and `funds[].user_price` to display the price for a specific fund.',
                    'The provider can enter up to 200 characters of free text in each optional `info_*` field.',
                ]),
                'fields' => [
                    'id' => 'Product ID.',
                    'name' => 'Product name.',
                    'organization_id' => 'ID of the provider offering this product.',
                    'sold_out' => 'Whether the product is sold out.',
                    'bookmarked' => implode(' ', [
                        'Whether the signed-in requester has bookmarked this product.',
                        'Always `false` for guests.',
                    ]),
                    'alternative_text' => 'A product can have multiple photos, but has only one `alternative_text` value.',
                    'description_html' => 'Product description formatted as HTML.',
                    'info_duration' => 'How long the offer lasts.',
                    'info_when' => 'When the offer can be used.',
                    'info_where' => 'Where the offer can be used.',
                    'info_more_info' => 'Additional information about the offer.',
                    'info_attention' => 'Details the provider wants the requester to pay special attention to.',
                    'expire_at' => implode(' ', [
                        'Product expiry date in `YYYY-MM-DD` format.',
                        'An individual fund may have an earlier deadline.',
                    ]),
                    'expire_at_locale' => 'Product expiry date formatted for display.',
                    'user_price' => 'Catalog price.',
                    'user_discount' => implode(' ', [
                        'Display-only discount calculated from the product’s original and selling prices.',
                        'Null when disabled. Percentages are rounded down to whole numbers.',
                    ]),
                    'photos' => 'Product photos. The product’s `alternative_text` applies to the collection.',
                    'product_category' => 'Category assigned to the product, or `null` if none is assigned.',
                    'funds' => 'Funds listed for this product, with the price, quantity limit, and deadline for each fund.',
                    'offices' => implode(' ', [
                        'Offices of the provider offering the product.',
                        'The list does not indicate availability at each office.',
                    ]),
                    'organization' => 'The provider offering the product.',
                    'feature_scanning_enabled' => implode(' ', [
                        'True if at least one listed fund supports checkout for this product',
                        'by scanning a voucher QR code.',
                    ]),
                    'feature_reservations_enabled' =>
                        'True if at least one listed fund supports reservations for this product.',
                    'feature_reservation_extra_payments_enabled' => implode(' ', [
                        'True if at least one listed fund lets the requester pay the difference',
                        'when reserving this product with an insufficient voucher balance.',
                    ]),
                ],
            ],
            'ProductFundResource' => [
                'description' => implode(' ', [
                    'A fund the requester can use for this product, including the price with that fund,',
                    'the quantity limit, the deadline, and the available payment options.',
                ]),
                'fields' => [
                    'id' => 'Fund ID.',
                    'name' => 'Fund name.',
                    'logo' => 'Fund logo, or `null` if the fund has no logo.',
                    'user_price' => 'Price with this fund.',
                    'checkout_price_required' => implode(' ', [
                        'The provider enters the final price for informational offers or the original price',
                        'for discount offers. When true, booking holds a unit without debiting the voucher.',
                    ]),
                    'external_payment_required' => implode(' ', [
                        'True for a known reservation price with an amount payable directly to the provider.',
                        'If the price is unknown, check `checkout_price_required` and `payment_source`.',
                    ]),
                    'payment_source' => implode(' ', [
                        '`voucher` means the requester pays from voucher balance.',
                        '`external` means the requester pays their share directly to the provider outside the platform.',
                        'Fixed and percentage discounts and informational offers default to `external`.',
                        'Check the feature flags to see which actions are available.',
                    ]),
                    'feature_scanning_enabled' => implode(' ', [
                        'Whether this fund supports checkout for this product',
                        'by scanning a voucher QR code.',
                    ]),
                    'feature_reservations_enabled' => 'Whether reservations are enabled for this product.',
                    'feature_reservation_extra_payments_enabled' => implode(' ', [
                        'Whether the requester can pay the difference when reserving this product',
                        'with an insufficient voucher balance from this fund.',
                    ]),
                    'end_at' => implode(' ', [
                        'Fund end date in `YYYY-MM-DD` format.',
                        'The product deadline (`expire_at`) can be earlier.',
                    ]),
                    'end_at_locale' => 'Fund end date formatted for display.',
                    'expire_at' => implode(' ', [
                        'The earlier of the fund end date and the product expiry date.',
                        'If only one date is set, that date applies. Voucher expiry does not affect this date.',
                    ]),
                    'expire_at_locale' => 'Localized expiry date to display.',
                    'limit' => implode(' ', [
                        'Configured maximum quantity per person for this product and fund.',
                        'Previous purchases and reservations do not reduce this value.',
                        'Hide the limit when `null` (unlimited). Show zero when `0`.',
                    ]),
                ],
            ],
            'ProductOfficeResource' => [
                'description' => 'An office of the provider offering the product.',
                'fields' => [
                    'id' => 'Office ID.',
                    'organization_id' => 'ID of the provider this office belongs to.',
                    'address' => 'Street address of the office.',
                    'phone' => 'Office phone number, or `null` if unavailable.',
                    'lat' => 'Latitude of the office, or `null` if unavailable.',
                    'lon' => 'Longitude of the office, or `null` if unavailable.',
                    'photo' => 'Office photo, or `null` if unavailable.',
                ],
            ],
            'ProductUserDiscountResource' => [
                'description' => implode(' ', [
                    'Display-only discount for a regular-price product, calculated from its original and selling prices.',
                    'Display `value` as provided. This metadata does not change the selling price.',
                ]),
                'fields' => [
                    'type' => 'How the discount is displayed: `amount` or `percentage`.',
                    'value' => implode(' ', [
                        'Formatted discount label, such as “€ 25,-” or “25%”.',
                        'Percentage values are rounded down to whole numbers.',
                    ]),
                ],
            ],
            'ProductUserPriceResource' => [
                'description' => implode(' ', [
                    'At product level, `user_price` shows the catalog price.',
                    'Within `funds[]`, it shows the price with that fund.',
                    'Display `value` as provided. It already includes the appropriate formatting or localized text.',
                ]),
                'fields' => [
                    'type' => 'The product’s price type.',
                    'value' => implode(' ', [
                        'Localized price label to display as provided.',
                        'It can show an amount, a discount, or text such as “Free”.',
                    ]),
                ],
            ],
            'ProviderResource' => [
                'description' => 'The provider offering a product, including its business type and public contact details.',
                'fields' => [
                    'id' => 'Provider organization ID.',
                    'name' => 'Provider name.',
                    'email' => 'Provider’s public email address, or `null` if unavailable.',
                    'phone' => 'Provider’s public phone number, or `null` if unavailable.',
                    'logo' => 'Provider logo, or `null` if unavailable.',
                    'business_type' => 'Type of business the provider operates, or `null` if none is assigned.',
                ],
            ],
            'VoucherFundResource' => [
                'description' => 'The fund that issued the voucher, including its sponsor and webshop link.',
                'fields' => [
                    'id' => 'Fund ID.',
                    'name' => 'Fund name to display.',
                    'url_webshop' => 'URL of the webshop associated with the fund, or `null` if unavailable.',
                    'logo' => 'Fund logo, or `null` if unavailable.',
                    'organization' => 'Sponsor organization responsible for the fund.',
                ],
            ],
            'VoucherOfficeResource' => [
                'description' => implode(' ', [
                    'A provider office listed for the voucher,',
                    'with its address, contact details, and opening hours.',
                ]),
                'fields' => [
                    'id' => 'Office ID.',
                    'organization_id' => 'ID of the provider this office belongs to.',
                    'address' => 'Street address of the office.',
                    'phone' => 'Office phone number, or `null` if unavailable.',
                    'lon' => 'Longitude of the office, or `null` if unavailable.',
                    'lat' => 'Latitude of the office, or `null` if unavailable.',
                    'postcode' => 'Full postal code, such as `6811 AB`, or `null` if unavailable.',
                    'postcode_number' => 'First part of the postal code, such as `6811`, or `null` if unavailable.',
                    'postcode_addition' => 'Second part of the postal code, such as `AB`, or `null` if unavailable.',
                    'photo' => 'Office photo, or `null` if unavailable.',
                    'organization' => 'The provider this office belongs to.',
                    'schedule' => 'Weekly opening hours. An empty list means no schedule entries are available.',
                ],
            ],
            'VoucherPassResource' => [
                'description' => 'A pass owned by or shared with the signed-in requester.',
                'fields' => [
                    'id' => 'Pass ID used in pass API paths.',
                    'state' => 'The pass is deactivated if the owner or sponsor has deactivated it.',
                    'state_locale' => 'Pass state formatted for display.',
                    'can_deactivate' => 'Whether the signed-in requester can deactivate this active pass.',
                    'can_reactivate' => 'Whether the signed-in requester can reactivate this deactivated pass.',
                    'label' => 'Pass label for display, or null when unavailable.',
                    'how_it_works_html' => 'Instructions for using this pass, rendered as HTML, or `null` when unavailable.',
                    'fund_ids' => 'IDs of the issuing sponsor’s funds covered by this pass. Explicit fund selections override the pass type’s funds. An empty list means the pass covers no funds.',
                    'style' => 'Colors for the pass card and its label, in `#RRGGBB` format.',
                    'style.background_color' => 'Pass card background color.',
                    'style.text_color' => 'Pass card text color.',
                    'style.label_background_color' => 'Pass label background color.',
                    'style.label_text_color' => 'Pass label text color.',
                    'code' => implode(' ', [
                        'To display the QR code, encode `{"type":"pass","value":"<code>"}` using the exact `code` returned.',
                        '`code` is `null` for a deactivated pass.',
                    ]),
                    'access_type' => implode(' ', [
                        'owned when the signed-in requester owns the pass,',
                        'or shared when another owner shares it with them.',
                    ]),
                    'owner_name' => 'Name of the pass owner, or `null` if unavailable.',
                    'owner_birth_date' => 'Pass owner’s date of birth in `YYYY-MM-DD` format, or `null` if unavailable.',
                    'owner_birth_date_locale' => 'Date of birth formatted for display, or `null` if unavailable.',
                    'owner_municipality_code' => 'Owner’s municipality code with leading zeros, or `null` if unavailable.',
                    'organization' => 'The organization that issued this pass.',
                    'organization.id' => 'ID of the pass issuer.',
                    'organization.name' => 'Name of the pass issuer.',
                    'organization.email' => 'Pass issuer’s email address, or `null` if unavailable.',
                    'organization.phone' => 'Pass issuer’s phone number, or `null` if unavailable.',
                    'organization.logo' => 'Pass issuer’s logo, or `null` if unavailable.',
                    ...$creationFields,
                ],
            ],
            'VoucherPassVoucherResource' => [
                'description' => 'Read-only voucher information accessed through a pass, without scanning credentials.',
                'fields' => [
                    'id' => 'Voucher ID accepted by the pass transaction filter.',
                    'number' => 'Voucher number for display.',
                    'expired' => 'True once either the voucher expiry date or the fund end date has passed.',
                    'deactivated' => 'True if the voucher has been deactivated and can no longer be used for payments.',
                    'external' => 'True if the fund uses an external voucher system.',
                    'type' => '`regular` for a budget voucher, or `product` for a voucher tied to a specific product.',
                    'used' => 'Zero available budget balance, or at least one transaction for a product voucher.',
                    'amount' => 'Available budget balance or product voucher amount. Null when the fund hides amounts.',
                    'amount_locale' => 'Amount formatted for display, or null when hidden.',
                    'product' => 'The product for a product voucher, or null for a budget voucher.',
                    'fund' => 'The voucher’s fund and issuing organization.',
                    'last_active_day' => 'Calendar date of the voucher’s expiry, in `YYYY-MM-DD` format.',
                    'last_active_day_locale' => 'Voucher expiry date formatted for display, without the time.',
                    'last_transaction_at' => implode(' ', [
                        'Date the most recent outgoing voucher transaction was created.',
                        '`null` if there are no outgoing transactions.',
                    ]),
                    'last_transaction_at_locale' => implode(' ', [
                        'Date of the most recent outgoing voucher transaction, formatted for display.',
                        '`null` if there are no outgoing transactions.',
                    ]),
                    'expire_at' => implode(' ', [
                        'Voucher expiry date in `YYYY-MM-DD 00:00:00` format.',
                        'Use `expired` to check whether the voucher has expired.',
                    ]),
                    'expire_at_locale' => 'Voucher expiry date and time formatted for display.',
                ],
            ],
            'VoucherPassReservationResource' => [
                'description' => 'A reservation made with a voucher covered by this pass.',
                'fields' => [
                    'id' => 'Reservation ID.',
                    'state' => 'Stored reservation state.',
                    'price_voucher_locale' => 'Requester price including any shortfall, or the offer label '
                        . 'when no checkout price was reported.',
                    'external_price_locale' => 'External price including confirmed zero. Null for an '
                        . 'unreported checkout price or when no external payment applies.',
                    'amount_extra_locale' => 'Formatted extra payment for this reservation, or null when none is required.',
                    'state_locale' => 'Translated label for the stored state.',
                    'expired' => 'Whether a pending reservation has passed its expiry date.',
                    'code' => 'Reservation number.',
                    'product' => 'The reserved offer.',
                    'product.id' => 'Offer ID.',
                    'product.name' => 'Translated offer name.',
                    'product.photo' => 'First offer photo, or null when unavailable.',
                    'product.organization' => 'Provider of the reserved offer.',
                    'product.organization.id' => 'Provider ID.',
                    'product.organization.name' => 'Provider name.',
                    'fund' => 'The fund that issued the voucher used for this reservation.',
                    'fund.id' => 'Fund ID.',
                    'fund.name' => 'Translated fund name.',
                    'created_at' => 'When the reservation was created.',
                    'created_at_locale' => 'Reservation creation date and time formatted for display.',
                ],
            ],
            'VoucherPassTransactionResource' => [
                'description' => 'A transaction for a voucher linked to the pass.',
                'fields' => [
                    'id' => 'Transaction ID.',
                    'address' => 'Unique address identifying the transaction.',
                    'organization_id' => 'ID of the provider linked to the transaction, or `null` if none is linked.',
                    'product_id' => 'ID of the product linked to the transaction, or `null` if none is linked.',
                    'state' => 'Pending, successful or canceled transaction status.',
                    'state_locale' => 'Transaction status formatted for display.',
                    'target' => 'Transaction target: `provider`, `top_up`, `payout`, or `iban`.',
                    'target_locale' => 'Localized label for the transaction target.',
                    'direction' => '`incoming` for a voucher credit or `outgoing` for a voucher debit.',
                    'amount' => implode(' ', [
                        'Voucher debit or credit amount, as a decimal string.',
                        '`null` when the fund hides amounts.',
                    ]),
                    'amount_locale' => 'Voucher amount formatted for display, or null when hidden.',
                    'amount_extra_cash' => 'Extra amount paid toward a voucher payment. A fully external payment is excluded and can also show "0.00" here.',
                    'amount_extra_cash_locale' => 'Extra amount formatted for display.',
                    ...$requesterTransactionDetails,
                    'transfer_at' => 'Scheduled transfer date and time, or `null` if unset.',
                    'transfer_at_locale' => 'Scheduled transfer date and time formatted for display, or `null` if unset.',
                    ...$creationFields,
                ],
            ],
            'VoucherProductResource' => [
                'description' => 'The product linked to a product voucher, including its price, photos, and provider.',
                'fields' => [
                    'id' => 'Product ID.',
                    'name' => 'Product name to display.',
                    'description' => 'Product description.',
                    'price' => 'Base product price as a decimal string.',
                    'price_locale' => implode(' ', [
                        'Localized price label. Display as provided.',
                        'It can show an amount, a discount, or text such as “Gratis”.',
                    ]),
                    'organization_id' => 'ID of the provider offering the product.',
                    'photos' => 'Product photos. An empty list means no photos are available.',
                    'organization' => 'The provider offering the product.',
                ],
            ],
            'VoucherProductVoucherResource' => [
                'description' => implode(' ', [
                    'A product voucher linked to the parent voucher,',
                    'with its amount, product details, and creation date.',
                ]),
                'fields' => [
                    'id' => 'Product voucher ID.',
                    'amount' => 'Amount of the product voucher as a decimal string.',
                    'amount_locale' => 'Voucher amount formatted for display.',
                    'product' => 'The product this voucher is for.',
                    'product.id' => 'Product ID.',
                    'product.name' => 'Product name to display.',
                    'product.organization_id' => 'ID of the provider offering the product.',
                    'created_at' => implode(' ', [
                        'Date and time the product voucher was created,',
                        'in `YYYY-MM-DD HH:mm:ss` format, or `null` if unavailable.',
                    ]),
                    'created_at_locale' => 'Creation date and time formatted for display, or `null` if unavailable.',
                ],
            ],
            'VoucherResource' => [
                'description' => implode(' ', [
                    'A requester’s voucher. A budget voucher (`regular`) has a balance to spend.',
                    'A product voucher (`product`) is tied to a specific product.',
                ]),
                'fields' => [
                    'id' => 'Voucher ID.',
                    'number' => 'Voucher number for display.',
                    'expired' => 'True once either the voucher expiry date or the fund end date has passed.',
                    'deactivated' => 'True if the voucher has been deactivated and can no longer be used for payments.',
                    'external' => 'True if the voucher uses an external system and cannot be redeemed through Forus.',
                    'address' => implode(' ', [
                        'Voucher identifier for the QR code. This is `null` for external vouchers or when the fund',
                        'hides QR codes. Do not display a QR code when this value is `null`.',
                    ]),
                    'type' => '`regular` for a budget voucher, or `product` for a voucher tied to a specific product.',
                    'used' => implode(' ', [
                        'For a `regular` voucher, true when its available balance is zero.',
                        'For a `product` voucher, true when it has at least one transaction.',
                    ]),
                    'amount' => implode(' ', [
                        'Available balance for a budget voucher, or the voucher amount for a product voucher,',
                        'as a decimal string. `null` when the sponsor hides the amount.',
                    ]),
                    'amount_locale' => 'The same amount formatted for display, or `null` when the sponsor hides it.',
                    'product' => 'The product this voucher is for. `null` for a budget voucher.',
                    'offices' => implode(' ', [
                        'For a budget voucher, offices of providers approved for the fund.',
                        'For a product voucher, offices of the provider offering the product.',
                    ]),
                    'transactions' => 'Transaction history for this voucher.',
                    'fund' => 'The fund that issued the voucher.',
                    'product_vouchers' => implode(' ', [
                        'Product vouchers linked to this voucher as children.',
                        'An empty list means there are none.',
                    ]),
                    'last_active_day' => 'Calendar date of the voucher’s expiry, in `YYYY-MM-DD` format.',
                    'last_active_day_locale' => 'Voucher expiry date formatted for display, without the time.',
                    'last_transaction_at' => implode(' ', [
                        'Date the most recent outgoing voucher transaction was created.',
                        '`null` if there are no outgoing transactions.',
                    ]),
                    'last_transaction_at_locale' => implode(' ', [
                        'Date of the most recent outgoing voucher transaction, formatted for display.',
                        '`null` if there are no outgoing transactions.',
                    ]),
                    'expire_at' => implode(' ', [
                        'Voucher expiry date in `YYYY-MM-DD 00:00:00` format.',
                        'Use `expired` to check whether the voucher has expired.',
                    ]),
                    'expire_at_locale' => 'Voucher expiry date and time formatted for display.',
                ],
            ],
            'VoucherTransactionResource' => [
                'description' => implode(' ', [
                    'A transaction in the voucher’s history, with its amount, status,',
                    'and any linked provider, product, or reimbursement.',
                ]),
                'fields' => [
                    'id' => 'Transaction ID.',
                    'address' => 'Unique address identifying the transaction.',
                    'organization_id' => 'ID of the provider linked to the transaction, or `null` if none is linked.',
                    'product_id' => 'ID of the product linked to the transaction, or `null` if none is linked.',
                    'state' => 'Transaction status: `pending`, `success`, or `canceled`.',
                    'state_locale' => 'Transaction status formatted for display.',
                    'target' => 'Transaction target: `provider`, `top_up`, `payout`, or `iban`.',
                    'target_locale' => 'Localized label for the transaction target.',
                    'direction' => '`incoming` for a voucher credit or `outgoing` for a voucher debit.',
                    'amount' => implode(' ', [
                        'Voucher debit or credit amount, as a decimal string.',
                        '`null` when the fund hides amounts.',
                    ]),
                    'amount_locale' => 'Voucher amount formatted for display, or null when hidden.',
                    'amount_extra_cash' => 'Extra amount paid toward a voucher payment. A fully external payment is excluded and can also show "0.00" here.',
                    'amount_extra_cash_locale' => 'Extra amount formatted for display.',
                    'created_at' => implode(' ', [
                        'Date and time the transaction was created,',
                        'in `YYYY-MM-DD HH:mm:ss` format, or `null` if unavailable.',
                    ]),
                    'created_at_locale' => 'Creation date and time formatted for display, or `null` if unavailable.',
                    'transfer_at' => implode(' ', [
                        'Scheduled transfer date and time in `YYYY-MM-DD HH:mm:ss` format,',
                        'or `null` if unset.',
                    ]),
                    'transfer_at_locale' => 'Scheduled transfer date and time formatted for display, or `null` if unset.',
                    ...$requesterTransactionDetails,
                    'reimbursement' => 'Reimbursement linked to the transaction, or `null` if none is linked.',
                    'reimbursement.id' => 'Reimbursement ID.',
                    'reimbursement.code' => 'Reimbursement reference code.',
                    'reimbursement.title' => 'Reimbursement title.',
                ],
            ],
        ],
    ],
    'provider' => [
        'parameters' => [
            'path' => [
                'pass_code' => 'Code from the scanned pass.',
                'reservation_id' => 'ID of the reservation selected from the scan’s reservation list.',
                'product_id' => 'ID of the selected product.',
                'demo_token' => 'Token from the demo transaction.',
                'voucher_address_or_physical_code' => 'Voucher address or physical card code.',
            ],
            'query' => [
                'organization_id' => 'ID of the selected provider organization.',
            ],
        ],
        'info' => [
            'title' => 'Forus Provider Mobile App API',
            'description' => 'Forus Provider Mobile App API.',
        ],
        'endpoints' => [
            'v1.demo.transactions.update' => [
                'description' => implode(' ', [
                    'Update the demo payment identified by the scanned token and return its current state.',
                    'This action does not move funds.',
                ]),
            ],
            'v1.organizations.index' => [
                'description' => implode(' ', [
                    'Choose the organization you’re working for. The list includes organizations where your account',
                    'can scan vouchers. Send the selected organization’s `id` as `organization_id` at checkout.',
                ]),
                'responses' => [
                    200 => ['fields' => ['data' => 'Organizations where the signed-in user can scan vouchers.']],
                ],
            ],
            'v1.payment-methods.index' => [
                'description' => implode(' ', [
                    'Show the methods in the order returned, using `name` as the display label.',
                    'Send the selected `key` as `amount_extra_payment_method` for a voucher shortfall',
                    'or `amount_external_payment_method` for an external payment.',
                ]),
                'responses' => [
                    200 => ['fields' => ['data' => 'Payment methods available at checkout, in display order.']],
                ],
            ],
            'v1.product-categories.index' => [
                'description' => 'Choose a top-level category for a manual charge and send its `id` as `product_category_id`.',
            ],
            'v1.voucher-passes.budget-vouchers.index' => [
                'description' => 'Choose a budget voucher for a manual charge. Its balance may be hidden.',
                'responses' => $paginationResponse() + $inactiveCheckoutPassResponse,
            ],
            'v1.voucher-passes.reservations.quote' => [
                'responses' => $inactiveCheckoutPassResponse,
                'description' => $reservationQuoteDescription,
                'parameters' => ['query' => ['checkout_price' => $checkoutPrice]],
            ],
            'v1.voucher-passes.reservations.index' => [
                'description' => 'Select a reservation to redeem at this provider. Use its reservation ID at checkout.',
                'responses' => $paginationResponse() + $inactiveCheckoutPassResponse,
            ],
            'v1.voucher-passes.products.index' => [
                'description' => 'Choose a provider offer. Each product appears once across eligible vouchers.',
                'responses' => $paginationResponse() + $inactiveCheckoutPassResponse,
            ],
            'v1.voucher-passes.products.vouchers.index' => [
                'description' => 'Choose a voucher and return its `quote` object unchanged when buying the product.',
                'parameters' => ['query' => [
                    'checkout_price' => $productCheckoutPrice,
                ]],
                'responses' => $paginationResponse() + $inactiveCheckoutPassResponse,
            ],
            'v1.voucher-passes.show' => [
                'description' => 'Check the available actions. Counts include all eligible results before pagination.',
                'responses' => $inactiveCheckoutPassResponse,
            ],
            'v1.voucher-passes.transactions.store' => [
                'responses' => $inactiveCheckoutPassResponse,
                'description' => implode(' ', [
                    'For a manual charge, send voucher_id, amount and product_category_id.',
                    'Choose a top-level category from GET `/api/mobile/provider/v1/product-categories`.',
                    'For manual charges, amount accepts a number or decimal string from 0.02 to the available balance.',
                    'For a manual charge with a shortfall, send `amount_extra` and `amount_extra_payment_method`.',
                    'If supplied, `amount_extra` accepts 0.02 to {maximum_extra_cash} with up to two decimal places.',
                    'For a purchase, send `product_id` and `voucher_id`.',
                    'When the product requires a price, repeat the `checkout_price` used to get voucher choices.',
                    $productPaymentDescription,
                    $reservationPaymentDescription,
                    'Choose a key from GET `/api/mobile/provider/v1/payment-methods`.',
                    'Omit the corresponding method when there is nothing to collect.',
                ]),
            ],

            'v1.identity.proxy.token' => [
                'summary' => 'Create a QR login request.',
                'description' => implode(' ', [
                    'Use the returned `auth_token` for the QR code.',
                    'Keep the `access_token` on the device that started the login so it can check for approval.',
                ]),
                'responses' => [
                    201 => ['fields' => [
                        'access_token' => $loginRequestToken,
                        'auth_token' => 'Token to encode in the login QR code for a signed-in device to scan.',
                    ]],
                ],
            ],
            'v1.identity.proxy.authorize.token' => [
                'summary' => 'Approve a QR login request.',
                'description' => implode(' ', [
                    'From a signed-in device, send the `auth_token` from the scanned QR code',
                    'to approve the pending login for the same account.',
                ]),
                'responses' => [
                    200 => ['fields' => ['success' => 'True when the QR login request has been approved.']],
                    404 => [
                        'description' => 'Login token not found.',
                    ],
                ],
            ],
            'v1.vouchers.products.index' => [
                'description' => 'Choose an offer available from the selected provider for this voucher.',
                'responses' => $paginationResponse(),
            ],
            'v1.vouchers.products.quote' => [
                'description' => 'Check the amounts and return `data.quote` unchanged when buying the product.',
                'parameters' => ['query' => [
                    'checkout_price' => $productCheckoutPrice,
                ]],
            ],
            'v1.vouchers.reservations.quote' => [
                'description' => $reservationQuoteDescription,
                'parameters' => ['query' => ['checkout_price' => $checkoutPrice]],
            ],
            'v1.vouchers.reservations.index' => [
                'description' => 'Choose a reservation redeemable with this voucher at the selected provider.',
                'responses' => $paginationResponse(),
            ],
            'v1.transactions.index' => [
                'description' => 'List your transactions for the selected provider, including earlier payments.',
                'responses' => $paginationResponse(),
                'parameters' => [
                    'query' => [
                        'q' => 'Search provider transactions.',
                        'state' => 'Filter by transaction status.',
                        'fund_state' => 'Filter by the issuing fund’s status.',
                        'from' => 'Earliest transaction date to include.',
                        'to' => 'Latest transaction date to include.',
                        'amount_min' => 'Minimum transaction amount in euros, inclusive.',
                        'amount_max' => 'Maximum transaction amount in euros, inclusive.',
                        'order_by' => 'Transaction field to sort by.',
                        'order_dir' => 'Sort in ascending or descending order.',
                        'organization_id' => 'Selected provider organization. Requires `{scan_permission}` permission.',
                    ],
                ],
            ],
            'v1.vouchers.show' => [
                'description' => 'Check which actions the selected provider can take with the scanned voucher.',
            ],
            'v1.vouchers.transactions.store' => [
                'description' => implode(' ', [
                    'Use the scanned voucher at the selected provider. For a charge, send `amount` and a top-level',
                    '`product_category_id`. For a purchase, send `product_id`.',
                    'When the product requires a price, repeat the `checkout_price` used to get the quote.',
                    $productPaymentDescription,
                    $reservationPaymentDescription,
                    'The same redemption rules apply when scanning the reservation voucher itself.',
                ]),
                'responses' => [
                    403 => ['description' => 'Payment throttled or access denied. Possible causes include {causes}.'],
                    404 => ['description' => 'Voucher, provider organization, product or reservation unavailable.'],
                    422 => ['description' => 'Invalid payment fields or an amount that differs from the quote.'],
                ],
            ],
        ],
        'schemas' => [
            'CheckoutVoucherRequest' => [
                'description' => 'Select the provider organization to use for this voucher checkout.',
            ],
            'CheckoutVoucherPassRequest' => [
                'description' => 'Scan a pass for the selected provider.',
            ],
            'IdentityAuthorizeTokenRequest' => [
                'description' => 'Approve a QR sign-in request.',
                'fields' => [
                    'auth_token' => 'Authorization token from the login QR code.',
                ],
            ],
            'IndexPassCheckoutRequest' => [
                'description' => 'List checkout options for the scanned pass and selected provider.',
            ],
            'IndexPassProductVoucherChoicesRequest' => [
                'description' => 'List vouchers that can pay for the selected offer.',
            ],
            'IndexVoucherCheckoutRequest' => [
                'description' => 'List checkout options for the selected provider and voucher.',
            ],
            'QuoteVoucherProductRequest' => [
                'description' => 'Get a quote for the selected product and voucher.',
            ],
            'QuoteReservationRequest' => [
                'description' => 'Calculate the reservation payment using the entered checkout price.',
            ],
            'IndexTransactionsRequest' => [
                'description' => 'Search and sort provider transactions.',
            ],
            'UpdateTransactionRequest' => [
                'description' => 'Update a demo transaction.',
                'fields' => [
                    'state' => 'New status of the demo transaction.',
                ],
            ],
            'StorePassTransactionRequest' => [
                'description' => 'Charge a budget voucher, purchase a product or redeem a reservation using a scanned pass.',
                'fields' => $passPaymentFields,
            ],
            'DemoTransactionState' => [
                'description' => implode(' ', [
                    'Status of a demo payment: `pending`, `accepted` or `rejected`.',
                    'Demo payments do not move funds.',
                ]),
            ],
            'FundState' => [
                'description' => 'Current status of the issuing fund: `waiting`, `active`, `paused` or `closed`.',
            ],
            'VoucherTransactionPaymentMethod' => [
                'description' => implode(' ', [
                    'How the customer paid the amount collected directly by the provider.',
                    'Use `GET /payment-methods` for the current choices and their localized labels.',
                ]),
            ],
            'DemoTransactionResource' => [
                'description' => 'The result of a demo payment, including its status and creation time.',
                'fields' => [
                    'id' => 'Demo transaction ID.',
                    'state' => 'Demo payment status: `pending`, `accepted`, or `rejected`.',
                    ...$creationFields,
                ],
            ],
            'VoucherPassResource' => [
                'description' => implode(' ', [
                    'The checkout options available to the selected provider after scanning a pass.',
                    'Shows whether the provider can charge an amount and how many reservations and products',
                    'are available.',
                ]),
                'fields' => [
                    'id' => 'ID of the scanned pass.',
                    'can_charge_amount' => 'Whether the selected provider can charge an amount to a budget voucher on this pass.',
                    'redeemable_reservations_count' => 'Number of reservations the selected provider can redeem through this pass.',
                    'purchasable_products_count' => implode(' ', [
                        'Number of distinct products the selected provider can sell through this pass.',
                        'A product counts once even if several vouchers can pay for it.',
                    ]),
                ],
            ],
            'PassBudgetVoucherResource' => [
                'description' => implode(' ', [
                    'A budget voucher the provider can charge through the scanned pass.',
                    'Includes the issuing fund and the balance when visible.',
                ]),
                'fields' => $passVoucherFields,
            ],
            'PassProductResource' => [
                'description' => implode(' ', [
                    'An offer available to the selected provider,',
                    'with its photo and advertised price or discount.',
                ]),
                'fields' => [
                    'id' => 'Product ID. Use this to list voucher choices or submit a purchase.',
                    'name' => 'Product name.',
                    'checkout_price_required' => 'Whether the provider must enter a price for a quote and payment.',
                    'price_type' => 'Regular, free, fixed discount, percentage discount or informational.',
                    'price' => implode(' ', [
                        'Product’s base price as a decimal string.',
                        'When checkout pricing is required, the catalog zero is a placeholder.',
                        'Use the quote to determine what the customer pays.',
                    ]),
                    'price_locale' => 'Price label formatted for display, including free offers and discounts.',
                    'photo' => 'First product photo, or `null` if unavailable.',
                ],
            ],
            'PaymentQuoteResource' => [
                'description' => $paymentQuoteDescription,
                'fields' => $paymentQuoteFields,
            ],
            'ReservationQuoteResource' => [
                'description' => 'Amounts for a reservation at the entered checkout price.',
                'fields' => [
                    'quote' => $paymentQuoteDescription,
                    'price_after_discount' => 'Sale price in euros. Equals the entered price for informational offers.',
                    ...$productQuoteFields,
                ],
            ],
            'PassReservationResource' => [
                'description' => implode(' ', [
                    'A reservation the selected provider can redeem.',
                    'Includes the reserved product, the person’s details and any amount to collect directly.',
                ]),
                'fields' => [
                    'id' => 'Reservation ID. Send this as `reservation_id` to redeem the reservation.',
                    'code' => 'Reservation code shown to the requester and provider.',
                    'payment_source' => 'Payment source saved when the reservation was made.',
                    'checkout_price_required' => 'Whether the provider must enter a price before redemption.',
                    'price_type' => 'Price type saved on the reservation.',
                    'price_discount' => 'Reserved discount in euros or percent, according to the price type.',
                    'amount_external' => 'Amount to collect. Zero means nothing is due. When `checkout_price_required` '
                        . 'is true, this field is null. Use the amount returned by the quote.',
                    'amount_external_locale' => 'External amount formatted for display, or null until quoted.',
                    'product_id' => 'ID of the reserved product.',
                    'product_name' => 'Name of the reserved product.',
                    'product_photo' => 'First photo of the reserved product, if available.',
                    'fund_organization_name' => 'Name of the organization that issued the voucher.',
                    'first_name' => 'First name recorded on the reservation, if provided.',
                    'last_name' => 'Last name recorded on the reservation, if provided.',
                    'birth_date' => 'Date of birth recorded on the reservation, if provided.',
                    'birth_date_locale' => 'Date of birth formatted for display.',
                    ...$creationFields,
                    'expire_at' => 'Last day to redeem the reservation, in YYYY-MM-DD format.',
                    'expire_at_locale' => 'Last day to redeem the reservation, formatted as a local date.',
                ],
            ],
            'PassProductVoucherChoiceResource' => [
                'description' => implode(' ', [
                    'A voucher that can be used for the selected product.',
                    'Shows how much will be charged to the voucher and how much the provider should collect separately.',
                ]),
                'fields' => [
                    ...$passVoucherFields,
                    'type' => 'Type of the selected voucher, `regular` or `product`.',
                    'quote' => $paymentQuoteDescription,
                    ...$productQuoteFields,
                ],
            ],
            'ProviderOrganizationResource' => [
                'description' => 'A provider organization you can select after signing in.',
                'fields' => $allowedOrganizationFields,
            ],
            'PaymentMethodResource' => [
                'description' => 'A payment method for money collected by the provider.',
                'fields' => [
                    'key' => 'Value to send when recording this payment method.',
                    'name' => 'Localized payment method name for display.',
                ],
            ],
            'VoucherResource' => [
                'description' => 'The actions available to the selected provider for this voucher.',
                'fields' => [
                    'id' => 'ID of the scanned voucher.',
                    'type' => 'Voucher type: `regular` for a budget voucher or `product` for an issued product voucher.',
                    'fund' => 'Fund that issued the voucher.',
                    'fund.id' => 'ID of the issuing fund.',
                    'fund.name' => 'Name of the issuing fund.',
                    'fund.state' => 'Current state of the issuing fund.',
                    'fund.organization' => 'Organization that sponsors the fund.',
                    'fund.organization.id' => 'Sponsor organization ID.',
                    'fund.organization.name' => 'Sponsor organization name.',
                    'fund.organization.email' => 'Sponsor contact email, or `null` if unavailable.',
                    'fund.organization.phone' => 'Sponsor contact phone number, or `null` if unavailable.',
                    'fund.organization.logo' => 'Sponsor logo, or `null` if unavailable.',
                    'fund.logo' => 'Fund logo, or `null` if unavailable.',
                    ...Arr::prependKeysWith($mediaFields, 'fund.logo.'),
                    'balance' => 'Available balance as a decimal string, or `null` when unavailable to the provider.',
                    'balance_locale' => 'Available balance formatted for display, or `null` when unavailable.',
                    'can_charge_amount' => 'Whether the selected provider can enter an amount to charge to this voucher.',
                    'redeemable_reservations_count' => 'Number of reservations the selected provider can redeem through this voucher.',
                    'purchasable_products_count' => 'Number of distinct products the selected provider can sell through this voucher.',
                    'product' => 'Product this voucher was issued for, or `null` for a budget voucher.',
                    'reservation_id' => 'ID of the reservation this voucher was issued for, or `null` if issued without one.',
                ],
            ],
            'VoucherProductQuoteResource' => [
                'description' => 'How much this voucher pays and how much the provider collects separately.',
                'fields' => [...$productQuoteFields, 'quote' => $paymentQuoteDescription],
            ],
            'ProviderVoucherTransactionEmployeeResource' => [
                'description' => implode(' ', [
                    'An entry in the provider’s transaction history, with the fund, provider,',
                    'any linked product, and the provider’s note.',
                ]),
                'fields' => [
                    ...$transactionFields,
                    'note' => 'Provider’s note on the transaction, or `null` if unavailable.',
                    'organization' => 'Provider that accepted the payment.',
                    'organization.id' => 'Provider organization ID.',
                    'organization.name' => 'Provider name.',
                    'organization.logo' => 'Provider logo, or `null` if unavailable.',
                    'product' => 'Product paid for, or `null` if none is linked.',
                    'product.id' => 'Product ID.',
                    'product.name' => 'Product name.',
                    'product.organization_id' => 'ID of the provider offering the product.',
                    'product.photos' => 'Product photos.',
                    'fund' => 'Fund that issued the voucher.',
                    'fund.id' => 'Fund ID.',
                    'fund.name' => 'Fund name.',
                    'fund.organization_id' => 'ID of the fund sponsor.',
                    'fund.organization' => 'Sponsor organization responsible for the fund.',
                    'fund.organization.id' => 'Sponsor organization ID.',
                    'fund.organization.name' => 'Sponsor organization name.',
                ],
            ],
            'VoucherTransactionResource' => [
                'description' => 'A payment with its status, platform settlement and amount collected separately.',
                'fields' => [
                    ...$transactionFields,
                    'state_locale' => 'Transaction status formatted for display.',
                    'target' => 'Transaction target: `provider`, `top_up`, `payout`, or `iban`.',
                ],
            ],
            'StoreVoucherTransactionRequest' => [
                'description' => 'Charge the scanned voucher, purchase a product or redeem a reservation.',
                'fields' => Arr::except($passPaymentFields, ['voucher_id']),
            ],
        ],
    ],
];
