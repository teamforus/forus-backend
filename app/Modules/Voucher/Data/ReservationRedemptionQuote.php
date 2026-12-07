<?php

namespace App\Modules\Voucher\Data;

use App\Models\Data\ProductExternalPayment;
use App\Models\ProductReservation;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use Illuminate\Validation\ValidationException;

final readonly class ReservationRedemptionQuote
{
    /**
     * @param string $checkoutPrice
     * @param string $priceAfterDiscount
     * @param ProductExternalPayment $payment
     */
    private function __construct(
        public string $checkoutPrice,
        public string $priceAfterDiscount,
        public ProductExternalPayment $payment,
    ) {
    }

    /**
     * @param ProductReservation $reservation
     * @param string $checkoutPrice
     * @throws ValidationException
     * @return self
     */
    public static function forReservation(ProductReservation $reservation, string $checkoutPrice): self
    {
        if (!$reservation->requiresCheckoutPrice()) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.checkout_price_unavailable'),
            ]);
        }

        $approval = $reservation->fund_provider_product_with_trashed ?? throw CheckoutUnavailableException::reservation();

        $price = ProviderProductQuote::discountedPrice(
            $reservation->price_type,
            $reservation->price_discount,
            $checkoutPrice,
        );

        return new self(currency_format($checkoutPrice), $price, $approval->externalPaymentAmounts($price));
    }
}
