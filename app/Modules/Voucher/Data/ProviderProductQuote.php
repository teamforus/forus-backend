<?php

namespace App\Modules\Voucher\Data;

use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;

final readonly class ProviderProductQuote
{
    /**
     * @param FundProviderProduct|null $approval
     * @param string $requesterPrice
     * @param string $providerSettlement
     * @param string $voucherDebit
     * @param string $extraCash
     * @param string|null $amountExternal
     */
    private function __construct(
        public ?FundProviderProduct $approval,
        public string $requesterPrice,
        public string $providerSettlement,
        public string $voucherDebit,
        public string $extraCash,
        public ?string $amountExternal = null,
    ) {
    }

    /**
     * @param Product $product
     * @param string|null $checkoutPrice
     * @throws ValidationException
     * @return string
     */
    public static function priceForCheckout(Product $product, ?string $checkoutPrice): string
    {
        $isDiscount = $product->hasDiscountPriceType();

        if ($isDiscount && $checkoutPrice === null) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.checkout_price_required'),
            ]);
        }

        if (!$isDiscount && $checkoutPrice !== null) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.checkout_price_unavailable'),
            ]);
        }

        return $isDiscount
            ? self::discountedPrice($product->price_type, $product->price_discount, $checkoutPrice)
            : currency_format($product->price);
    }

    /**
     * @param string $type
     * @param string $discount
     * @param string $checkoutPrice
     * @return string
     */
    public static function discountedPrice(string $type, string $discount, string $checkoutPrice): string
    {
        return match ($type) {
            Product::PRICE_TYPE_DISCOUNT_FIXED => bccomp($checkoutPrice, $discount, 2) > 0
                ? bcsub($checkoutPrice, $discount, 2)
                : '0.00',
            Product::PRICE_TYPE_DISCOUNT_PERCENTAGE => currency_format(bcdiv(
                bcmul($checkoutPrice, bcsub('100', $discount, 2), 4),
                '100',
                6,
            )),
        };
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @param string $price
     * @return self
     */
    public static function forVoucherChoice(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
        string $price,
    ): self {
        if ($approval?->payment_source === ProductPaymentSource::External) {
            $payment = $approval->externalPaymentAmounts($price);

            return new self(
                $approval,
                $payment->amountExternal,
                $payment->amountSponsor,
                '0.00',
                '0.00',
                $payment->amountExternal,
            );
        }

        if ($voucher->isProductType() && !$product->hasDiscountPriceType()) {
            $issuedAmount = currency_format($voucher->amount);

            return new self($approval, $issuedAmount, $issuedAmount, $issuedAmount, '0.00');
        }

        $requesterPrice = $approval?->isPaymentTypeSubsidy() ? currency_format($approval->getUserPrice((float) $price)) : $price;
        $balance = $voucher->amount_available;
        $extraCash = bccomp($requesterPrice, $balance, 2) > 0 ? bcsub($requesterPrice, $balance, 2) : '0.00';

        return new self(
            $approval,
            $requesterPrice,
            bcsub($price, $extraCash, 2),
            bcsub($requesterPrice, $extraCash, 2),
            $extraCash,
        );
    }

    /**
     * @return ProductPaymentSource
     */
    public function paymentSource(): ProductPaymentSource
    {
        return $this->approval?->payment_source ?? ProductPaymentSource::Voucher;
    }

    /**
     * @return bool
     */
    public function isPayable(): bool
    {
        if (bccomp($this->extraCash, '0', 2) === 0) {
            return true;
        }

        $maxExtraCash = (string) Config::get('forus.transactions.max_amount_extra_cash');

        return bccomp($this->voucherDebit, '0.02', 2) >= 0
            && bccomp($this->extraCash, '0.02', 2) >= 0
            && bccomp($this->extraCash, $maxExtraCash, 2) <= 0;
    }

    /**
     * @param string|null $extraCash
     * @param string|null $amountExternal
     * @throws ValidationException
     * @return void
     */
    public function validateConfirmedAmounts(?string $extraCash, ?string $amountExternal): void
    {
        if ($this->amountExternal !== null) {
            if ($extraCash !== null) {
                throw ValidationException::withMessages([
                    'amount_extra' => __('voucher_pass::validation.wrong_payment_source'),
                ]);
            }

            if (bccomp($this->amountExternal, $amountExternal ?? '0', 2) !== 0) {
                throw ValidationException::withMessages([
                    'amount_external' => __('voucher_pass::validation.external_amount_changed'),
                ]);
            }
        } elseif ($amountExternal !== null) {
            throw ValidationException::withMessages([
                'amount_external' => __('voucher_pass::validation.wrong_payment_source'),
            ]);
        } elseif (bccomp($this->extraCash, $extraCash ?? '0', 2) !== 0) {
            throw ValidationException::withMessages([
                'amount_extra' => __('voucher_pass::validation.extra_cash_changed'),
            ]);
        }
    }
}
