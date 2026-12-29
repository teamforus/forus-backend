<?php

namespace App\Modules\VoucherPass\Services;

use App\Models\Identity;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\Voucher\Data\ReservationRedemptionQuote;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use App\Modules\Voucher\Services\ProviderCheckoutService;
use App\Modules\VoucherPass\Data\PassCheckoutSummary;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Throwable;

readonly class VoucherPassCheckout
{
    private ProviderCheckoutService $providerCheckout;

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @param Organization $provider
     * @throws CheckoutUnavailableException
     */
    private function __construct(
        private Identity $identity,
        private VoucherPass $pass,
        private Organization $provider,
    ) {
        if ($pass->effectiveState() !== VoucherPass::STATE_ACTIVE) {
            throw CheckoutUnavailableException::inactivePass();
        }

        $this->providerCheckout = new ProviderCheckoutService($identity, $provider);
    }

    /**
     * @param Identity $identity
     * @param int $organizationId
     * @param string $passCode
     * @throws CheckoutUnavailableException
     * @return self
     */
    public static function forScan(Identity $identity, int $organizationId, string $passCode): self
    {
        $provider = ProviderCheckoutService::resolveProvider($identity, $organizationId);
        $pass = VoucherPass::where('code', $passCode)->firstOrFail();

        return new self($identity, $pass, $provider);
    }

    /**
     * @return PassCheckoutSummary
     */
    public function summary(): PassCheckoutSummary
    {
        $reservationIds = $this->providerCheckout->redeemableReservationIds(
            $this->eligiblePassVouchers(includeReservations: true),
        );

        return new PassCheckoutSummary(
            passId: $this->pass->id,
            canChargeAmount: $this->chargeableBudgetVouchers()->exists(),
            redeemableReservationsCount: count($reservationIds),
            purchasableProductsCount: $this->purchasableProducts()->count(),
        );
    }

    /**
     * @param string $productId
     * @throws CheckoutUnavailableException
     * @return Product
     */
    public function findProviderProductOrFail(string $productId): Product
    {
        return $this->providerCheckout->findProviderProductOrFail($productId);
    }

    /**
     * @return Builder<Voucher>
     */
    public function chargeableBudgetVouchers(): Builder
    {
        return $this->providerCheckout->chargeableBudgetVouchers($this->eligiblePassVouchers());
    }

    /**
     * @return Builder<ProductReservation>
     */
    public function redeemableReservations(): Builder
    {
        return $this->providerCheckout->redeemableReservations($this->eligiblePassVouchers(includeReservations: true));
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
            $this->eligiblePassVouchers(includeReservations: true),
            $reservationId,
            $checkoutPrice,
        );
    }

    /**
     * @return Builder<Product>
     */
    public function purchasableProducts(): Builder
    {
        $vouchers = $this->eligiblePassVouchers()->with('product')->get();

        return Product::where(function (Builder $query) use ($vouchers) {
            $query->whereRaw('1 = 0');

            foreach ($vouchers as $voucher) {
                $products = $this->providerCheckout->productsForVoucher($voucher);
                $query->orWhereIn('products.id', $products->select('products.id'));
            }
        });
    }

    /**
     * @param Product $product
     * @param string $price
     * @return Builder<Voucher>
     */
    public function vouchersForProduct(Product $product, string $price): Builder
    {
        return $this->providerCheckout->vouchersForProduct($this->eligiblePassVouchers(), $product, $price);
    }

    /**
     * @param array $data
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function submitPayment(array $data): VoucherTransaction
    {
        $reservationId = $data['reservation_id'] ?? null;
        $passVoucherQuery = VoucherPassQuery::vouchers($this->pass, includeReservations: $reservationId !== null);

        $voucher = $reservationId === null ?
            $passVoucherQuery->findOrFail($data['voucher_id']) :
            ($passVoucherQuery->where('product_reservation_id', $reservationId)->first()
                ?? throw CheckoutUnavailableException::reservation());

        return $voucher->withProviderPaymentLock(function (
            Voucher $lockedVoucher,
            ?Voucher $fundingVoucher,
        ) use ($data, $reservationId) {
            $pass = VoucherPass::whereKey($this->pass->id)->lockForUpdate()->firstOrFail();
            $paymentTarget = $this->providerCheckout->lockPaymentTarget($lockedVoucher, $data, $fundingVoucher);
            $provider = ProviderCheckoutService::resolveProvider($this->identity, $this->provider->id);
            $checkout = new self($this->identity, $pass, $provider);

            return $checkout->providerCheckout->submitLockedPayment(
                $lockedVoucher,
                $checkout->eligiblePassVouchers(includeReservations: $reservationId !== null),
                $data,
                $paymentTarget,
                $pass->id,
            );
        }, $reservationId);
    }

    /**
     * @param bool $includeReservations
     * @return Builder<Voucher>
     */
    private function eligiblePassVouchers(bool $includeReservations = false): Builder
    {
        $query = VoucherPassQuery::vouchers($this->pass, includeReservations: true);

        if (!$includeReservations) {
            $query->whereNull('product_reservation_id');
        }

        return $this->providerCheckout->eligibleVouchers($query);
    }
}
