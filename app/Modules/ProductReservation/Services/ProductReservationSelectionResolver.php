<?php

namespace App\Modules\ProductReservation\Services;

use App\Models\Enums\WebshopWalletMode;
use App\Models\Identity;
use App\Models\Product;
use App\Models\Voucher;
use App\Modules\ProductReservation\Data\ProductReservationSelection;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Scopes\Builders\ProductSubQuery;
use App\Scopes\Builders\VoucherQuery;
use Exception;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductReservationSelectionResolver
{
    /**
     * @param Identity $viewer
     * @param int $productId
     * @param int $voucherId
     * @param int|null $passId
     * @param WebshopWalletMode $mode
     * @throws Exception
     * @return ProductReservationSelection
     */
    public function resolve(
        Identity $viewer,
        int $productId,
        int $voucherId,
        ?int $passId,
        WebshopWalletMode $mode,
    ): ProductReservationSelection {
        if ($passId === null && !$mode->allowsDirectVouchers()) {
            throw ValidationException::withMessages(['pass_id' => __('validation.product_reservation.pass_required')]);
        }

        if ($passId !== null && !$mode->allowsPasses()) {
            throw ValidationException::withMessages([
                'pass_id' => __('validation.product_reservation.pass_not_allowed'),
            ]);
        }

        $pass = $passId === null ? null : $this->resolveAccessiblePass($viewer, $passId);
        $product = $this->resolveAvailableProduct($viewer, $productId, $voucherId);
        $voucher = $this->resolveFundingVoucher($viewer, $voucherId, $product, $pass);

        if (!$pass && !empty($voucher['reservation_pass_required'])) {
            throw ValidationException::withMessages(['pass_id' => __('validation.product_reservation.pass_required')]);
        }

        $approval = $product->getFundProviderProduct($voucher->fund);
        $quote = ProductReservationEligibility::forRequester()->requireEligibleQuote($voucher, $product, $approval);

        return new ProductReservationSelection($product, $voucher, $pass, $approval, $quote);
    }

    /**
     * @param Identity $viewer
     * @param int $passId
     * @throws ValidationException
     * @return VoucherPass
     */
    private function resolveAccessiblePass(Identity $viewer, int $passId): VoucherPass
    {
        $pass = VoucherPassQuery::forIdentity($viewer->id)->find($passId);

        if (!$pass || Gate::forUser($viewer)->denies('viewContentRequester', $pass)) {
            throw ValidationException::withMessages([
                'pass_id' => __('validation.exists', ['attribute' => __('validation.attributes.pass_id')]),
            ]);
        }

        return $pass;
    }

    /**
     * @param Identity $viewer
     * @param int $productId
     * @param int $voucherId
     * @throws Exception
     * @return Product
     */
    private function resolveAvailableProduct(Identity $viewer, int $productId, int $voucherId): Product
    {
        $product = ProductSubQuery::appendReservationStats([
            'voucher_id' => $voucherId,
        ], Product::query()->whereKey($productId))->first();

        if (!$product || $product->expired || Gate::forUser($viewer)->denies('showPublic', $product)) {
            throw ValidationException::withMessages([
                'product_id' => __('validation.product_reservation.product_not_found'),
            ]);
        }

        return $product;
    }

    /**
     * @param Identity $viewer
     * @param int $voucherId
     * @param Product $product
     * @param VoucherPass|null $pass
     * @throws ValidationException
     * @return Voucher
     */
    private function resolveFundingVoucher(
        Identity $viewer,
        int $voucherId,
        Product $product,
        ?VoucherPass $pass,
    ): Voucher {
        $vouchers = $pass
            ? VoucherPassQuery::vouchers($pass)
            : Voucher::query()->where('identity_id', $viewer->id);

        $voucher = VoucherQuery::whereReservationCandidate(clone $vouchers, $product)->find($voucherId);

        if ($voucher) {
            return $voucher;
        }

        // A valid voucher can belong to a fund that does not offer this product.
        $hasActiveVoucher = VoucherQuery::whereNotExpiredAndActive($vouchers)
            ->whereNull('product_id')
            ->whereKey($voucherId)
            ->exists();

        if ($hasActiveVoucher) {
            throw ValidationException::withMessages([
                'product_id' => __('validation.product_reservation.product_not_found'),
            ]);
        }

        throw ValidationException::withMessages([
            'voucher_id' => __('validation.exists', ['attribute' => __('validation.attributes.voucher_id')]),
        ]);
    }
}
