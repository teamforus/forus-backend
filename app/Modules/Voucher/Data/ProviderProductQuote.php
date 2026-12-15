<?php

namespace App\Modules\Voucher\Data;

use App\Models\Data\ProductExternalPayment;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;

final readonly class ProviderProductQuote
{
    /**
     * @param FundProviderProduct|null $approval
     * @param ProductPaymentSource $paymentSource
     * @param string $requesterPrice
     * @param string $providerSettlement
     * @param string $voucherDebit
     * @param string $extraCash
     * @param ProductExternalPayment|null $externalPayment
     */
    private function __construct(
        public ?FundProviderProduct $approval,
        public ProductPaymentSource $paymentSource,
        public string $requesterPrice,
        public string $providerSettlement,
        public string $voucherDebit,
        public string $extraCash,
        public ?ProductExternalPayment $externalPayment = null,
    ) {
    }

    /**
     * @return float
     */
    public static function maxCheckoutPrice(): float
    {
        $limit = (float) Config::get('forus.transactions.max_checkout_price');

        return min(999999.99, max(0, round($limit, 2)));
    }

    /**
     * @param Product $product
     * @param string|null $checkoutPrice
     * @throws ValidationException
     * @return string
     */
    public static function salePriceForProduct(Product $product, ?string $checkoutPrice): string
    {
        $requiresPrice = ProductPriceType::forProduct($product)->requiresCheckoutPrice();

        if ($requiresPrice && $checkoutPrice === null) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.checkout_price_required'),
            ]);
        }

        if (!$requiresPrice && $checkoutPrice !== null) {
            throw ValidationException::withMessages([
                'checkout_price' => __('voucher_pass::validation.checkout_price_unavailable'),
            ]);
        }

        return $requiresPrice
            ? self::salePrice($product->price_type, $product->price_discount, $checkoutPrice)
            : currency_format($product->price);
    }

    /**
     * @param string $type
     * @param string $discount
     * @param string $checkoutPrice
     * @return string
     */
    public static function salePrice(string $type, string $discount, string $checkoutPrice): string
    {
        return match ($type) {
            Product::PRICE_TYPE_INFORMATIONAL => currency_format($checkoutPrice),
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
        $paymentSource = $product->paymentSourceFor($approval);

        if (
            $paymentSource === ProductPaymentSource::Voucher &&
            $voucher->isProductType() &&
            !ProductPriceType::forProduct($product)->requiresCheckoutPrice()
        ) {
            $issuedAmount = currency_format($voucher->amount);

            return new self($approval, $paymentSource, $issuedAmount, $issuedAmount, $issuedAmount, '0.00');
        }

        return self::calculate(
            $paymentSource,
            $approval,
            $price,
            $paymentSource === ProductPaymentSource::Voucher ? $voucher->amount_available : '0.00',
        );
    }

    /**
     * @param ProductPaymentSource $paymentSource
     * @param FundProviderProduct|null $approval
     * @param string $price
     * @param string $voucherBalance
     * @return self
     */
    public static function calculate(
        ProductPaymentSource $paymentSource,
        ?FundProviderProduct $approval,
        string $price,
        string $voucherBalance,
    ): self {
        if ($paymentSource === ProductPaymentSource::External) {
            $payment = ProductExternalPayment::forPrice($price, $approval);

            return new self(
                $approval,
                $paymentSource,
                $payment->amountExternal,
                $payment->amountSponsor,
                '0.00',
                '0.00',
                $payment,
            );
        }

        $requesterPrice = $approval?->isPaymentTypeSubsidy()
            ? currency_format($approval->getUserPrice((float) $price))
            : $price;

        $extraCash = bccomp($requesterPrice, $voucherBalance, 2) > 0
            ? bcsub($requesterPrice, $voucherBalance, 2)
            : '0.00';

        return new self(
            $approval,
            $paymentSource,
            $requesterPrice,
            bcsub($price, $extraCash, 2),
            bcsub($requesterPrice, $extraCash, 2),
            $extraCash,
        );
    }

    /**
     * @return bool
     */
    public function hasValidPaymentSplit(): bool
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
     * @return array{payment_source: ProductPaymentSource, user_price: string, amount_voucher: string,
     *     amount_extra: string, amount_external: string|null}
     */
    public function confirmation(): array
    {
        return [
            'payment_source' => $this->paymentSource,
            'user_price' => $this->requesterPrice,
            'amount_voucher' => $this->voucherDebit,
            'amount_extra' => $this->extraCash,
            'amount_external' => $this->externalPayment === null ? null : $this->externalPayment->amountExternal,
        ];
    }

    /**
     * @param array $quote
     * @throws ValidationException
     * @return void
     */
    public function validatePurchaseQuote(array $quote): void
    {
        foreach ($this->confirmation() as $field => $value) {
            if ($value instanceof ProductPaymentSource) {
                $value = $value->value;
            }

            if (!array_key_exists($field, $quote) || $quote[$field] !== $value) {
                throw ValidationException::withMessages([
                    'quote' => __('voucher_pass::validation.product_quote_changed'),
                ]);
            }
        }
    }

    /**
     * @param string|null $extraCash
     * @param string|null $amountExternal
     * @throws ValidationException
     * @return void
     */
    public function validateCollectionAmounts(?string $extraCash, ?string $amountExternal): void
    {
        if ($this->externalPayment !== null) {
            if ($extraCash !== null) {
                throw ValidationException::withMessages([
                    'amount_extra' => __('voucher_pass::validation.wrong_payment_source'),
                ]);
            }

            if ($amountExternal === null || bccomp($this->externalPayment->amountExternal, $amountExternal, 2) !== 0) {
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
