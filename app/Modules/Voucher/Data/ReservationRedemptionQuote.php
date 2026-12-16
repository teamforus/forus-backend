<?php

namespace App\Modules\Voucher\Data;

use App\Models\ProductReservation;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use Illuminate\Validation\ValidationException;

final readonly class ReservationRedemptionQuote
{
    /**
     * @param string $checkoutPrice
     * @param string $priceAfterDiscount
     * @param ProviderProductQuote $payment
     */
    private function __construct(
        public string $checkoutPrice,
        public string $priceAfterDiscount,
        public ProviderProductQuote $payment,
    ) {
    }

    /**
     * @param ProductReservation $reservation
     * @param string $checkoutPrice
     * @throws CheckoutUnavailableException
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

        if (!$reservation->hasValidBookingApproval()) {
            throw CheckoutUnavailableException::reservation();
        }

        $price = ProviderProductQuote::salePrice(
            $reservation->price_type,
            $reservation->price_discount,
            $checkoutPrice,
        );

        $quote = ProviderProductQuote::calculate(
            $reservation->payment_source,
            $reservation->fund_provider_product_with_trashed,
            $price,
            $reservation->usesExternalPayment() ? '0.00' : $reservation->voucher->amount_available,
        );

        if (!$quote->hasValidPaymentSplit()) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.invalid_payment_split'),
            ]);
        }

        return new self(currency_format($checkoutPrice), $price, $quote);
    }
}
