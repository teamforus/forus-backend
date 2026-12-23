<?php

use App\Http\Controllers\Api\IdentityController;
use App\Services\MeAppApiService\Enums\RateLimiterName;
use App\Services\MeAppApiService\Http\Controllers\Provider\DemoTransactionController;
use App\Services\MeAppApiService\Http\Controllers\Provider\OrganizationsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\PaymentMethodsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\TransactionsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassBudgetVouchersController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassProductsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassReservationsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassTransactionsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPassesController;
use App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers\VoucherProductsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers\VoucherReservationsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers\VoucherTransactionsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VouchersController;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/../shared/meapp-shared-v1.php';

// create a pending QR login
Route::post('identity/proxy/token', [IdentityController::class, 'proxyAuthorizationToken'])
    ->middleware('throttle:' . RateLimiterName::AuthCreate->value)
    ->name('identity.proxy.token');

Route::middleware('api.auth')->group(static function (): void {
    // list organizations available to the provider
    Route::get('organizations', [OrganizationsController::class, 'index'])->name('organizations.index');

    // list payment methods for amounts collected by the provider
    Route::get('payment-methods', [PaymentMethodsController::class, 'index'])->name('payment-methods.index');

    // approve a scanned login QR
    Route::post('identity/proxy/authorize/token', [IdentityController::class, 'proxyAuthorizeToken'])
        ->middleware('throttle:' . RateLimiterName::AuthApprove->value)
        ->name('identity.proxy.authorize.token');

    Route::prefix('vouchers/{voucher_address_or_physical_code}')->name('vouchers.')->group(static function (): void {
        // read a scanned voucher by token address or physical card code
        Route::get('/', [VouchersController::class, 'show'])->name('show');

        // list reservations redeemable with the scanned voucher
        Route::get('reservations', [VoucherReservationsController::class, 'index'])->name('reservations.index');
        Route::get('reservations/{reservation_id}/quote', [VoucherReservationsController::class, 'quote'])
            ->whereNumber('reservation_id')->name('reservations.quote');

        // list provider products available for the scanned voucher
        Route::get('products', [VoucherProductsController::class, 'index'])->name('products.index');

        // quote a product for the scanned voucher
        Route::get('products/{product_id}/quote', [VoucherProductsController::class, 'quote'])
            ->whereNumber('product_id')->name('products.quote');

        // create a payment using the scanned voucher
        Route::post('transactions', [VoucherTransactionsController::class, 'store'])->name('transactions.store');
    });

    Route::prefix('voucher-passes/{pass_code}')->name('voucher-passes.')->group(static function (): void {
        Route::get('/', [VoucherPassesController::class, 'show'])->name('show');

        Route::get('budget-vouchers', [PassBudgetVouchersController::class, 'index'])->name('budget-vouchers.index');
        Route::get('reservations', [PassReservationsController::class, 'index'])->name('reservations.index');
        Route::get('reservations/{reservation_id}/quote', [PassReservationsController::class, 'quote'])
            ->whereNumber('reservation_id')->name('reservations.quote');

        Route::get('products', [PassProductsController::class, 'index'])->name('products.index');
        Route::get('products/{product_id}/vouchers', [PassProductsController::class, 'vouchers'])
            ->whereNumber('product_id')->name('products.vouchers.index');

        Route::post('transactions', [PassTransactionsController::class, 'store'])->name('transactions.store');
    });

    // list transactions made by the current employee
    Route::get('transactions', [TransactionsController::class, 'index'])->name('transactions.index');

    // update a demo payment state using its QR token
    Route::patch('demo/transactions/{demo_token}', [DemoTransactionController::class, 'update'])
        ->name('demo.transactions.update');
});
