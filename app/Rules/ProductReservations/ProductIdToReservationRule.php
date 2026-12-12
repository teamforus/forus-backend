<?php

namespace App\Rules\ProductReservations;

use App\Models\Enums\ProductPaymentSource;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationExtraPayment;
use App\Models\Voucher;
use App\Rules\BaseRule;
use App\Scopes\Builders\ProductQuery;
use App\Scopes\Builders\ProductSubQuery;
use Exception;
use Illuminate\Support\Facades\Config;

class ProductIdToReservationRule extends BaseRule
{
    private int $throttleTotalPendingCount;
    private int $throttleRecentlyCanceledCount;

    /**
     * Create a new rule instance.
     *
     * @param int|null $voucherId
     * @param bool $throttle
     * @param bool $allowExtraPayment
     * @param bool $allowExternalPayment
     * @param bool $forImmediateAcceptance
     */
    public function __construct(
        private readonly ?int $voucherId,
        private readonly bool $throttle = false,
        private readonly bool $allowExtraPayment = false,
        private readonly bool $allowExternalPayment = false,
        private readonly bool $forImmediateAcceptance = false,
    ) {
        $this->throttleTotalPendingCount = Config::get('forus.reservations.throttle_total_pending', 100);
        $this->throttleRecentlyCanceledCount = Config::get('forus.reservations.throttle_recently_canceled', 10);
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param string $attribute
     * @param mixed $value
     * @throws Exception
     * @return bool
     */
    public function passes($attribute, mixed $value): bool
    {
        $voucher = Voucher::whereId($this->voucherId)->first();

        if (!$this->voucherId || !$voucher) {
            return $this->reject(__('validation.exists', ['attribute' => __('validation.attributes.voucher_id')]));
        }

        /** @var Product|null $product */
        $product = ProductSubQuery::appendReservationStats([
            'voucher_id' => $voucher->id,
        ], Product::whereId($value))->first();

        if (!$product || !$product->exists) {
            return $this->reject(__('validation.product_reservation.product_not_found'));
        }

        if ($product->isInformational()) {
            return $this->reject(__('validation.product_reservation.product_is_informational'));
        }

        if (!$product->reservationsEnabled()) {
            return $this->reject(__('validation.product_reservation.reservation_not_enabled'));
        }

        if ($product->sold_out) {
            return $this->reject(__('validation.product_reservation.product_sold_out'));
        }

        if (!$voucher->fund->fund_config->allow_reservations) {
            return $this->reject(__('validation.product_reservation.reservation_not_allowed_by_fund'));
        }

        $approval = $product->getFundProviderProduct($voucher->fund);

        if ($approval?->payment_source === ProductPaymentSource::External) {
            if (!$this->allowExternalPayment) {
                return $this->reject(trans('validation.product_reservation.external_payment_not_supported'));
            }

            if (!$voucher->fund->allowsExternalPayments()) {
                return $this->reject(__('validation.external_payment_disabled'));
            }

            if (!$product->supportsExternalReservation()) {
                return $this->reject(trans('validation.product_reservation.external_payment_product_type'));
            }

            if (
                $this->forImmediateAcceptance &&
                $approval->externalPaymentAmounts($product->price)->requiresCollection()
            ) {
                return $this->reject(__('validation.product_reservation.external_payment_not_supported'));
            }

            if (!$voucher->hasMinimumBalanceForExternalPayment()) {
                return $this->reject(trans('validation.product_reservation.external_payment_min_balance'));
            }
        } elseif (
            $product->fundPrice($voucher->fund) > $voucher->amount_available &&
            !$this->isExtraPaymentEnabled($voucher, $product)
        ) {
            return $this->reject(__('validation.product_reservation.not_enough_voucher_funds'));
        }

        // validate total limit
        if (!$this->hasStock($product['limit_total_available'] ?? null)) {
            return $this->reject(__('validation.product_reservation.no_total_stock'));
        }

        // validate voucher limit
        if (!$this->hasStock($product['limit_available'] ?? null)) {
            return $this->reject(__('validation.product_reservation.no_identity_stock'));
        }

        // multiple reservations with unpaid extra by the same vouchers are not allowed
        if ($this->allowExtraPayment && $product->product_reservations()
            ->where('state', ProductReservation::STATE_WAITING)
            ->where('voucher_id', $voucher->id)
            ->whereRelation('extra_payment', 'state', '!=', ReservationExtraPayment::STATE_PAID)
            ->exists()) {
            return $this->reject(__('validation.product_reservation.reservations_has_unpaid_extra'));
        }

        if ($this->throttle && $product->product_reservations()->whereIn(
            'state',
            [ProductReservation::STATE_PENDING]
        )->where('voucher_id', $voucher->id)->count() >= $this->throttleTotalPendingCount) {
            return $this->reject(__('validation.product_reservation.reservations_limit_reached', [
                'count' => $this->throttleTotalPendingCount,
            ]));
        }

        if ($this->throttle && $product->product_reservations()->where([
            'voucher_id' => $voucher->id,
            'state' => ProductReservation::STATE_CANCELED_BY_CLIENT,
        ])->where('canceled_at', '>=', now()->subHour())->count() >= $this->throttleRecentlyCanceledCount) {
            return $this->reject(__('validation.product_reservation.too_many_canceled_reservations_for_product', [
                'count' => $this->throttleRecentlyCanceledCount,
            ]));
        }

        // check validity
        return ProductQuery::approvedForFundsAndActiveFilter(Product::query(), $voucher->fund_id)
            ->where('id', $product->id)
            ->exists() || $this->reject('Product not available.');
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @return bool
     */
    protected function isExtraPaymentEnabled(Voucher $voucher, Product $product): bool
    {
        if (!$this->allowExtraPayment) {
            return false;
        }

        return $product->reservationExtraPaymentsEnabled($voucher->fund, $voucher->amount_available);
    }

    /**
     * @param ?int $limit
     * @return bool
     */
    protected function hasStock(?int $limit): bool
    {
        return is_null($limit) || ($limit > 0);
    }
}
