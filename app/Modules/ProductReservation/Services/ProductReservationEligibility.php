<?php

namespace App\Modules\ProductReservation\Services;

use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Modules\ProductReservation\Data\ProductReservationQuote;
use App\Scopes\Builders\ProductQuery;
use App\Scopes\Builders\ProductReservationQuery;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;

final readonly class ProductReservationEligibility
{
    /**
     * @param bool $throttle
     * @param bool $allowExtraPayment
     * @param bool $allowExternalPayment
     * @param bool $forImmediateAcceptance
     */
    public function __construct(
        private bool $throttle,
        private bool $allowExtraPayment,
        private bool $allowExternalPayment,
        private bool $forImmediateAcceptance,
    ) {
    }

    /**
     * @return self
     */
    public static function forRequester(): self
    {
        return new self(
            throttle: true,
            allowExtraPayment: true,
            allowExternalPayment: true,
            forImmediateAcceptance: false,
        );
    }

    /**
     * The product must carry the reservation statistics for this voucher.
     *
     * @param Voucher $voucher
     * @param Product $product
     * @return string|null
     */
    public function checkEligibility(Voucher $voucher, Product $product): ?string
    {
        $approval = $product->getFundProviderProduct($voucher->fund);
        $result = $this->resolveQuoteOrError($voucher, $product, $approval);

        return is_string($result) ? $result : null;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @throws ValidationException
     * @return ProductReservationQuote
     */
    public function requireEligibleQuote(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
    ): ProductReservationQuote {
        $result = $this->resolveQuoteOrError($voucher, $product, $approval);

        if (is_string($result)) {
            throw ValidationException::withMessages(['product_id' => $result]);
        }

        return $result;
    }

    /**
     * The options query already scopes approved funds and loads balance and activity per voucher.
     *
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @param Product $stats
     * @return ProductReservationQuote|null
     */
    public function getQuoteIfEligible(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
        Product $stats,
    ): ?ProductReservationQuote {
        if ($this->findProductAndPaymentError($voucher, $product, $approval) || $this->findUsageLimitError($stats)) {
            return null;
        }

        $balance = currency_format($voucher['balance']);
        $quote = ProductReservationQuote::forVoucher($voucher, $product, $approval, $balance);

        if ($this->findBalanceError($voucher, $product, $quote, $balance)) {
            return null;
        }

        $error = $this->findReservationActivityError(
            $voucher,
            $product,
            hasUnpaidReservation: $voucher['has_unpaid_reservation'],
            pendingCount: $voucher['pending_count'],
            recentlyCanceledCount: $voucher['recently_canceled_count'],
        );

        return $error === null ? $quote : null;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param ProductReservationQuote $quote
     * @param string|null $balance
     * @return string|null
     */
    private function findBalanceError(
        Voucher $voucher,
        Product $product,
        ProductReservationQuote $quote,
        ?string $balance = null,
    ): ?string {
        if (
            $quote->paymentSource === ProductPaymentSource::External &&
            !$voucher->hasMinimumBalanceForExternalPayment($balance)
        ) {
            return trans('validation.product_reservation.external_payment_min_balance');
        }

        if (
            $quote->requiresExtraPayment() &&
            (!$this->allowExtraPayment ||
                !$product->reservationExtraPaymentsEnabled($voucher->fund, $quote->amountVoucher))
        ) {
            return __('validation.product_reservation.not_enough_voucher_funds');
        }

        return null;
    }

    /**
     * @param Product $product
     * @return string|null
     */
    private function findUsageLimitError(Product $product): ?string
    {
        $total = $product['limit_total_available'];
        $available = $product['limit_available'];

        if ($total !== null && $total <= 0) {
            return __('validation.product_reservation.no_total_stock');
        }

        if ($available !== null && $available <= 0) {
            return __('validation.product_reservation.no_identity_stock');
        }

        return null;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @return ProductReservationQuote|string
     */
    private function resolveQuoteOrError(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
    ): ProductReservationQuote|string {
        $error = $this->findProductAndPaymentError($voucher, $product, $approval);

        if ($error !== null) {
            return $error;
        }

        $quote = ProductReservationQuote::forVoucher($voucher, $product, $approval);

        return $this->findBalanceError($voucher, $product, $quote)
            ?? $this->findUsageLimitError($product)
            ?? $this->findReservationActivityError($voucher, $product)
            ?? $this->findOfferAvailabilityError($voucher, $product)
            ?? $quote;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param FundProviderProduct|null $approval
     * @return string|null
     */
    private function findProductAndPaymentError(
        Voucher $voucher,
        Product $product,
        ?FundProviderProduct $approval,
    ): ?string {
        if ($product->isPayoutInformation()) {
            return __('validation.product_reservation.product_is_informational');
        }

        if (!$product->reservationsEnabled()) {
            return __('validation.product_reservation.reservation_not_enabled');
        }

        if ($product->sold_out) {
            return __('validation.product_reservation.product_sold_out');
        }

        if (!$voucher->fund->fund_config->allow_reservations) {
            return __('validation.product_reservation.reservation_not_allowed_by_fund');
        }

        return $product->reservationPaymentError(
            $voucher->fund,
            $approval,
            $this->allowExternalPayment,
            $this->forImmediateAcceptance,
        );
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param bool|null $hasUnpaidReservation
     * @param int|null $pendingCount
     * @param int|null $recentlyCanceledCount
     * @return string|null
     */
    private function findReservationActivityError(
        Voucher $voucher,
        Product $product,
        ?bool $hasUnpaidReservation = null,
        ?int $pendingCount = null,
        ?int $recentlyCanceledCount = null,
    ): ?string {
        if ($this->allowExtraPayment) {
            $hasUnpaidReservation ??= ProductReservationQuery::whereWaitingForPayment($product->product_reservations())
                ->where('voucher_id', $voucher->id)
                ->exists();

            if ($hasUnpaidReservation) {
                return __('validation.product_reservation.reservations_has_unpaid_extra');
            }
        }

        if (!$this->throttle) {
            return null;
        }

        $pendingLimit = Config::get('forus.reservations.throttle_total_pending', 100);
        $canceledLimit = Config::get('forus.reservations.throttle_recently_canceled', 10);

        $pendingCount ??= $product->product_reservations()
            ->where('voucher_id', $voucher->id)
            ->where('state', ProductReservation::STATE_PENDING)
            ->count();

        if ($pendingCount >= $pendingLimit) {
            return __('validation.product_reservation.reservations_limit_reached', [
                'count' => $pendingLimit,
            ]);
        }

        $recentlyCanceledCount ??= ProductReservationQuery::whereRecentlyCanceledByClient(
            $product->product_reservations(),
        )->where('voucher_id', $voucher->id)->count();

        if ($recentlyCanceledCount >= $canceledLimit) {
            return __('validation.product_reservation.too_many_canceled_reservations_for_product', [
                'count' => $canceledLimit,
            ]);
        }

        return null;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @return string|null
     */
    private function findOfferAvailabilityError(Voucher $voucher, Product $product): ?string
    {
        $available = ProductQuery::approvedForFundsAndActiveFilter(Product::query(), $voucher->fund_id)
            ->whereKey($product->id)
            ->exists();

        return $available ? null : 'Product not available.';
    }
}
