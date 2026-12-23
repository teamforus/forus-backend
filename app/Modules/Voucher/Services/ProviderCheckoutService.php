<?php

namespace App\Modules\Voucher\Services;

use App\Models\Enums\ProductCheckoutChannel;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Enums\VoucherTransactionPaymentMethod;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Implementation;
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
use App\Scopes\Builders\ProductSubQuery;
use App\Scopes\Builders\VoucherQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
     * @return array<int, int>
     */
    public function redeemableReservationIds(Builder $query): array
    {
        return $this->redeemableReservationVouchers($query)->pluck('product_reservation_id')->unique()->all();
    }

    /**
     * @param Builder<Voucher> $query
     * @return Builder<ProductReservation>
     */
    public function redeemableReservations(Builder $query): Builder
    {
        return ProductReservation::whereIntegerInRaw('id', $this->redeemableReservationIds($query));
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

        $query->where('product_reservation_id', $id);

        $reservation = $this->redeemableReservationVouchers($query)->first()?->product_reservation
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
        $approvalRelations = $this->productApprovalRelations($product);
        $requiresPrice = ProductPriceType::forProduct($product)->requiresCheckoutPrice();
        $vouchers = self::productVoucherQuery(clone $query, $product->id, $requiresPrice)
            ->with($requiresPrice ? $approvalRelations : [])
            ->get();

        $eligibleVouchers = $vouchers->filter(function (Voucher $voucher) use ($product, $price, $requiresPrice) {
            if (!$this->isProductAvailableForVoucher($voucher, $product)) {
                return false;
            }

            return !$requiresPrice || self::quoteForProductPurchase($voucher, $product, $price)
                ->isWithinCheckoutLimits($voucher['fund_amount_remaining']);
        });

        return $query->whereIntegerInRaw('vouchers.id', $eligibleVouchers->modelKeys())->with($approvalRelations);
    }

    /**
     * @param Builder<Voucher> $query
     * @param Product $product
     * @param string $salePrice
     * @throws Throwable
     * @return ProviderProductQuote|null
     */
    public function quoteForEligibleVoucher(
        Builder $query,
        Product $product,
        string $salePrice,
    ): ?ProviderProductQuote {
        $requiresPrice = ProductPriceType::forProduct($product)->requiresCheckoutPrice();

        $voucher = self::productVoucherQuery($query, $product->id, $requiresPrice)
            ->with($this->productApprovalRelations($product))
            ->first();

        if (!$voucher || !$this->isProductAvailableForVoucher($voucher, $product)) {
            return null;
        }

        $quote = self::quoteForProductPurchase($voucher, $product, $salePrice);

        return $requiresPrice && !$quote->isWithinCheckoutLimits($voucher['fund_amount_remaining']) ? null : $quote;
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

        if ($approval?->isExpired()) {
            $approval = null;
        }

        return ProviderProductQuote::forVoucherChoice($voucher, $product, $approval, $price);
    }

    /**
     * @param Voucher $voucher
     * @throws Throwable
     * @return Builder<Product>
     */
    public function productsForVoucher(Voucher $voucher): Builder
    {
        $query = Product::where('organization_id', $this->provider->id);

        $query->where(function (Builder $products) use ($voucher) {
            ProductQuery::whereNotInformational($products);

            $products->orWhere(function (Builder $informational) use ($voucher) {
                $informational->where('products.qr_enabled', true);

                $informational->whereNotExists(
                    Implementation::query()
                        ->whereRelation('fund_configs', 'fund_id', $voucher->fund_id)
                        ->whereColumn('voucher_payout_informational_product_id', 'products.id')
                );
            });
        });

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
            channel: ProductCheckoutChannel::ProviderApp,
            maxExternalAmount: ProviderProductQuote::maxCheckoutPrice(),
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
     * @param Voucher|null $fundingVoucher
     * @throws CheckoutUnavailableException
     * @return Product|ProductReservation|null
     */
    public function lockPaymentTarget(
        Voucher $voucher,
        array $data,
        ?Voucher $fundingVoucher,
    ): Product|ProductReservation|null {
        $reservationId = $data['reservation_id'] ?? null;
        $productId = $data['product_id'] ?? ($reservationId !== null ? $voucher->product_id : null);

        if ($productId === null) {
            return null;
        }

        $product = Product::where('organization_id', $this->provider->id)->lockForUpdate()->find($productId)
            ?? throw ($reservationId !== null
                ? CheckoutUnavailableException::reservation()
                : CheckoutUnavailableException::product());

        if ($reservationId === null) {
            return $product;
        }

        $reservation = $voucher->product_reservation()->whereKey($reservationId)->lockForUpdate()->first();

        if (!$reservation) {
            return null;
        }

        if ($reservation->needsFundingVoucherLock()) {
            if ($fundingVoucher?->id !== $reservation->voucher_id) {
                return null;
            }

            $reservation->setRelation('voucher', $fundingVoucher);
        }

        $voucher->setRelation('product', $product);
        $reservation->setRelation('product', $product);
        $reservation->setRelation('product_voucher', $voucher);

        $extraPayment = $reservation->extra_payment()->lockForUpdate()->first();
        $reservation->setRelation('extra_payment', $extraPayment);

        if ($extraPayment) {
            $extraPayment->setRelation('refunds_completed', $extraPayment->refunds_completed()->lockForUpdate()->get());
            $extraPayment->setRelation('refunds_pending', $extraPayment->refunds_pending()->lockForUpdate()->get());
        }

        return $reservation;
    }

    /**
     * @param Voucher $voucher
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param array $data
     * @param Product|ProductReservation|null $paymentTarget
     * @param int|null $voucherPassId
     * @throws Throwable
     * @return VoucherTransaction
     */
    public function submitLockedPayment(
        Voucher $voucher,
        Builder $paymentVoucherQuery,
        array $data,
        Product|ProductReservation|null $paymentTarget,
        ?int $voucherPassId,
    ): VoucherTransaction {
        Gate::authorize('makeTransactionThrottle', $voucher);

        $paymentVoucherQuery->whereKey($voucher->id);

        if (isset($data['reservation_id'])) {
            if (!$paymentTarget instanceof ProductReservation ||
                !$paymentVoucherQuery->whereDoesntHave('transactions')->exists() ||
                !$this->canRedeemReservation($voucher, $paymentTarget)) {
                throw CheckoutUnavailableException::reservation();
            }

            return $this->redeemReservation($paymentTarget, $data, $voucherPassId);
        }

        $note = $data['note'] ?? null;
        $extraMethod = $data['amount_extra_payment_method'] ?? null;

        if ($paymentTarget instanceof Product) {
            return $this->purchaseProduct(
                $paymentVoucherQuery,
                $voucher,
                $paymentTarget,
                checkoutPrice: $data['checkout_price'] ?? null,
                confirmedQuote: $data['quote'],
                extraMethod: $extraMethod,
                externalMethod: $data['amount_external_payment_method'] ?? null,
                note: $note,
                voucherPassId: $voucherPassId,
            );
        }

        return $this->chargeAmount(
            $paymentVoucherQuery,
            $voucher,
            $data['amount'],
            $data['product_category_id'],
            $data['amount_extra'] ?? null,
            $extraMethod,
            $note,
            $voucherPassId,
        );
    }

    /**
     * @param Builder<Voucher> $query
     * @param int $productId
     * @param bool $requiresPrice
     * @return Builder<Voucher>
     */
    private static function productVoucherQuery(Builder $query, int $productId, bool $requiresPrice): Builder
    {
        if ($requiresPrice) {
            $query->addSelect(['fund_amount_remaining' => ProductSubQuery::remainingFundAmount($productId)]);
        }

        return $query->with('product');
    }

    /**
     * @param Product $product
     * @return array
     */
    private function productApprovalRelations(Product $product): array
    {
        return [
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
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @throws Throwable
     * @return bool
     */
    private function isProductAvailableForVoucher(Voucher $voucher, Product $product): bool
    {
        return $this->productsForVoucher($voucher)->whereKey($product->id)->exists();
    }

    /**
     * @param Builder<Voucher> $query
     * @return Collection<int, Voucher>
     */
    private function redeemableReservationVouchers(Builder $query): Collection
    {
        $query->whereRelation('product', 'organization_id', $this->provider->id)
            ->whereRelation('product_reservation', 'state', ProductReservation::STATE_PENDING)
            ->whereDoesntHave('transactions')
            ->with([
                'product', 'product_reservation.product', 'product_reservation.voucher.fund.fund_config',
                'product_reservation.extra_payment.refunds_completed',
                'product_reservation.extra_payment.refunds_pending',
            ]);

        return $query->get()->filter(function (Voucher $voucher) {
            return $this->canRedeemReservation($voucher, $voucher->product_reservation);
        });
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

        if (!$product->hasStockForVoucher($voucher)) {
            return false;
        }

        return ProductQuery::approvedForFundsFilter(
            $this->provider->products()->whereKey($product->id),
            $voucher->fund_id,
            filterExcludedProviders: true,
        )->exists();
    }

    /**
     * @param Voucher $voucher
     * @param ProductReservation $reservation
     * @return bool
     */
    private function canRedeemReservation(Voucher $voucher, ProductReservation $reservation): bool
    {
        $fundingVoucher = $reservation->voucher;

        if (!$fundingVoucher || $reservation->voucher_transaction_id !== null ||
            !$reservation->matchesProductVoucher($voucher, $fundingVoucher) ||
            !$fundingVoucher->isBudgetType()) {
            return false;
        }

        if ($reservation->requiresCheckoutPrice()) {
            if ($voucher->amount > 0 || $reservation->amount_extra > 0) {
                return false;
            }

            if (!$reservation->usesExternalPayment() &&
                (!$fundingVoucher->isVoucherType() || $fundingVoucher->expired)) {
                return false;
            }
        }

        return $this->canRedeemIssuedVoucher($voucher)
            && Gate::allows('acceptProvider', [$reservation, $this->provider]);
    }

    /**
     * @param ProductReservation $reservation
     * @param array $data
     * @param int|null $voucherPassId
     * @throws Throwable
     * @return VoucherTransaction
     */
    private function redeemReservation(
        ProductReservation $reservation,
        array $data,
        ?int $voucherPassId,
    ): VoucherTransaction {
        $quote = null;
        $externalAmount = $reservation->usesExternalPayment() ? $reservation->amount_external : null;

        if ($reservation->requiresCheckoutPrice()) {
            if (!isset($data['checkout_price'])) {
                throw ValidationException::withMessages([
                    'checkout_price' => __('voucher_pass::validation.checkout_price_required'),
                ]);
            }

            $quote = ReservationRedemptionQuote::forReservation($reservation, $data['checkout_price']);
            $externalAmount = $quote->payment->externalPayment?->amountExternal;

            $quote->payment->validateQuote($data['quote'] ?? []);
        } else {
            foreach (['checkout_price', 'quote'] as $field) {
                if (isset($data[$field])) {
                    throw ValidationException::withMessages([
                        $field => __('validation.prohibited', ['attribute' => $field]),
                    ]);
                }
            }
        }

        $externalMethod = $this->paymentMethodForAmount(
            'amount_external_payment_method',
            $data['amount_external_payment_method'] ?? null,
            $externalAmount,
        );

        $extraMethod = $this->paymentMethodForAmount(
            'amount_extra_payment_method',
            $data['amount_extra_payment_method'] ?? null,
            $quote?->payment->extraCash,
        );

        if ($quote !== null) {
            $reservation->update([
                'amount' => $quote->payment->providerSettlement,
                'amount_voucher' => $quote->payment->voucherDebit,
                'amount_external' => $externalAmount ?? '0.00',
            ]);

            $reservation->product_voucher->update(['amount' => $quote->payment->voucherDebit]);
        }

        return $reservation->acceptByApp(
            $this->identity->address,
            note: $data['note'] ?? null,
            voucherPassId: $voucherPassId,
            externalPaymentMethod: $externalMethod,
            quote: $quote,
            extraPaymentMethod: $extraMethod,
        );
    }

    /**
     * @param Builder<Voucher> $paymentVoucherQuery
     * @param Voucher $voucher
     * @param Product $product
     * @param string|null $checkoutPrice
     * @param array $confirmedQuote
     * @param string|null $extraMethod
     * @param string|null $externalMethod
     * @param string|null $note
     * @param int|null $voucherPassId
     * @throws Throwable
     * @return VoucherTransaction
     */
    private function purchaseProduct(
        Builder $paymentVoucherQuery,
        Voucher $voucher,
        Product $product,
        ?string $checkoutPrice,
        array $confirmedQuote,
        ?string $extraMethod,
        ?string $externalMethod,
        ?string $note,
        ?int $voucherPassId,
    ): VoucherTransaction {
        $salePrice = ProviderProductQuote::salePriceForProduct($product, $checkoutPrice);
        $quote = $this->quoteForEligibleVoucher($paymentVoucherQuery, $product, $salePrice);

        if (!$quote || (!$product->unlimited_stock && $product->countSold() >= $product->total_amount)) {
            throw CheckoutUnavailableException::product();
        }

        $quote->validateQuote($confirmedQuote);

        $settled = bccomp($quote->providerSettlement, '0', 2) === 0 && (
            $quote->externalPayment !== null ||
            ($voucher->isBudgetType() && $quote->approval?->isPaymentTypeSubsidy())
        );

        return $this->recordPayment($voucher, [
            'amount' => $quote->providerSettlement,
            'amount_voucher' => $quote->voucherDebit,
            'payment_source' => $quote->paymentSource,
            'amount_external' => $quote->externalPayment?->amountExternal,
            'amount_extra_payment_method' => $this->paymentMethodForAmount(
                'amount_extra_payment_method',
                $extraMethod,
                $quote->extraCash,
            ),
            'amount_external_payment_method' => $this->paymentMethodForAmount(
                'amount_external_payment_method',
                $externalMethod,
                $quote->externalPayment?->amountExternal,
            ),
            'price_before_discount' => $checkoutPrice,
            'price_after_discount' => $checkoutPrice !== null ? $salePrice : null,
            'product_price' => $quote->productPrice,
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
     *     product_price?: string, price_before_discount?: string|null,
     *     price_after_discount?: string|null} $payment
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
