<?php

use App\Services\MeAppApiService\Http\Controllers\Provider\PaymentMethodsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassBudgetVouchersController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassProductsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassReservationsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses\PassTransactionsController;
use App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPassesController;
use Illuminate\Support\Facades\Route;

// list payment methods for amounts collected by the provider
Route::get('payment-methods', [PaymentMethodsController::class, 'index'])->name('payment-methods.index');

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
