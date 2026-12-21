<?php

use App\Modules\DCP\Http\Controllers\DCPOrderBulksController;
use App\Modules\DCP\Http\Controllers\DCPOrdersController;
use App\Modules\RequesterImport\Http\Controllers\RequesterImportRowsController;
use App\Modules\VoucherPass\Http\Controllers\Requester\VoucherPassesController as RequesterVoucherPassesController;
use App\Modules\VoucherPass\Http\Controllers\VoucherPassDCPController;
use App\Modules\VoucherPass\Http\Controllers\VoucherPassesController;
use Illuminate\Routing\Router;
use Illuminate\Support\Env;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

/** @var Router $router */
$router = resolve('router');

/**
 * Public api routes.
 */
$router->group([], static function () use ($router) {
    $router->resource('tags', "Api\Platform\TagsController")->only('index', 'show');
    $router->resource('funds', "Api\Platform\FundsController")->only('index', 'show');
    $router->resource('search', "Api\Platform\SearchController")->only('index');
    $router->resource('organizations', "Api\Platform\OrganizationsController")->only('index');
    $router->resource('business-types', "Api\Platform\BusinessTypeController")->only('index', 'show');
    $router->resource('product-categories', "Api\Platform\ProductCategoriesController")->only('index', 'show');

    if (config('forus.features.webshop.funds.fund_requests', false)) {
        $router->resource(
            'funds/{fund}/requests',
            "Api\Platform\Funds\FundRequestsController",
            [
                'only' => [
                    'index', 'show', 'store',
                ],
                'parameters' => [
                    'requests' => 'fund_request',
                ],
            ],
        );

        $router->post(
            'funds/{fund}/requests/validate',
            "Api\Platform\Funds\FundRequestsController@storeValidate"
        );

        $router->resource(
            'funds/{fund}/requests/{fund_request}/records',
            "Api\Platform\Funds\Requests\FundRequestRecordsController",
            [
                'only' => [
                    'index', 'show',
                ],
                'parameters' => [
                    'records' => 'fund_request_record',
                ],
            ],
        );
    }

    $router->resource(
        'offices',
        "Api\Platform\OfficesController",
        [
            'only' => [
                'index', 'show',
            ],
        ],
    );

    $router->post('pre-checks/calculate', 'Api\Platform\PreCheckController@calculateTotals');
    $router->post('pre-checks/download-pdf', 'Api\Platform\PreCheckController@downloadPDF')->name('pre-check.download-pdf');

    $router->resource('pre-checks', "Api\Platform\PreCheckController")
        ->only('index');

    $router->get('products/sample', "Api\Platform\ProductsController@sample");
    $router->get('products/{product_with_trashed}/reservation-options', 'Api\Platform\ProductsController@reservationOptions');
    $router->post('products/{product}/bookmark', "Api\Platform\ProductsController@bookmark");
    $router->post('products/{product}/remove-bookmark', "Api\Platform\ProductsController@removeBookmark");

    $router->resource('products', "Api\Platform\ProductsController")
        ->only('index');

    $router->resource('products', "Api\Platform\ProductsController")
        ->parameter('product', 'product_with_trashed')
        ->only('show');

    $router->get(
        'config/{type}',
        'Api\Platform\ConfigController@getConfig'
    );

    $router->resource(
        'providers',
        "Api\Platform\ProvidersController",
        [
            'only' => [
                'index', 'show',
            ],
            'parameters' => [
                'providers' => 'organization',
            ],
        ],
    );

    $router->resource(
        'organizations.funds.providers',
        "Api\Platform\Organizations\Funds\FundProviderController",
        [
            'only' => [
                'index', 'show',
            ],
            'parameters' => [
                'providers' => 'organization_fund',
            ],
        ],
    );

    $router->post(
        'organizations/{organization}/funds/{fund}/archive',
        "Api\Platform\Organizations\FundsController@archive"
    );

    $router->post(
        'organizations/{organization}/funds/{fund}/unarchive',
        "Api\Platform\Organizations\FundsController@unArchive"
    );

    $router->resource(
        'organizations.funds',
        "Api\Platform\Organizations\FundsController",
        [
            'only' => [
                'index', 'show',
            ],
        ],
    );

    $router->resource(
        'organizations.fund-forms',
        "Api\Platform\Organizations\FundFormsController",
        [
            'only' => [
                'index', 'show',
            ],
        ],
    );

    $router->resource(
        'organizations.reimbursement-categories',
        "Api\Platform\Organizations\ReimbursementCategoriesController",
        [
            'only' => [
                'index', 'show', 'update', 'store', 'destroy',
            ],
        ],
    );

    $router->group(['prefix' => 'identity-providers/entra'], static function (Router $router) {
        $router
            ->get('oidc/callback', 'Api\Platform\IdentityProviderCallbackController@oidcCallback')
            ->middleware('throttle:identity-providers-entra-callbacks-and-exchanges')
            ->name('identityProviderEntraOidcCallback');

        $router
            ->get('admin-consent/callback', 'Api\Platform\IdentityProviderCallbackController@adminConsentCallback')
            ->middleware('throttle:identity-providers-entra-callbacks-and-exchanges')
            ->name('identityProviderEntraAdminConsentCallback');

        $router
            ->post('login', 'Api\Platform\IdentityProviderLoginController@login')
            ->middleware('throttle:identity-providers-entra-authorization');

        $router
            ->post('exchange', 'Api\Platform\IdentityProviderLoginController@exchange')
            ->middleware('throttle:identity-providers-entra-callbacks-and-exchanges');
    });

    $router->middleware('domain.digid')->group(function (Router $router) {
        $router->post('/digid', 'DigIdController@start')->name('digidStart');
        $router->post('/digid/complete', 'DigIdController@complete')->name('digidComplete');
        $router->get('/digid/{digid_session_uid}/resolve', 'DigIdController@resolve')->name('digidResolve');
    });

    $router->group([], function (Router $router) {
        $router->post('/tvs', 'TvsController@start')->name('tvs.start');
        $router->post('/tvs/complete', 'TvsController@complete')->name('tvs.complete');
        $router->get('/tvs/resolve', 'TvsController@resolve')->name('tvs.resolve');
        $router->get('/tvs/metadata', 'TvsController@metadata')->name('tvs.metadata');
    });

    $router->resource('provider-invitations', "Api\Platform\FundProviderInvitationsController")
        ->parameter('provider-invitations', 'fund_provider_invitation_token')
        ->only('show', 'update');

    $router->get('/bank-connections/redirect', "Api\Platform\BankConnectionsController@redirect")->name('bankOauthRedirect');
});

$router->post('/share/sms', 'Api\Platform\ShareController@sendSms');
$router->post('/share/email', 'Api\Platform\ShareController@sendEmail');

/**
 * Authorization required.
 */
$router->group(['middleware' => 'api.auth'], static function () use ($router) {
    $router->get('/identity-providers/entra/links', 'Api\Platform\IdentityProviderLinksController@index');

    $router
        ->post(
            '/identity-providers/entra/links/{identity_provider_oidc_session}/complete',
            'Api\Platform\IdentityProviderLinksController@complete',
        )
        ->middleware('throttle:identity-providers-entra-callbacks-and-exchanges');

    $router
        ->post(
            '/identity-providers/entra/connections/{identity_provider_connection}/links',
            'Api\Platform\IdentityProviderLinksController@store',
        )
        ->middleware('throttle:identity-providers-entra-authorization');

    $router->delete('/identity-providers/entra/links/{identity_provider_link}', 'Api\Platform\IdentityProviderLinksController@destroy');

    $router->get('/profile', "Api\Platform\ProfileController@profile");
    $router->patch('/profile', "Api\Platform\ProfileController@updateProfile");

    // Organizations
    $router->group(['prefix' => 'organizations/{organization}'], function () use ($router) {
        $router->patch('roles', "Api\Platform\OrganizationsController@updateRoles");
        $router->patch('bank-fields', "Api\Platform\OrganizationsController@updateBankStatementFields");
        $router->patch('update-reservation-fields', "Api\Platform\OrganizationsController@updateReservationFields");
        $router->patch('update-accept-reservations', "Api\Platform\OrganizationsController@updateAcceptReservations");
        $router->get('features', "Api\Platform\OrganizationsController@getFeatures");

        $router->get(
            'identity-providers/entra',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@current',
        );

        $router->get(
            'identity-providers/entra/connections/{identity_provider_connection}',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@show',
        );

        $router->get(
            'identity-providers/entra/connections',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@history',
        );

        $router->get(
            'identity-providers/entra/connections/{identity_provider_connection}/events',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@events',
        );

        $router
            ->post(
                'identity-providers/entra/consent',
                'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@startConsent',
            )
            ->middleware('throttle:identity-providers-entra-authorization');

        $router->post(
            'identity-providers/entra/connections/{identity_provider_connection}/pause',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@pause',
        );

        $router->post(
            'identity-providers/entra/connections/{identity_provider_connection}/resume',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@resume',
        );

        $router->post(
            'identity-providers/entra/connections/{identity_provider_connection}/disconnect',
            'Api\Platform\Organizations\IdentityProviders\IdentityProviderConnectionsController@disconnect',
        );

        $router->group([
            'prefix' => 'identity-providers/entra/connections/{identity_provider_connection}/scim-credentials',
            'namespace' => 'Api\Platform\Organizations\IdentityProviders',
        ], function () use ($router) {
            $router->post('', 'IdentityProviderScimCredentialsController@store');
            $router->delete('{scim_credential}', 'IdentityProviderScimCredentialsController@destroy');
        });
    });

    $router->resource('organizations', "Api\Platform\OrganizationsController")
        ->only('show', 'store', 'update');

    // Roles
    $router->resource('roles', "Api\Platform\RolesController")
        ->only('index', 'show');

    $router->post('funds/{fund}/apply', "Api\Platform\FundsController@apply")->name('fund.apply');
    $router->post('funds/{fund}/check', "Api\Platform\FundsController@check")->name('fund.check');

    $router->get('funds/{fund}/prefills', "Api\Platform\FundsController@getPrefills");

    $router
        ->resource('vouchers/{voucher_number_or_address}/physical-cards', 'Api\Platform\Vouchers\PhysicalCardsController')
        ->parameter('physical-cards', 'physical_card')
        ->only('store', 'destroy');

    $router
        ->resource('vouchers/{voucher_number_or_address}/physical-card-requests', 'Api\Platform\Vouchers\PhysicalCardRequestsController')
        ->parameter('physical-cards', 'physical_card')
        ->only('index', 'store', 'show');

    $router->post(
        'vouchers/{voucher_number_or_address}/physical-card-requests/validate',
        'Api\Platform\Vouchers\PhysicalCardRequestsController@storeValidate',
    );

    $router
        ->resource('vouchers', "Api\Platform\VouchersController")
        ->parameter('vouchers', 'voucher_number_or_address')
        ->only('index', 'show', 'destroy');

    $router->post('vouchers/{voucher_number_or_address}/send-email', "Api\Platform\VouchersController@sendEmail");
    $router->post('vouchers/{voucher_number_or_address}/share', "Api\Platform\VouchersController@shareVoucher");
    $router->post('vouchers/{voucher_number_or_address}/deactivate', "Api\Platform\VouchersController@deactivate");

    $router->get('voucher-passes', [RequesterVoucherPassesController::class, 'index']);

    $router->get('voucher-passes/{voucherPass}', [RequesterVoucherPassesController::class, 'show'])
        ->whereNumber('voucherPass');

    $router->patch('voucher-passes/{voucherPass}/owner-deactivation', [
        RequesterVoucherPassesController::class, 'updateOwnerDeactivation',
    ])->whereNumber('voucherPass');

    $router->get('voucher-passes/{voucherPass}/vouchers', [RequesterVoucherPassesController::class, 'vouchers'])
        ->whereNumber('voucherPass');

    $router->get('voucher-passes/{voucherPass}/reservations', [RequesterVoucherPassesController::class, 'reservations'])
        ->whereNumber('voucherPass');

    $router->get('voucher-passes/{voucherPass}/transactions', [
        RequesterVoucherPassesController::class, 'webshopTransactions',
    ])
        ->whereNumber('voucherPass');

    $router->resource('physical-cards', "Api\Platform\PhysicalCardsController")
        ->only('index');

    $router
        ->resource('reimbursements', "Api\Platform\ReimbursementsController")
        ->only('index', 'store', 'show', 'update', 'destroy');

    $router->post(
        'product-reservations/{reservation}/extra-payment/checkout',
        "Api\Platform\ProductReservationsController@checkoutExtraPayment"
    );

    $router->post(
        'product-reservations/{reservation}/cancel',
        "Api\Platform\ProductReservationsController@cancel"
    );

    $router->resource('product-reservations', "Api\Platform\ProductReservationsController")
        ->only('index', 'store', 'show');

    $router->post('product-reservations/validate-fields', "Api\Platform\ProductReservationsController@validateFields");
    $router->post('product-reservations/validate-address', "Api\Platform\ProductReservationsController@validateAddress");

    $router->group(['prefix' => '/provider'], static function () use ($router) {
        $router->resource('vouchers', "Api\Platform\Provider\VouchersController")
            ->parameter('vouchers', 'voucher_address_or_physical_code')
            ->only('show');

        $router->resource('vouchers.product-vouchers', "Api\Platform\Provider\Vouchers\ProductVouchersController")
            ->parameter('product-vouchers', 'product_voucher_token_address')
            ->parameter('vouchers', 'voucher_address_or_physical_code')
            ->only('index');

        $router->resource('vouchers.products', "Api\Platform\Provider\Vouchers\ProductsController")
            ->parameter('vouchers', 'voucher_address_or_physical_code')
            ->parameter('products', 'products')
            ->only('index', 'show');

        $router->resource('vouchers.transactions', "Api\Platform\Vouchers\TransactionsController")
            ->parameter('vouchers', 'voucher_address_or_physical_code')
            ->parameter('transactions', 'transaction_address')
            ->only('store');

        $router->resource('transactions', "Api\Platform\Provider\TransactionsController")
            ->parameter('transactions', 'transaction_address')
            ->only('index');
    });

    $router->post('funds/redeem', "Api\Platform\FundsController@redeem");

    $router->resource(
        'sponsor/{organization_id}/vouchers/{voucher}/physical-cards',
        "Api\Platform\Organizations\Sponsor\Vouchers\PhysicalCardsController",
        [
            'only' => [
                'store', 'destroy',
            ],
            'params' => [
                'physical-cards' => 'physical_card',
            ],
        ],
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/{voucher_token_address}/physical-card-requests/validate',
        "Api\Platform\Organizations\Sponsor\Vouchers\PhysicalCardRequestsController@storeValidate"
    );

    $router->resource(
        'organizations/{organization}/sponsor/vouchers/{voucher_token_address}/physical-card-requests',
        "Api\Platform\Organizations\Sponsor\Vouchers\PhysicalCardRequestsController"
    )->parameters([
        'physical-cards' => 'physical_card',
    ])->only('index', 'store');

    $router->resource(
        'organizations/{organization}/sponsor/product-reservations',
        "Api\Platform\Organizations\Sponsor\ProductReservationsController",
    )->only('index');

    // todo: deprecated, moved store endpoint to separate route provider/vouchers.transactions
    if (!Env::get('DISABLE_FALLBACK_TRANSACTIONS', false)) {
        $router->post(
            'vouchers/{voucher_address_or_physical_code}/transactions',
            'Api\Platform\Vouchers\TransactionsController@store',
        )->name('vouchers.transactions.store');
    }

    $router->resource(
        'demo/transactions',
        "Api\Platform\Vouchers\DemoTransactionController",
    )->parameters([
        'transactions' => 'demo_token',
    ])->only('store', 'show', 'update');

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/cms',
        "Api\Platform\Organizations\ImplementationsController@updateCms",
    );

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/email',
        "Api\Platform\Organizations\ImplementationsController@updateEmail",
    );

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/email-branding',
        "Api\Platform\Organizations\ImplementationsController@updateEmailBranding",
    );

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/pre-check-banner',
        "Api\Platform\Organizations\ImplementationsController@updatePreCheckBanner",
    );

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/digid',
        "Api\Platform\Organizations\ImplementationsController@updateDigiD",
    );

    $router->patch(
        'organizations/{organization}/implementations/{implementation}/auth-page',
        "Api\Platform\Organizations\ImplementationsController@updateAuthPage",
    );

    $router->resource(
        'organizations/{organization}/implementations',
        "Api\Platform\Organizations\ImplementationsController"
    )->only('index', 'show');

    $router->post(
        'organizations/{organization}/implementations/{implementation}/pages/validate-blocks',
        "Api\Platform\Organizations\Implementations\ImplementationPagesController@storeBlocksValidate",
    );

    $router->get(
        'organizations/{organization}/implementations/{implementation}/pages/cms-block-configs',
        "Api\Platform\Organizations\Implementations\ImplementationPagesController@cmsBlockConfigs",
    );

    $router->post(
        'organizations/{organization}/implementations/{implementation}/pages/validate-cms-blocks',
        "Api\Platform\Organizations\Implementations\ImplementationPagesController@storeCmsBlocksValidate",
    );

    $router->resource(
        'organizations/{organization}/implementations/{implementation}/pages',
        "Api\Platform\Organizations\Implementations\ImplementationPagesController"
    )->parameters([
        'pages' => 'implementationPage',
    ])->only('index', 'store', 'show', 'update', 'destroy');

    $router->resource(
        'organizations/{organization}/implementations/{implementation}/social-medias',
        "Api\Platform\Organizations\Implementations\ImplementationSocialMediaController"
    )->parameters([
        'social-media' => 'implementation_social_media',
    ])->only('index', 'store', 'show', 'update', 'destroy');

    $router->resource(
        'organizations/{organization}/implementations/{implementation}/system-notifications',
        "Api\Platform\Organizations\Implementations\SystemNotificationsController"
    )->only('index', 'show', 'update');

    $router->post(
        'organizations/{organization}/implementations/{implementation}/pre-checks/sync',
        "Api\Platform\Organizations\Implementations\PreCheckController@syncPreChecks"
    );

    $router->resource(
        'organizations/{organization}/implementations/{implementation}/pre-checks',
        "Api\Platform\Organizations\Implementations\PreCheckController"
    )->only('index');

    $router->resource(
        'organizations/{organization}/provider-invitations',
        'Api\Platform\Organizations\FundProviderInvitationsController'
    )->parameters([
        'provider-invitations' => 'fund_provider_invitations',
    ])->only('index', 'show', 'update');

    $router->post(
        'organizations/{organization}/funds/criteria/validate',
        "Api\Platform\Organizations\FundsController@storeCriteriaValidate",
    );

    $router->post(
        'organizations/{organization}/faq/validate',
        "Api\Platform\Organizations\FaqController@storeValidate",
    );

    $router->post(
        'organizations/{organization}/funds/{fund}/top-up',
        "Api\Platform\Organizations\FundsController@topUp",
    );

    $router->resource(
        'organizations.funds.top-up-transactions',
        "Api\Platform\Organizations\Funds\FundTopUpTransactionsController",
    );

    $router->patch(
        'organizations/{organization}/funds/{fund}/criteria/validate',
        "Api\Platform\Organizations\FundsController@updateCriteriaValidate",
    );

    $router->patch(
        'organizations/{organization}/funds/{fund}/criteria',
        "Api\Platform\Organizations\FundsController@updateCriteria",
    );

    $router->patch(
        'organizations/{organization}/funds/{fund}/backoffice',
        "Api\Platform\Organizations\FundsController@updateBackoffice",
    );

    $router->post(
        'organizations/{organization}/funds/{fund}/backoffice-test',
        "Api\Platform\Organizations\FundsController@testBackofficeConnection",
    );

    $router->patch(
        'organizations/{organization}/transfer-ownership',
        "Api\Platform\OrganizationsController@transferOwnership",
    );

    $router->resource(
        'organizations.funds',
        "Api\Platform\Organizations\FundsController"
    )->only('store', 'update', 'destroy');

    $router->resource(
        'organizations.fund-physical-card-types',
        "Api\Platform\Organizations\FundPhysicalCardTypesController"
    )->only('index', 'store', 'update', 'destroy');

    $router->get(
        'organizations/{organization}/funds/{fund}/identities/export',
        "Api\Platform\Organizations\Funds\IdentitiesController@export",
    );

    $router->get(
        'organizations/{organization}/funds/{fund}/identities/export-fields',
        "Api\Platform\Organizations\Funds\IdentitiesController@exportFields",
    );

    $router->post(
        'organizations/{organization}/funds/{fund}/identities/notification',
        "Api\Platform\Organizations\Funds\IdentitiesController@sendIdentityNotification",
    );

    $router->resource(
        'organizations.funds.identities',
        "Api\Platform\Organizations\Funds\IdentitiesController"
    )->only('index', 'show');

    $router->resource(
        'organizations.funds.provider-invitations',
        "Api\Platform\Organizations\Funds\FundProviderInvitationsController",
    )->parameters([
        'provider-invitations' => 'fund_provider_invitations',
    ])->only('index', 'show', 'store');

    if (config('forus.features.dashboard.organizations.funds.fund_requests', false)) {
        $router->get(
            'organizations/{organization}/fund-requests/{fund_request}/formula',
            "Api\Platform\Organizations\FundRequestsController@formula"
        );

        $router->get(
            'organizations/{organization}/fund-requests/{fund_request}/profile-copy-preview',
            "Api\Platform\Organizations\FundRequestsController@profileCopyPreview"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/assign',
            "Api\Platform\Organizations\FundRequestsController@assign"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/resign',
            "Api\Platform\Organizations\FundRequestsController@resign"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/assign-employee',
            "Api\Platform\Organizations\FundRequestsController@assignEmployee"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/resign-employee',
            "Api\Platform\Organizations\FundRequestsController@resignEmployee"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/approve',
            "Api\Platform\Organizations\FundRequestsController@approve"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/decline',
            "Api\Platform\Organizations\FundRequestsController@decline"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/disregard',
            "Api\Platform\Organizations\FundRequestsController@disregard"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/disregard-undo',
            "Api\Platform\Organizations\FundRequestsController@disregardUndo"
        );

        $router->patch(
            'organizations/{organization}/fund-requests/{fund_request}/approve-missed-records',
            "Api\Platform\Organizations\FundRequestsController@approveMissedRecords"
        );

        $router->resource(
            'organizations/{organization}/fund-requests/{fund_request}/records',
            "Api\Platform\Organizations\FundRequests\FundRequestRecordsController"
        )->parameters([
            'records' => 'fund_request_record',
        ])->only('index', 'show', 'update', 'store');

        $router->resource(
            'organizations/{organization}/fund-requests/{fund_request}/clarifications',
            "Api\Platform\Organizations\FundRequests\FundRequestClarificationsController"
        )->parameters([
            'clarifications' => 'fund_request_clarification',
        ])->only('index', 'store', 'show', 'update');

        $router->post(
            'organizations/{organization}/fund-requests/{fund_request}/clarifications/{fund_request_clarification}/close',
            "Api\Platform\Organizations\FundRequests\FundRequestClarificationsController@close"
        );

        $router->get(
            'organizations/{organization}/fund-requests/export-fields',
            "Api\Platform\Organizations\FundRequestsController@getExportFields"
        );

        $router->get(
            'organizations/{organization}/fund-requests/export',
            "Api\Platform\Organizations\FundRequestsController@export"
        );

        // Fund requests notes
        $router->group(['prefix' => 'organizations/{organization}/fund-requests/{fund_request}'], function () use ($router) {
            $router->get('notes', "Api\Platform\Organizations\FundRequestsController@notes");
            $router->post('notes', "Api\Platform\Organizations\FundRequestsController@storeNote");
            $router->delete('notes/{note}', "Api\Platform\Organizations\FundRequestsController@destroyNote");
        });

        $router->resource(
            'organizations/{organization}/fund-requests',
            "Api\Platform\Organizations\FundRequestsController",
            [
                'only' => [
                    'index', 'show',
                ],
                'parameters' => [
                    'requests' => 'fund_request',
                ],
            ],
        );

        $router->resource('fund-requests', "Api\Platform\FundRequestsController")->only([
            'index', 'show',
        ]);

        $router->resource(
            'fund-requests/{fund_request}/clarifications',
            'Api\Platform\FundRequests\FundRequestClarificationsController'
        )->parameters([
            'clarifications' => 'fund_request_clarification',
        ])->only('update');
    }

    $router->resource('payouts', "Api\Platform\PayoutsController")->only([
        'index', 'store',
    ]);

    $router->resource(
        'organizations.physical-card-types',
        "Api\Platform\Organizations\PhysicalCardTypesController"
    )->only('index', 'store', 'show', 'update', 'destroy');

    $router->resource(
        'organizations.physical-cards',
        "Api\Platform\Organizations\PhysicalCardsController"
    )->only('index');

    $router->resource(
        'organizations.providers',
        "Api\Platform\Organizations\FundProviderController"
    )->parameters([
        'providers' => 'organization_fund',
    ])->only('index');

    $router->resource('organizations.funds.providers', "Api\Platform\Organizations\Funds\FundProviderController")
        ->parameter('providers', 'fund_provider')
        ->only('update');

    $router->resource(
        'organizations.funds.providers.chats',
        "Api\Platform\Organizations\Funds\FundProviders\FundProviderChatsController"
    )->parameters([
        'providers' => 'fund_provider',
        'chats' => 'fund_provider_chats',
    ])->only('index', 'show', 'store');

    $router->resource(
        'organizations.funds.providers.products',
        "Api\Platform\Organizations\Funds\FundProviders\ProductsController"
    )->parameters([
        'providers' => 'fund_provider',
    ])->only('index', 'show');

    $router->resource(
        'organizations.funds.providers.chats.messages',
        "Api\Platform\Organizations\Funds\FundProviders\FundProviderChats\FundProviderChatMessagesController"
    )->parameters([
        'providers' => 'fund_provider',
        'chats' => 'fund_provider_chats',
        'messages' => 'fund_provider_chat_messages',
    ])->only('index', 'show', 'store');

    // Products
    $router->group(['prefix' => 'organizations/{organization}/products/{product}'], function () use ($router) {
        $router->patch('exclusions', "Api\Platform\Organizations\ProductsController@updateExclusions");
    });

    $router->resource(
        'organizations.products',
        "Api\Platform\Organizations\ProductsController"
    )->only('index', 'show', 'store', 'update', 'destroy');

    // Product reservations
    $router->get(
        'organizations/{organization}/product-reservations/export-fields',
        "Api\Platform\Organizations\ProductReservationsController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/product-reservations/export',
        "Api\Platform\Organizations\ProductReservationsController@export"
    );

    $router->post(
        'organizations/{organization}/product-reservations/batch',
        "Api\Platform\Organizations\ProductReservationsController@storeBatch"
    );

    $router->group(['prefix' => 'organizations/{organization}/product-reservations/{product_reservation}'], function () use ($router) {
        $router->post('accept', "Api\Platform\Organizations\ProductReservationsController@accept");
        $router->post('reject', "Api\Platform\Organizations\ProductReservationsController@reject");
        $router->post('archive', "Api\Platform\Organizations\ProductReservationsController@archive");
        $router->post('unarchive', "Api\Platform\Organizations\ProductReservationsController@unarchive");
        $router->get('extra-payments/fetch', "Api\Platform\Organizations\ProductReservationsController@fetchExtraPayment");
        $router->post('extra-payments/refund', "Api\Platform\Organizations\ProductReservationsController@refundExtraPayment");
        $router->get('notes', "Api\Platform\Organizations\ProductReservationsController@notes");
        $router->post('notes', "Api\Platform\Organizations\ProductReservationsController@storeNote");
        $router->delete('notes/{note}', "Api\Platform\Organizations\ProductReservationsController@destroyNote");
        $router->patch('fields/{field}', "Api\Platform\Organizations\ProductReservationsController@updateCustomField");
        $router->get('provider-messages', "Api\Platform\Organizations\ProductReservationsController@providerMessages");
        $router->post('provider-messages', "Api\Platform\Organizations\ProductReservationsController@storeProviderMessage");
        $router->get('provider-messages/{message}/export', "Api\Platform\Organizations\ProductReservationsController@exportProviderMessage");
    });

    $router->resource(
        'organizations.product-reservations',
        "Api\Platform\Organizations\ProductReservationsController"
    )->only('index', 'store', 'show', 'update');

    // Reimbursements
    $router->group(['prefix' => 'organizations/{organization}/reimbursements/{reimbursement}'], function () use ($router) {
        $router->get('notes', "Api\Platform\Organizations\ReimbursementsController@notes");
        $router->post('notes', "Api\Platform\Organizations\ReimbursementsController@storeNote");
        $router->delete('notes/{note}', "Api\Platform\Organizations\ReimbursementsController@destroyNote");
        $router->post('assign', "Api\Platform\Organizations\ReimbursementsController@assign");
        $router->post('resign', "Api\Platform\Organizations\ReimbursementsController@resign");
        $router->post('approve', "Api\Platform\Organizations\ReimbursementsController@approve");
        $router->post('decline', "Api\Platform\Organizations\ReimbursementsController@decline");
    });

    $router->get(
        'organizations/{organization}/reimbursements/export-fields',
        "Api\Platform\Organizations\ReimbursementsController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/reimbursements/export',
        "Api\Platform\Organizations\ReimbursementsController@export"
    );

    $router->resource(
        'organizations.reimbursements',
        "Api\Platform\Organizations\ReimbursementsController"
    )->only('index', 'show', 'update');

    $router->resource(
        'organizations.products.funds',
        "Api\Platform\Organizations\Products\FundsController"
    )->only('index');

    $router->resource(
        'organizations.products.chats',
        "Api\Platform\Organizations\Products\FundProviderChatsController"
    )->parameters([
        'chats' => 'fund_provider_chats',
    ])->only('index', 'show');

    $router->resource(
        'organizations.products.chats.messages',
        "Api\Platform\Organizations\Products\FundProviderChats\FundProviderChatMessagesController"
    )->parameters([
        'chats' => 'fund_provider_chats',
        'messages' => 'fund_provider_chat_messages',
    ])->only('index', 'show', 'store');

    $router->resource(
        'organizations.offices',
        "Api\Platform\Organizations\OfficesController"
    )->only('index', 'show', 'store', 'update', 'destroy');

    $router->resource('organizations.bank-connections', "Api\Platform\Organizations\BankConnectionsController")
        ->parameter('bank-connections', 'bankConnection')
        ->only('index', 'show', 'store', 'update');

    $router->get(
        'organizations/{organization}/employees/export-fields',
        "Api\Platform\Organizations\EmployeesController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/employees/export',
        'Api\Platform\Organizations\EmployeesController@export'
    );

    $router->resource(
        'organizations.employees',
        "Api\Platform\Organizations\EmployeesController",
        [
            'only' => [
                'index', 'show', 'store', 'update', 'destroy',
            ],
        ],
    );

    $router->get(
        'organizations/{organization}/provider/funds-available',
        'Api\Platform\Organizations\Provider\FundProviderController@availableFunds'
    );

    $router->get(
        'organizations/{organization}/provider/funds-product-required',
        "Api\Platform\Organizations\Provider\FundProviderController@fundsProductRequired"
    );

    $router->post(
        'organizations/{organization}/provider/funds/{organization_fund}/unsubscribe',
        "Api\Platform\Organizations\Provider\FundProviderController@unsubscribe"
    );

    $router->resource(
        'organizations/{organization}/provider/funds',
        "Api\Platform\Organizations\Provider\FundProviderController",
        [
            'only' => [
                'index', 'show', 'store', 'update', 'destroy',
            ],
            'parameters' => [
                'funds' => 'organization_fund',
            ],
        ],
    );

    $router->get(
        'organizations/{organization}/provider/transactions/export-fields',
        "Api\Platform\Organizations\Provider\TransactionsController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/provider/transactions/export',
        "Api\Platform\Organizations\Provider\TransactionsController@export"
    );

    $router->resource(
        'organizations/{organization}/provider/transactions',
        "Api\Platform\Organizations\Provider\TransactionsController",
        [
            'parameters' => [
                'transactions' => 'transaction_address',
            ],
        ],
    );

    // Mollie
    $router->group(['prefix' => 'organizations/{organization}/mollie-connection'], function () use ($router) {
        $router->get('', 'Api\Platform\Organizations\MollieConnectionController@getActive');
        $router->post('', 'Api\Platform\Organizations\MollieConnectionController@store');
        $router->patch('', 'Api\Platform\Organizations\MollieConnectionController@update');
        $router->delete('', 'Api\Platform\Organizations\MollieConnectionController@destroy');
        $router->get('fetch', 'Api\Platform\Organizations\MollieConnectionController@fetchActive');
        $router->post('connect', 'Api\Platform\Organizations\MollieConnectionController@connectOAuth');
    });

    $router->resource(
        'organizations/{organization}/mollie-connection/profiles',
        'Api\Platform\Organizations\MollieConnectionProfileController',
    )->only('store', 'update');

    // BI connection
    $router->group(['prefix' => 'organizations/{organization}/bi-connection'], function () use ($router) {
        $router->get('', 'Api\Platform\Organizations\BIConnectionController@getActive');
        $router->post('', 'Api\Platform\Organizations\BIConnectionController@store');
        $router->patch('', 'Api\Platform\Organizations\BIConnectionController@update');
        $router->get('reset', 'Api\Platform\Organizations\BIConnectionController@resetToken');
        $router->get('data-types', 'Api\Platform\Organizations\BIConnectionController@getAvailableDataTypes');
    });

    $router->get(
        'organizations/{organization}/sponsor/finances',
        "Api\Platform\Organizations\FundsController@finances",
    );

    $router->get(
        'organizations/{organization}/sponsor/finances-overview',
        "Api\Platform\Organizations\FundsController@financesOverview",
    );

    $router->get(
        'organizations/{organization}/sponsor/finances-overview/export-fields',
        "Api\Platform\Organizations\FundsController@getFinancesOverviewExportFields"
    );

    $router->get(
        'organizations/{organization}/sponsor/finances-overview-export',
        "Api\Platform\Organizations\FundsController@financesOverviewExport"
    );

    $router->get(
        'organizations/{organization}/sponsor/transactions/export-fields',
        "Api\Platform\Organizations\Sponsor\TransactionsController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/sponsor/transactions/export',
        "Api\Platform\Organizations\Sponsor\TransactionsController@export"
    );

    $router->post(
        'organizations/{organization}/sponsor/transactions/batch',
        "Api\Platform\Organizations\Sponsor\TransactionsController@storeBatch"
    );

    $router->post(
        'organizations/{organization}/sponsor/transactions/batch/validate',
        "Api\Platform\Organizations\Sponsor\TransactionsController@storeBatchValidate"
    );

    $router->resource(
        'organizations/{organization}/sponsor/transactions',
        'Api\Platform\Organizations\Sponsor\TransactionsController'
    )->parameters([
        'transactions' => 'transaction_address',
    ])->only('index', 'show', 'store');

    $router->post(
        'organizations/{organization}/sponsor/payouts/batch',
        "Api\Platform\Organizations\Sponsor\PayoutsController@storeBatch"
    );

    $router->post(
        'organizations/{organization}/sponsor/payouts/batch/validate',
        "Api\Platform\Organizations\Sponsor\PayoutsController@storeBatchValidate"
    );

    $router->get(
        'organizations/{organization}/sponsor/payouts/bank-accounts',
        "Api\Platform\Organizations\Sponsor\PayoutsController@bankAccounts"
    );

    $router->post(
        'organizations/{organization}/sponsor/payouts/{transaction_address}/cancel',
        "Api\Platform\Organizations\Sponsor\PayoutsController@cancel"
    );

    $router->resource(
        'organizations/{organization}/sponsor/payouts',
        'Api\Platform\Organizations\Sponsor\PayoutsController'
    )->parameters([
        'payouts' => 'transaction_address',
    ])->only('index', 'show', 'store', 'update');

    $router->get(
        'organizations/{organization}/sponsor/identities/export-fields',
        'Api\Platform\Organizations\Sponsor\IdentitiesController@getExportFields',
    );

    $router->get(
        'organizations/{organization}/sponsor/identities/export',
        'Api\Platform\Organizations\Sponsor\IdentitiesController@export',
    );

    $router->resource(
        'organizations/{organization}/sponsor/identities',
        'Api\Platform\Organizations\Sponsor\IdentitiesController',
    )->only('store', 'index', 'show', 'update');

    $router->get(
        'organizations/{organization}/sponsor/dcp-orders',
        [DCPOrdersController::class, 'index'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-orders/{dcpOrder}',
        [DCPOrdersController::class, 'show'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-orders/{dcpOrder}/logs',
        [DCPOrdersController::class, 'logs'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-order-bulks',
        [DCPOrderBulksController::class, 'index'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-order-bulks/ready-count',
        [DCPOrderBulksController::class, 'readyCount'],
    );

    $router->post(
        'organizations/{organization}/sponsor/dcp-order-bulks',
        [DCPOrderBulksController::class, 'store'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-order-bulks/{dcpOrderBulk}',
        [DCPOrderBulksController::class, 'show'],
    );

    $router->get(
        'organizations/{organization}/sponsor/dcp-order-bulks/{dcpOrderBulk}/logs',
        [DCPOrderBulksController::class, 'logs'],
    );

    $router->get(
        'organizations/{organization}/sponsor/voucher-passes',
        [VoucherPassesController::class, 'index'],
    );

    $router->get(
        'organizations/{organization}/sponsor/voucher-passes/dcp/ids',
        [VoucherPassDCPController::class, 'ids'],
    );

    $router->post(
        'organizations/{organization}/sponsor/voucher-passes/dcp/preview',
        [VoucherPassDCPController::class, 'preview'],
    );

    $router->post(
        'organizations/{organization}/sponsor/voucher-passes/dcp/sync',
        [VoucherPassDCPController::class, 'sync'],
    );

    $router->get(
        'organizations/{organization}/sponsor/voucher-passes/configs',
        [VoucherPassesController::class, 'configs'],
    );

    $router->post(
        'organizations/{organization}/sponsor/voucher-passes/batch/validate',
        [VoucherPassesController::class, 'storeBatchValidate'],
    );

    $router->post(
        'organizations/{organization}/sponsor/voucher-passes/batch',
        [VoucherPassesController::class, 'storeBatch'],
    );

    $router->patch(
        'organizations/{organization}/sponsor/voucher-passes/{voucherPass}',
        [VoucherPassesController::class, 'update'],
    );

    $router->get(
        'organizations/{organization}/sponsor/requester-imports',
        [RequesterImportRowsController::class, 'index'],
    );

    $router->get(
        'organizations/{organization}/sponsor/requester-imports/configs',
        [RequesterImportRowsController::class, 'configs'],
    );

    $router->post(
        'organizations/{organization}/sponsor/requester-imports/batch/validate',
        [RequesterImportRowsController::class, 'storeBatchValidate'],
    );

    $router->post(
        'organizations/{organization}/sponsor/requester-imports/batch',
        [RequesterImportRowsController::class, 'storeBatch'],
    );

    $router->patch(
        'organizations/{organization}/sponsor/requester-imports/{requesterImportRow}',
        [RequesterImportRowsController::class, 'update'],
    );

    $router->get(
        'organizations/{organization}/sponsor/requester-imports/sync/ids',
        [RequesterImportRowsController::class, 'syncIds'],
    );

    $router->post(
        'organizations/{organization}/sponsor/requester-imports/sync/preview',
        [RequesterImportRowsController::class, 'syncPreview'],
    );

    $router->post(
        'organizations/{organization}/sponsor/requester-imports/sync',
        [RequesterImportRowsController::class, 'sync'],
    );

    $router->resource(
        'organizations/{organization}/sponsor/households',
        'Api\Platform\Organizations\Sponsor\HouseholdsController'
    )->only('index', 'show', 'store', 'update', 'destroy');

    $router->resource(
        'organizations/{organization}/sponsor/households/{household}/household-profiles',
        'Api\Platform\Organizations\Sponsor\Households\HouseholdProfilesController'
    )->only('index', 'store', 'destroy');

    $router->group(['prefix' => 'organizations/{organization}/sponsor/identities/{identity}'], function () use ($router) {
        $router->post('bank-accounts', 'Api\Platform\Organizations\Sponsor\IdentitiesController@storeBankAccount');
        $router->patch('bank-accounts/{profileBankAccount}', 'Api\Platform\Organizations\Sponsor\IdentitiesController@updateBankAccount');
        $router->delete('bank-accounts/{profileBankAccount}', 'Api\Platform\Organizations\Sponsor\IdentitiesController@deleteBankAccount');
        $router->get('person', 'Api\Platform\Organizations\Sponsor\IdentitiesController@person');
        $router->get('notes', "Api\Platform\Organizations\Sponsor\IdentitiesController@notes");
        $router->post('notes', "Api\Platform\Organizations\Sponsor\IdentitiesController@storeNote");
        $router->delete('notes/{note}', "Api\Platform\Organizations\Sponsor\IdentitiesController@destroyNote");

        $router->resource('relations', 'Api\Platform\Organizations\Sponsor\Identities\ProfileRelationsController')
            ->only('index', 'store', 'update', 'destroy')
            ->parameter('relations', 'profile_relation');
    });

    $router->get(
        'organizations/{organization}/sponsor/transaction-bulks/export-fields',
        "Api\Platform\Organizations\Sponsor\TransactionBulksController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/sponsor/transaction-bulks/export',
        "Api\Platform\Organizations\Sponsor\TransactionBulksController@export"
    );

    $router->get(
        'organizations/{organization}/sponsor/transaction-bulks/{voucher_transaction_bulks}/export-sepa',
        "Api\Platform\Organizations\Sponsor\TransactionBulksController@exportSEPA"
    );

    $router->patch(
        'organizations/{organization}/sponsor/transaction-bulks/{voucher_transaction_bulks}/set-accepted',
        "Api\Platform\Organizations\Sponsor\TransactionBulksController@setAccepted"
    );

    $router->resource(
        'organizations/{organization}/sponsor/transaction-bulks',
        "Api\Platform\Organizations\Sponsor\TransactionBulksController"
    )->parameters([
        'transaction-bulks' => 'voucher-transaction-bulks',
    ])->only('index', 'show', 'store', 'update');

    $router->post(
        'organizations/{organization}/sponsor/vouchers/validate',
        "Api\Platform\Organizations\Sponsor\VouchersController@storeValidate"
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/batch',
        "Api\Platform\Organizations\Sponsor\VouchersController@storeBatch"
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/batch/validate',
        "Api\Platform\Organizations\Sponsor\VouchersController@storeBatchValidate"
    );

    $router->get(
        'organizations/{organization}/sponsor/vouchers/from-profiles/ids',
        'Api\Platform\Organizations\Sponsor\VouchersController@fromProfilesIds'
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/from-profiles',
        "Api\Platform\Organizations\Sponsor\VouchersController@storeFromProfiles"
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/from-profiles/preview',
        "Api\Platform\Organizations\Sponsor\VouchersController@previewFromProfiles"
    );

    $router->post(
        'organizations/{organization}/sponsor/vouchers/{voucher}/send',
        "Api\Platform\Organizations\Sponsor\VouchersController@sendByEmail"
    );

    $router->get(
        'organizations/{organization}/sponsor/vouchers/export',
        "Api\Platform\Organizations\Sponsor\VouchersController@export"
    );

    $router->get(
        'organizations/{organization}/sponsor/vouchers/export-fields',
        "Api\Platform\Organizations\Sponsor\VouchersController@getExportFields"
    );

    $router->patch(
        'organizations/{organization}/sponsor/vouchers/{voucher}/assign',
        "Api\Platform\Organizations\Sponsor\VouchersController@assign"
    );

    $router->patch(
        'organizations/{organization}/sponsor/vouchers/{voucher}/activate',
        "Api\Platform\Organizations\Sponsor\VouchersController@activate"
    );

    $router->patch(
        'organizations/{organization}/sponsor/vouchers/{voucher}/deactivate',
        "Api\Platform\Organizations\Sponsor\VouchersController@deactivate"
    );

    $router->patch(
        'organizations/{organization}/sponsor/vouchers/{voucher}/activation-code',
        "Api\Platform\Organizations\Sponsor\VouchersController@makeActivationCode"
    );

    $router->resource(
        'organizations/{organization}/sponsor/vouchers',
        "Api\Platform\Organizations\Sponsor\VouchersController"
    )->only('index', 'show', 'store', 'update');

    $router->resource(
        'organizations/{organization}/sponsor/vouchers/{voucher}/voucher-records',
        "Api\Platform\Organizations\Sponsor\Vouchers\VoucherRecordsController",
    )->only('index', 'show', 'store', 'update', 'destroy');

    $router->get('organizations/{organization}/sponsor/providers/finances', "Api\Platform\Organizations\Sponsor\ProvidersController@finances");
    $router->get('organizations/{organization}/sponsor/providers/finances-export', "Api\Platform\Organizations\Sponsor\ProvidersController@exportFinances");

    $router->get(
        'organizations/{organization}/sponsor/providers/finances-export-fields',
        "Api\Platform\Organizations\Sponsor\ProvidersController@getFinancesExportFields"
    );

    $router->get(
        'organizations/{organization}/sponsor/providers/export-fields',
        "Api\Platform\Organizations\Sponsor\ProvidersController@getExportFields"
    );

    $router->get('organizations/{organization}/sponsor/providers/export', "Api\Platform\Organizations\Sponsor\ProvidersController@export");

    $router->resource(
        'organizations/{organization}/sponsor/providers',
        "Api\Platform\Organizations\Sponsor\ProvidersController",
        [
            'only' => [
                'index', 'show',
            ],
            'parameters' => [
                'providers' => 'organization_id',
            ],
        ],
    );

    $router->resource(
        'organizations/{organization}/sponsor/providers.products',
        'Api\Platform\Organizations\Sponsor\Providers\ProductsController',
    )->parameters([
        'providers' => 'organization_id',
    ])->only('index', 'show', 'store', 'update', 'destroy');

    $router->resource(
        'organizations/{organization}/sponsor/products',
        'Api\Platform\Organizations\Sponsor\ProductsController',
    )->only('index', 'show');

    $router->get(
        'organizations/{organization}/sponsor/translation-stats',
        "Api\Platform\Organizations\Sponsor\TranslationStatsController@stats",
    );

    $router->resource(
        'organizations/{organization}/sponsor/reservation-extra-payments',
        'Api\Platform\Organizations\Sponsor\ReservationExtraPaymentsController'
    )->parameters([
        'reservation-extra-payments' => 'payment',
    ])->only('index', 'show');

    $router->get(
        'organizations/{organization}/logs/export-fields',
        "Api\Platform\Organizations\EventLogsController@getExportFields"
    );

    $router->get(
        'organizations/{organization}/logs/export',
        "Api\Platform\Organizations\EventLogsController@export"
    );

    $router->get(
        'organizations/{organization}/logs',
        'Api\Platform\Organizations\EventLogsController@index',
    );

    $router->get(
        'organizations/{organization}/announcements',
        'Api\Platform\Organizations\AnnouncementController@index',
    );

    $router->get('organizations/{organization}/email-logs', 'Api\Platform\Organizations\EmailLogsController@index');
    $router->get('organizations/{organization}/email-logs/{emailLog}/export', 'Api\Platform\Organizations\EmailLogsController@export');

    $router->get('organizations/{organization}/prevalidations/export', 'Api\Platform\Organizations\PrevalidationController@export');
    $router->get('organizations/{organization}/prevalidations/export-fields', 'Api\Platform\Organizations\PrevalidationController@getExportFields');
    $router->post('organizations/{organization}/prevalidations/collection', 'Api\Platform\Organizations\PrevalidationController@storeCollection');
    $router->post('organizations/{organization}/prevalidations/collection/hash', 'Api\Platform\Organizations\PrevalidationController@collectionHash');

    $router->resource('organizations/{organization}/prevalidations', 'Api\Platform\Organizations\PrevalidationController')
        ->parameter('prevalidations', 'prevalidation_uid')
        ->only('index', 'store', 'destroy');

    // Prevalidation requests notes
    $router->group(['prefix' => 'organizations/{organization}/prevalidation-requests/{prevalidation_request}'], function () use ($router) {
        $router->get('notes', "Api\Platform\Organizations\PrevalidationRequestController@notes");
        $router->post('notes', "Api\Platform\Organizations\PrevalidationRequestController@storeNote");
        $router->delete('notes/{note}', "Api\Platform\Organizations\PrevalidationRequestController@destroyNote");
    });

    $router->post('organizations/{organization}/prevalidation-requests/collection', 'Api\Platform\Organizations\PrevalidationRequestController@storeCollection');
    $router->post(
        'organizations/{organization}/prevalidation-requests/collection/validate',
        'Api\Platform\Organizations\PrevalidationRequestController@storeCollectionValidate'
    );

    $router->get(
        'organizations/{organization}/prevalidation-requests/resubmit-failed',
        'Api\Platform\Organizations\PrevalidationRequestController@resubmitFailed'
    );

    $router->get(
        'organizations/{organization}/prevalidation-requests/{prevalidationRequest}/resubmit',
        'Api\Platform\Organizations\PrevalidationRequestController@resubmit'
    );

    $router->resource('organizations/{organization}/prevalidation-requests', 'Api\Platform\Organizations\PrevalidationRequestController')
        ->only('index', 'show', 'destroy');

    $router->patch(
        'organizations/{organization}/prevalidation-requests/{prevalidation_request}/approve-missed-records',
        "Api\Platform\Organizations\PrevalidationRequestController@approveMissedRecords"
    );

    $router->patch(
        'organizations/{organization}/prevalidation-requests/{prevalidation_request}/finalize',
        "Api\Platform\Organizations\PrevalidationRequestController@finalize"
    );

    $router->get(
        'organizations/{organization}/prevalidation-requests/{prevalidation_request}/person',
        "Api\Platform\Organizations\PrevalidationRequestController@person"
    );

    $router->resource(
        'organizations/{organization}/prevalidation-requests/{prevalidation_request}/records',
        "Api\Platform\Organizations\PrevalidationRequestRecordsController"
    )->parameters([
        'records' => 'record',
    ])->only('update');

    $router->resource('organizations/{organization}/fund-product-limits', 'Api\Platform\Organizations\FundProductLimitController')
        ->only('index', 'show', 'store', 'update', 'destroy');

    $router->resource('feedback', 'Api\Platform\FeedbackController')
        ->only('store');

    $router->resource(
        'employees',
        "Api\Platform\EmployeesController",
        [
            'only' => [
                'index',
            ],
        ],
    );

    $router->post(
        '/devices/register-push',
        'Api\Platform\DevicesController@registerPush'
    );

    $router->delete(
        '/devices/delete-push',
        'Api\Platform\DevicesController@deletePush'
    );

    $router->resource(
        'notifications',
        "Api\Platform\NotificationsController",
        [
            'only' => [
                'index',
            ],
        ],
    );

    $router->get('notifications/settings', 'Api\Platform\Notifications\NotificationsSettingsController@index');
    $router->patch('notifications/settings', 'Api\Platform\Notifications\NotificationsSettingsController@update');

    $router->resource('banks', "Api\Platform\BanksController")->only([
        'index', 'show',
    ]);

    $router->post('format', 'Api\Platform\FormatController@format');

    $router
        ->post('firestore-tokens', 'Api\Platform\FirestoreTokensController@store')
        ->middleware('throttle:30,1');
});
