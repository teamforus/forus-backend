<?php

namespace App\Http\Controllers\Api\Platform\Vouchers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Vouchers\Transactions\StoreVoucherTransactionRequest;
use App\Http\Resources\Provider\ProviderVoucherTransactionEmployeeResource;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

class TransactionsController extends Controller
{
    /**
     * Store a newly created resource in storage.
     *
     * @param StoreVoucherTransactionRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException|Throwable
     * @return ProviderVoucherTransactionEmployeeResource
     */
    public function store(
        StoreVoucherTransactionRequest $request,
        Voucher $voucher
    ): ProviderVoucherTransactionEmployeeResource {
        $transaction = $voucher->withProviderPaymentLock(function (Voucher $voucher) use ($request): VoucherTransaction {
            /** @var Product|null $product */
            $productId = $voucher->product_id ?? $request->input('product_id');
            $product = $productId ? Product::lockForUpdate()->findOrFail($productId) : null;

            $request->validatePaymentSource($voucher, $product);

            if ($voucher->isBudgetType() && $request->has('product_id')) {
                $this->authorize('useAsProviderWithProducts', [$voucher, $request->input('product_id')]);
            } else {
                $this->authorize('useAsProvider', $voucher);
            }

            $this->authorize('makeTransactionThrottle', $voucher);

            $note = $request->validated('note');
            $fundProviderProduct = null;
            $transactionState = VoucherTransaction::STATE_PENDING;
            $amountExtraCash = null;
            $amountVoucher = null;

            // Product reservation voucher
            if ($voucher->product_reservation) {
                $this->authorize('acceptProvider', [
                    $voucher->product_reservation,
                    $voucher->product_reservation->product->organization,
                ]);

                return $voucher->product_reservation->acceptByApp($request->auth_address(), $note);
            }

            if ($voucher->isBudgetType()) {
                $request->validateBudgetPayment($voucher);

                if ($product) {
                    if (!$product->hasStockForVoucher($voucher)) {
                        abort(422, __('validation.product_reservation.product_sold_out'));
                    }

                    $amount = $product->price;
                    $organization = $product->organization;
                    $fundProviderProduct = $product->getFundProviderProduct($voucher->fund);

                    if ($fundProviderProduct?->isPaymentTypeSubsidy()) {
                        $amountVoucher = $fundProviderProduct->getUserPrice($amount);

                        if (bccomp($amount, '0', 2) === 0) {
                            $transactionState = VoucherTransaction::STATE_SUCCESS;
                        }
                    }
                } else {
                    // budget fund and budget voucher
                    $amount = $request->validated('amount');
                    $organization = Organization::findOrFail($request->input('organization_id'));
                }

                $amountExtraCash = $request->extraAmount();
            } else {
                // budget fund and product voucher
                $amount = $voucher->amount;
                $organization = $product->organization;
                $fundProviderProduct = $product?->getFundProviderProduct($voucher->fund);
            }

            $unpriced = $product?->hasDiscountPriceType() ?? false;
            $employee = $organization->findEmployee($request->auth_address());

            return $voucher->makeProviderPayment($organization, $employee, [
                'amount' => $unpriced ? '0.00' : (string) $amount,
                'amount_voucher' => $unpriced ? '0.00' : $amountVoucher,
                'payment_source' => $unpriced ? ProductPaymentSource::External : ProductPaymentSource::Voucher,
                'amount_extra_cash' => $amountExtraCash,
                'product_id' => $product?->id,
                'product_price' => $product && !$unpriced ? (string) $amount : null,
                'fund_provider_product_id' => $fundProviderProduct?->id,
                'state' => $unpriced ? VoucherTransaction::STATE_SUCCESS : $transactionState,
            ], $note);
        });

        return ProviderVoucherTransactionEmployeeResource::create($transaction);
    }
}
