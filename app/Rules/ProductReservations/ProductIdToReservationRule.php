<?php

namespace App\Rules\ProductReservations;

use App\Models\Product;
use App\Models\Voucher;
use App\Modules\ProductReservation\Services\ProductReservationEligibility;
use App\Rules\BaseRule;
use App\Scopes\Builders\ProductSubQuery;
use Exception;

class ProductIdToReservationRule extends BaseRule
{
    private readonly ProductReservationEligibility $eligibility;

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
        bool $throttle = false,
        bool $allowExtraPayment = false,
        bool $allowExternalPayment = false,
        bool $forImmediateAcceptance = false,
    ) {
        $this->eligibility = new ProductReservationEligibility(
            $throttle,
            $allowExtraPayment,
            $allowExternalPayment,
            $forImmediateAcceptance,
        );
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

        $product = ProductSubQuery::appendReservationStats([
            'voucher_id' => $voucher->id,
        ], Product::whereId($value))->first();

        if (!$product || !$product->exists) {
            return $this->reject(__('validation.product_reservation.product_not_found'));
        }

        $error = $this->eligibility->checkEligibility($voucher, $product);

        return $error === null || $this->reject($error);
    }
}
