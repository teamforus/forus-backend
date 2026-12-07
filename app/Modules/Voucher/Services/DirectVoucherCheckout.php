<?php

namespace App\Modules\Voucher\Services;

use App\Models\Identity;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\Voucher\Data\ProviderProductQuote;
use App\Modules\Voucher\Data\ReservationRedemptionQuote;
use App\Modules\Voucher\Data\VoucherCheckoutSummary;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class DirectVoucherCheckout
{
    private bool $canChargeAmount;
    private int $purchasableProductsCount;

    /** @var array<int, int> */
    private array $reservationIds;

    /**
     * @param ProviderCheckoutService $providerCheckout
     * @param Voucher $voucher
     */
    private function __construct(private ProviderCheckoutService $providerCheckout, private Voucher $voucher)
    {
        abort_unless($providerCheckout->eligibleVouchers(Voucher::whereKey($voucher->id))->exists(), 403);
    }

    /**
     * @param Identity $identity
     * @param int $organizationId
     * @param Voucher $voucher
     * @return self
     */
    public static function forScan(Identity $identity, int $organizationId, Voucher $voucher): self
    {
        $provider = ProviderCheckoutService::resolveProvider($identity, $organizationId);

        return new self(new ProviderCheckoutService($identity, $provider), $voucher);
    }

    /**
     * @throws CheckoutUnavailableException
     * @return VoucherCheckoutSummary
     */
    public function summary(): VoucherCheckoutSummary
    {
        $this->ensureHasAvailableActions();

        return new VoucherCheckoutSummary(
            visibleBalance: $this->visibleBalance(),
            canChargeAmount: $this->canChargeAmount(),
            redeemableReservationsCount: $this->redeemableReservationsCount(),
            purchasableProductsCount: $this->purchasableProductsCount(),
        );
    }

    /**
     * @throws CheckoutUnavailableException
     * @return void
     */
    public function ensureHasAvailableActions(): void
    {
        if (!$this->canChargeAmount()
            && $this->redeemableReservationsCount() === 0
            && $this->purchasableProductsCount() === 0) {
            throw CheckoutUnavailableException::noAvailableActions(
                $this->providerCheckout->fundProviderState($this->voucher->fund_id),
            );
        }
    }

    /**
     * @return Builder<ProductReservation>
     */
    public function redeemableReservations(): Builder
    {
        return ProductReservation::whereIntegerInRaw('id', $this->redeemableReservationIds());
    }

    /**
     * @param string $reservationId
     * @param string $checkoutPrice
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return ReservationRedemptionQuote
     */
    public function quoteReservation(string $reservationId, string $checkoutPrice): ReservationRedemptionQuote
    {
        return $this->providerCheckout->quoteReservation(
            $this->providerCheckout->eligibleVouchers($this->reservationVouchers($this->voucher)),
            $reservationId,
            $checkoutPrice,
        );
    }

    /**
     * @return Builder<Product>
     */
    public function purchasableProducts(): Builder
    {
        if ($this->voucher->product_reservation_id !== null) {
            return Product::whereRaw('1 = 0');
        }

        return $this->providerCheckout->productsForVoucher($this->voucher);
    }

    /**
     * @param string $productId
     * @param string|null $checkoutPrice
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return ProviderProductQuote
     */
    public function quote(string $productId, ?string $checkoutPrice): ProviderProductQuote
    {
        $product = $this->purchasableProducts()->find($productId) ?? throw CheckoutUnavailableException::product();
        $price = ProviderProductQuote::priceForCheckout($product, $checkoutPrice);
        $voucherQuery = Voucher::whereKey($this->voucher->id);
        $eligibleVoucher = $this->providerCheckout->vouchersForProduct($voucherQuery, $product, $price)->first()
            ?? throw CheckoutUnavailableException::product();

        return ProviderCheckoutService::quoteForProductPurchase($eligibleVoucher, $product, $price);
    }

    /**
     * @param array $data
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function submitPayment(array $data): VoucherTransaction
    {
        return $this->voucher->withProviderPaymentLock(function (Voucher $scannedVoucher) use ($data) {
            $reservationId = $data['reservation_id'] ?? null;
            $paymentVoucherQuery = $this->paymentVoucherQuery($scannedVoucher, $reservationId);
            $paymentVoucher = $scannedVoucher;

            if ($reservationId !== null && $scannedVoucher->isBudgetType()) {
                $paymentVoucher = (clone $paymentVoucherQuery)->lockForUpdate()->first()
                    ?? throw CheckoutUnavailableException::reservation();
            }

            $product = $this->providerCheckout->lockPaymentProduct($paymentVoucher, $data);
            $checkout = $this->providerCheckout->reauthorizeProvider();

            if ($paymentVoucher->isNot($scannedVoucher)) {
                abort_unless($checkout->eligibleVouchers(Voucher::whereKey($scannedVoucher->id))->exists(), 403);
            }

            return $checkout->submitLockedPayment(
                $paymentVoucher,
                $checkout->eligibleVouchers($paymentVoucherQuery),
                $data,
                $product,
                voucherPassId: null,
            );
        });
    }

    /**
     * @return bool
     */
    private function canChargeAmount(): bool
    {
        if (!$this->voucher->isBudgetType()) {
            return false;
        }

        return $this->canChargeAmount ??= $this->providerCheckout
            ->chargeableBudgetVouchers(Voucher::whereKey($this->voucher->id))
            ->exists();
    }

    /**
     * @return int<0, max>
     */
    private function redeemableReservationsCount(): int
    {
        return count($this->redeemableReservationIds());
    }

    /**
     * @return int
     */
    private function purchasableProductsCount(): int
    {
        return $this->purchasableProductsCount ??= $this->purchasableProducts()->count();
    }

    /**
     * @return string|null
     */
    private function visibleBalance(): ?string
    {
        if (!$this->voucher->isBudgetType() || !$this->voucher->fund->fund_config->voucher_amount_visible) {
            return null;
        }

        $balance = $this->providerCheckout
            ->approvedBudgetVouchers(Voucher::whereKey($this->voucher->id))
            ->value('balance');

        return $balance === null ? null : currency_format($balance);
    }

    /**
     * @param Voucher $scannedVoucher
     * @param int|string|null $reservationId
     * @return Builder<Voucher>
     */
    private function paymentVoucherQuery(Voucher $scannedVoucher, int|string|null $reservationId): Builder
    {
        if ($reservationId !== null) {
            return $this->reservationVouchers($scannedVoucher)->where('product_reservation_id', $reservationId);
        }

        return Voucher::whereKey($scannedVoucher->id)->whereNull('product_reservation_id');
    }

    /**
     * @return array<int, int>
     */
    private function redeemableReservationIds(): array
    {
        return $this->reservationIds ??= $this->providerCheckout->redeemableReservationIds(
            $this->providerCheckout->eligibleVouchers($this->reservationVouchers($this->voucher)),
        );
    }

    /**
     * @param Voucher $scannedVoucher
     * @return Builder<Voucher>
     */
    private function reservationVouchers(Voucher $scannedVoucher): Builder
    {
        $query = $scannedVoucher->isBudgetType() && $scannedVoucher->product_reservation_id === null
            ? $scannedVoucher->product_vouchers()->getQuery()
            : Voucher::whereKey($scannedVoucher->id);

        return $query->whereNotNull('product_reservation_id');
    }
}
