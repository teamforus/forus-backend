<?php

namespace App\Modules\ProductReservation\Data;

use App\Models\Data\ProductExternalPayment;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;

final readonly class ProductReservationQuote
{
    public bool $checkoutPriceRequired;

    /**
     * @param ProductPriceType $priceType
     * @param ProductPaymentSource $paymentSource
     * @param string|null $priceDiscount
     * @param string|null $priceUser
     * @param string|null $amountVoucher
     * @param string|null $amountExtra
     * @param string|null $amountExternal
     * @param string $providerAmount
     */
    private function __construct(
        public ProductPriceType $priceType,
        public ProductPaymentSource $paymentSource,
        public ?string $priceDiscount = null,
        public ?string $priceUser = null,
        public ?string $amountVoucher = null,
        public ?string $amountExtra = null,
        public ?string $amountExternal = null,
        public string $providerAmount = '0.00',
    ) {
        $this->checkoutPriceRequired = $priceType->requiresCheckoutPrice();
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @param string|null $balance
     * @param bool $splitPayment
     * @return self
     */
    public static function forVoucher(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
        ?string $balance = null,
        bool $splitPayment = true,
    ): self {
        $type = ProductPriceType::forProduct($product);
        $source = $product->paymentSourceFor($approval);

        if ($type->requiresCheckoutPrice()) {
            $discount = $product->hasDiscountPriceType() ? $product->price_discount : null;

            return new self($type, $source, priceDiscount: $discount);
        }

        if ($source === ProductPaymentSource::External) {
            $payment = ProductExternalPayment::forPrice($product->price, $approval);

            return new self(
                $type,
                $source,
                priceUser: $payment->amountExternal,
                amountVoucher: '0.00',
                amountExtra: '0.00',
                amountExternal: $payment->amountExternal,
                providerAmount: $payment->amountSponsor,
            );
        }

        $price = $product->requesterPriceForApproval($approval);
        $available = $splitPayment ? ($balance ?? $voucher->amount_available) : $price;
        $debit = bccomp($available, $price, 2) < 0 ? $available : $price;
        $extra = bcsub($price, $debit, 2);

        return new self(
            $type,
            $source,
            priceUser: $price,
            amountVoucher: $debit,
            amountExtra: $extra,
            amountExternal: '0.00',
            providerAmount: bcsub($product->price, $extra, 2),
        );
    }

    /**
     * @return bool
     */
    public function requiresExtraPayment(): bool
    {
        return $this->amountExtra !== null && bccomp($this->amountExtra, '0', 2) > 0;
    }

    /**
     * @return array<string, string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'price_type' => $this->priceType->value,
            'price_discount' => $this->priceDiscount,
            'payment_source' => $this->paymentSource->value,
            'checkout_price_required' => $this->checkoutPriceRequired,
            'price_user' => $this->priceUser,
            'amount_voucher' => $this->amountVoucher,
            'amount_extra' => $this->amountExtra,
            'amount_external' => $this->amountExternal,
        ];
    }

    /**
     * @param array $submitted
     * @return bool
     */
    public function matches(array $submitted): bool
    {
        foreach ($this->toArray() as $key => $value) {
            if (!array_key_exists($key, $submitted) || $submitted[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}
