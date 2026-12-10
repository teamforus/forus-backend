<?php

namespace App\Modules\Voucher\Services;

use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\Voucher\Data\ProviderProductQuote;
use App\Modules\Voucher\Data\ReservationRedemptionQuote;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use App\Scopes\Builders\FundProviderQuery;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\ProductQuery;
use App\Scopes\Builders\VoucherQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

readonly class ProviderCheckoutService
{
    /**
     * @param Identity $identity
     * @param Organization $provider
     */
    public function __construct(private Identity $identity, private Organization $provider)
    {
    }

    /**
     * @param Identity $identity
     * @param int $organizationId
     * @return Organization
     */
    public static function resolveProvider(Identity $identity, int $organizationId): Organization
    {
        return OrganizationQuery::queryForVoucherScanning($identity->address)->findOrFail($organizationId);
    }

    /**
     * @return self
     */
    public function reauthorizeProvider(): self
    {
        $provider = self::resolveProvider($this->identity, $this->provider->id);

        return new self($this->identity, $provider);
    }

    /**
     * @param int $fundId
     * @return string|null
     */
    public function fundProviderState(int $fundId): ?string
    {
        return $this->provider->fund_providers()->where('fund_id', $fundId)->value('state');
    }

    /**
     * @param string $productId
     * @throws CheckoutUnavailableException
     * @return Product
     */
    public function findProviderProductOrFail(string $productId): Product
    {
        return Product::where('organization_id', $this->provider->id)->find($productId)
            ?? throw CheckoutUnavailableException::product();
    }

    /**
     * @param Builder<Voucher> $query
     * @return Builder<Voucher>
     */
    public function chargeableBudgetVouchers(Builder $query): Builder
    {
        return $this->approvedBudgetVouchers($query)->where('balance', '>=', '0.02');
    }

    /**
     * @param Builder<Voucher> $query
     * @return Builder<Voucher>
     */
    public function approvedBudgetVouchers(Builder $query): Builder
    {
        $query->whereNull('product_id')
            ->whereHas('fund.providers', function (Builder $query) {
                $query->where('organization_id', $this->provider->id);

                FundProviderQuery::whereApprovedForPayment($query, 'allow_budget');
            });

        return Voucher::query()->fromSub(VoucherQuery::addBalanceFields($query), 'vouchers');
    }

    /**
     * @param Builder<Voucher> $query
     * @param int|null $reservationId
     * @return array<int, int>
     */
    public function redeemableReservationIds(Builder $query, ?int $reservationId = null): array
    {
        $query->whereRelation('product', 'organization_id', $this->provider->id)
            ->whereRelation('product_reservation', 'state', ProductReservation::STATE_PENDING)
            ->whereDoesntHave('transactions')
            ->with([
                'product', 'product_reservation.product', 'product_reservation.voucher',
                'product_reservation.extra_payment.refunds_completed',
                'product_reservation.extra_payment.refunds_pending',
            ]);

        if ($reservationId !== null) {
            $query->where('product_reservation_id', $reservationId);
        }

        return $query->get()->filter(function (Voucher $voucher) {
            $reservation = $voucher->product_reservation;

            return $this->canRedeemIssuedVoucher($voucher)
                && Gate::allows('acceptProvider', [$reservation, $this->provider]);
        })->pluck('product_reservation_id')->unique()->all();
    }

    /**
     * @param Builder<Voucher> $query
     * @param int|null $reservationId
     * @return Builder<ProductReservation>
     */
    public function redeemableReservations(Builder $query, ?int $reservationId = null): Builder
    {
        return ProductReservation::whereIntegerInRaw('id', $this->redeemableReservationIds($query, $reservationId));
    }

    /**
     * @param Builder<Voucher> $query
     * @param string $reservationId
     * @param string $checkoutPrice
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return ReservationRedemptionQuote
     */
    public function quoteReservation(
        Builder $query,
        string $reservationId,
        string $checkoutPrice,
    ): ReservationRedemptionQuote {
        $id = filter_var(ltrim($reservationId, '0'), FILTER_VALIDATE_INT);

        if ($id === false) {
            throw CheckoutUnavailableException::reservation();
        }

        $reservation = $this->redeemableReservations($query, $id)->first()
            ?? throw CheckoutUnavailableException::reservation();

        return ReservationRedemptionQuote::forReservation($reservation, $checkoutPrice);
    }

    /**
     * @param Builder<Voucher> $query
     * @param Product $product
     * @param string $price
     * @return Builder<Voucher>
     */
    public function vouchersForProduct(Builder $query, Product $product, string $price): Builder
    {
        $approvalRelations = [
            'fund.providers' => function (HasMany $providers) use ($product) {
                $providers->where('organization_id', $this->provider->id)->with([
                    'fund_provider_products' => function (HasMany $approvals) use ($product) {
                        $approvals
                            ->where('product_id', $product->id)
                            ->latest()
                            ->latest('id')
                            ->limit(1);
                    },
                ]);
            },
        ];

        $discountOffer = $product->hasDiscountPriceType();
        $vouchers = (clone $query)->with('product')->with($discountOffer ? $approvalRelations : [])->get();

        $eligibleVouchers = $vouchers->filter(function (Voucher $voucher) use ($product, $price, $discountOffer) {
            if (!$this->productsForVoucher($voucher)->whereKey($product->id)->exists()) {
                return false;
            }

            if ($discountOffer) {
                return self::quoteForProductPurchase($voucher, $product, $price)->isPayable();
            }

            return true;
        });

        return $query->whereIntegerInRaw('vouchers.id', $eligibleVouchers->modelKeys())->with($approvalRelations);
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param string $price
     * @return ProviderProductQuote
     */
    public static function quoteForProductPurchase(
        Voucher $voucher,
        Product $product,
        string $price,
    ): ProviderProductQuote {
        $approval = $voucher->fund->providers
            ->flatMap(fn (FundProvider $provider) => $provider->fund_provider_products)
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->first();

        return ProviderProductQuote::forVoucherChoice($voucher, $product, $approval, $price);
    }

    /**
     * @param Voucher $voucher
     * @return Builder<Product>
     */
    public function productsForVoucher(Voucher $voucher): Builder
    {
        $query = ProductQuery::whereNotInformational(Product::where('organization_id', $this->provider->id));

        if ($voucher->isProductType()) {
            if (!$this->canRedeemIssuedVoucher($voucher) || $voucher->transactions()->exists()) {
                return $query->whereRaw('1 = 0');
            }

            if (!$voucher->product->usesExternalPayment($voucher->fund)) {
                return $query->whereKey($voucher->product_id);
            }
        }

        return ProductQuery::whereAvailableForVoucher(
            $query,
            $voucher,
            $this->provider->id,
            checkReservationFlags: false,
            validateLimits: $voucher->isBudgetType(),
            allowExtraCash: true,
            externalPriceTypes: [...Product::EXTERNAL_RESERVATION_PRICE_TYPES, ...Product::PRICE_DISCOUNT_TYPES],
        );
    }

    /**
     * @param Builder<Voucher> $query
     * @return Builder<Voucher>
     */
    public function eligibleVouchers(Builder $query): Builder
    {
        $query->whereHas('fund', function (Builder $query) {
            FundQuery::whereIsInternalConfiguredAndActive($query);
            FundQuery::whereUsesInternalVouchers($query);
        });

        return VoucherQuery::whereNotExpiredAndActive($query);
    }

    /**
     * @param Voucher $voucher
     * @param array $data
     * @throws CheckoutUnavailableException
     * @return Product|null
     */
    public function lockPaymentProduct(Voucher $voucher, array $data): ?Product
    {
        $productId = $data['product_id'] ?? (isset($data['reservation_id']) ? $voucher->product_id : null);

        if ($productId === null) {
            return null;
        }

        return Product::where('organization_id', $this->provider->id)->lockForUpdate()->find($productId)
            ?? throw (isset($data['reservation_id'])
                ? CheckoutUnavailableException::reservation()
                : CheckoutUnavailableException::product());
    }

    /**
     * @param Voucher $voucher
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param array $data
     * @param Product|null $product
     * @param int|null $voucherPassId
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function submitLockedPayment(
        Voucher $voucher,
        Builder $paymentVoucherQuery,
        array $data,
        ?Product $product,
        ?int $voucherPassId,
    ): VoucherTransaction {
        Gate::authorize('makeTransactionThrottle', $voucher);

        $paymentVoucherQuery->whereKey($voucher->id);
        $note = $data['note'] ?? null;
        $extraAmount = $data['amount_extra'] ?? null;
        $extraMethod = $data['amount_extra_payment_method'] ?? null;
        $externalMethod = $data['amount_external_payment_method'] ?? null;

        if (isset($data['reservation_id'])) {
            return $this->redeemReservation(
                $paymentVoucherQuery,
                $voucher,
                $data['reservation_id'],
                $data['checkout_price'] ?? null,
                $data['amount_external'] ?? null,
                $externalMethod,
                $note,
                $voucherPassId,
            );
        }

        if ($product !== null) {
            return $this->purchaseProduct(
                $paymentVoucherQuery,
                $voucher,
                $product,
                $data['checkout_price'] ?? null,
                $extraAmount,
                $data['amount_external'] ?? null,
                $extraMethod,
                $externalMethod,
                $note,
                $voucherPassId,
            );
        }

        return $this->chargeAmount(
            $paymentVoucherQuery,
            $voucher,
            $data['amount'],
            $data['product_category_id'],
            $extraAmount,
            $extraMethod,
            $note,
            $voucherPassId,
        );
    }

    /**
     * @param Voucher $voucher
     * @return bool
     */
    private function canRedeemIssuedVoucher(Voucher $voucher): bool
    {
        $product = $voucher->product;

        if (!$product || $product->trashed() || $product->expired) {
            return false;
        }

        // a standalone voucher needs a free unit, while a reservation uses the unit it already holds
        if (!$product->unlimited_stock) {
            $reserved = $voucher->product_reservation_id === null ? $product->countReserved() : 0;

            if ($product->countSold() + $reserved >= $product->total_amount) {
                return false;
            }
        }

        return ProductQuery::approvedForFundsFilter(
            $this->provider->products()->whereKey($product->id),
            $voucher->fund_id,
        )->exists();
    }

    /**
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param Voucher $voucher
     * @param int $reservationId
     * @param string|null $checkoutPrice
     * @param string|null $externalAmount
     * @param string|null $externalMethod
     * @param string|null $note
     * @param int|null $voucherPassId
     * @throws Throwable
     * @return VoucherTransaction
     */
    private function redeemReservation(
        Builder $paymentVoucherQuery,
        Voucher $voucher,
        int $reservationId,
        ?string $checkoutPrice,
        ?string $externalAmount,
        ?string $externalMethod,
        ?string $note,
        ?int $voucherPassId,
    ): VoucherTransaction {
        $reservation = $this->redeemableReservations($paymentVoucherQuery, $reservationId)->lockForUpdate()->first();

        if ($reservation?->product_voucher?->id !== $voucher->id) {
            throw CheckoutUnavailableException::reservation();
        }

        $quote = null;

        if ($reservation->requiresCheckoutPrice()) {
            if ($checkoutPrice === null) {
                throw ValidationException::withMessages([
                    'checkout_price' => __('voucher_pass::validation.checkout_price_required'),
                ]);
            }

            $quote = ReservationRedemptionQuote::forReservation($reservation, $checkoutPrice);

            if ($externalAmount === null || bccomp($quote->payment->amountExternal, $externalAmount, 2) !== 0) {
                throw ValidationException::withMessages([
                    'amount_external' => __('voucher_pass::validation.external_amount_changed'),
                ]);
            }

            $reservation->update([
                'amount' => $quote->payment->amountSponsor,
                'amount_voucher' => '0.00',
                'amount_external' => $quote->payment->amountExternal,
            ]);
        } elseif ($checkoutPrice !== null || $externalAmount !== null) {
            $field = $checkoutPrice !== null ? 'checkout_price' : 'amount_external';

            throw ValidationException::withMessages([$field => __('validation.prohibited', ['attribute' => $field])]);
        }

        $method = $this->paymentMethodForAmount(
            'amount_external_payment_method',
            $externalMethod,
            $reservation->usesExternalPayment() ? $reservation->amount_external : null,
        );

        return $reservation->acceptByApp($this->identity->address, $note, $voucherPassId, $method, $quote);
    }

    /**
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param Voucher $voucher
     * @param Product $product
     * @param string|null $checkoutPrice
     * @param string|null $confirmedExtraCash
     * @param string|null $confirmedExternal
     * @param string|null $extraMethod
     * @param string|null $externalMethod
     * @param string|null $note
     * @param int|null $voucherPassId
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return VoucherTransaction
     */
    private function purchaseProduct(
        Builder $paymentVoucherQuery,
        Voucher $voucher,
        Product $product,
        ?string $checkoutPrice,
        ?string $confirmedExtraCash,
        ?string $confirmedExternal,
        ?string $extraMethod,
        ?string $externalMethod,
        ?string $note,
        ?int $voucherPassId,
    ): VoucherTransaction {
        $price = ProviderProductQuote::priceForCheckout($product, $checkoutPrice);
        $eligibleVoucher = $this->vouchersForProduct($paymentVoucherQuery, $product, $price)->first();

        if (!$eligibleVoucher || (!$product->unlimited_stock && $product->countSold() >= $product->total_amount)) {
            throw CheckoutUnavailableException::product();
        }

        $quote = self::quoteForProductPurchase($eligibleVoucher, $product, $price);
        $quote->validateConfirmedAmounts($confirmedExtraCash, $confirmedExternal);

        $settled = bccomp($quote->providerSettlement, '0', 2) === 0 && (
            $quote->amountExternal !== null ||
            ($eligibleVoucher->isBudgetType() && $quote->approval?->isPaymentTypeSubsidy())
        );

        return $this->recordPayment($voucher, [
            'amount' => $quote->providerSettlement,
            'amount_voucher' => $quote->voucherDebit,
            'payment_source' => $quote->paymentSource(),
            'amount_external' => $quote->amountExternal,
            'amount_extra_payment_method' => $this->paymentMethodForAmount(
                'amount_extra_payment_method',
                $extraMethod,
                $quote->extraCash,
            ),
            'amount_external_payment_method' => $this->paymentMethodForAmount(
                'amount_external_payment_method',
                $externalMethod,
                $quote->amountExternal,
            ),
            'price_before_discount' => $checkoutPrice,
            'price_after_discount' => $checkoutPrice !== null ? $price : null,
            'amount_extra_cash' => bccomp($quote->extraCash, '0', 2) > 0 ? $quote->extraCash : null,
            'product_id' => $product->id,
            'fund_provider_product_id' => $quote->approval?->id,
            'state' => $settled ? VoucherTransaction::STATE_SUCCESS : VoucherTransaction::STATE_PENDING,
        ], $note, $voucherPassId);
    }

    /**
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param Voucher $voucher
     * @param string|int|float $amount
     * @param int $productCategoryId
     * @param string|int|float|null $extraCash
     * @param string|null $extraMethod
     * @param string|null $note
     * @param int|null $voucherPassId
     * @throws ValidationException
     * @return VoucherTransaction
     */
    private function chargeAmount(
        Builder $paymentVoucherQuery,
        Voucher $voucher,
        string|int|float $amount,
        int $productCategoryId,
        string|int|float|null $extraCash,
        ?string $extraMethod,
        ?string $note,
        ?int $voucherPassId,
    ): VoucherTransaction {
        $budgetVoucher = $this->chargeableBudgetVouchers($paymentVoucherQuery)->firstOrFail();

        if (bccomp((string) $amount, $budgetVoucher->amount_available, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => __('validation.voucher.not_enough_funds'),
            ]);
        }

        return $this->recordPayment($voucher, [
            'amount' => $amount,
            'product_category_id' => $productCategoryId,
            'amount_extra_cash' => $extraCash,
            'amount_extra_payment_method' => $this->paymentMethodForAmount(
                'amount_extra_payment_method',
                $extraMethod,
                $extraCash,
            ),
        ], $note, $voucherPassId);
    }

    /**
     * @param string $field
     * @param string|null $method
     * @param string|int|float|null $amount
     * @throws ValidationException
     * @return VoucherTransactionPaymentMethod|null
     */
    private function paymentMethodForAmount(
        string $field,
        ?string $method,
        string|int|float|null $amount,
    ): ?VoucherTransactionPaymentMethod {
        $required = bccomp((string) ($amount ?? 0), '0', 2) > 0;

        if ($required && $method === null) {
            throw ValidationException::withMessages([$field => __('voucher_pass::validation.payment_method_required')]);
        }

        if (!$required && $method !== null) {
            throw ValidationException::withMessages([
                $field => __('voucher_pass::validation.payment_method_unavailable'),
            ]);
        }

        return $method === null ? null : VoucherTransactionPaymentMethod::from($method);
    }

    /**
     * @param Voucher $voucher
     * @param array{amount: string|int|float, amount_voucher?: string, amount_extra_cash?: string|int|float|null,
     *     product_id?: int, fund_provider_product_id?: int|null, product_category_id?: int, state?: string,
     *     payment_source?: ProductPaymentSource, amount_external?: string|null,
     *     amount_extra_payment_method?: VoucherTransactionPaymentMethod|null,
     *     amount_external_payment_method?: VoucherTransactionPaymentMethod|null,
     *     price_before_discount?: string|null, price_after_discount?: string|null} $payment
     * @param string|null $note
     * @param int|null $voucherPassId
     * @return VoucherTransaction
     */
    private function recordPayment(
        Voucher $voucher,
        array $payment,
        ?string $note,
        ?int $voucherPassId,
    ): VoucherTransaction {
        if ($voucherPassId !== null) {
            $payment['voucher_pass_id'] = $voucherPassId;
        }

        return $voucher->makeProviderPayment(
            $this->provider,
            $this->provider->findEmployee($this->identity->address),
            $payment,
            $note,
        );
    }
}
