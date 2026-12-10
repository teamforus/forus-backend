<?php

use App\Modules\VoucherPass\Http\Controllers\Requester\VoucherPassesController;
use App\Services\MeAppApiService\Http\Controllers\Requester\FundsController;
use App\Services\MeAppApiService\Http\Controllers\Requester\ProductsController;
use App\Services\MeAppApiService\Http\Controllers\Requester\ProvidersController;
use App\Services\MeAppApiService\Http\Controllers\Requester\VouchersController;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/../shared/meapp-shared-v1.php';

Route::middleware('api.auth')->prefix('voucher-passes')->name('voucher-passes.')->group(static function (): void {
    Route::get('/', [VoucherPassesController::class, 'index'])->name('index');
    Route::get('{voucherPass}', [VoucherPassesController::class, 'show'])->whereNumber('voucherPass')->name('show');

    Route::patch('{voucherPass}/owner-deactivation', [VoucherPassesController::class, 'updateOwnerDeactivation'])
        ->whereNumber('voucherPass')->name('owner-deactivation');

    Route::get('{voucherPass}/vouchers', [VoucherPassesController::class, 'vouchers'])
        ->whereNumber('voucherPass')->name('vouchers');

    Route::get('{voucherPass}/reservations', [VoucherPassesController::class, 'reservations'])
        ->whereNumber('voucherPass')->name('reservations');

    Route::get('{voucherPass}/transactions', [VoucherPassesController::class, 'transactions'])
        ->whereNumber('voucherPass')->name('transactions');
});

// list funds for product filtering
Route::get('funds', [FundsController::class, 'index'])->name('funds.index');

// list providers for product filtering
Route::get('providers', [ProvidersController::class, 'index'])->name('providers.index');

// list products
Route::get('products', [ProductsController::class, 'index'])->name('products.index');

// get product details
Route::get('products/{product}', [ProductsController::class, 'show'])->whereNumber('product')->name('products.show');

Route::middleware('api.auth')->prefix('products')->name('products.')->group(static function (): void {
    // bookmark a product
    Route::post('{product}/bookmark', [ProductsController::class, 'bookmark'])
        ->whereNumber('product')->name('bookmark');

    // remove a product bookmark
    Route::delete('{product}/bookmark', [ProductsController::class, 'removeBookmark'])
        ->whereNumber('product')->name('remove-bookmark');
});

Route::middleware('api.auth')->prefix('vouchers')->name('vouchers.')->group(static function (): void {
    // list the identity's vouchers
    Route::get('/', [VouchersController::class, 'index'])->name('index');

    // read voucher details by number
    Route::get('{voucher_number}', [VouchersController::class, 'show'])->whereNumber('voucher_number')->name('show');

    // list transactions for the voucher
    Route::get('{voucher_number}/transactions', [VouchersController::class, 'transactions'])
        ->whereNumber('voucher_number')->name('transactions');

    // send the voucher to the identity's email address
    Route::post('{voucher_number}/send-email', [VouchersController::class, 'sendEmail'])
        ->whereNumber('voucher_number')->name('send-email');
});
