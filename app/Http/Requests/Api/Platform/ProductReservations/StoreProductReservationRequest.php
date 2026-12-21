<?php

namespace App\Http\Requests\Api\Platform\ProductReservations;

use App\Modules\ProductReservation\Data\ProductReservationQuote;
use App\Modules\ProductReservation\Data\ProductReservationSelection;
use Illuminate\Validation\ValidationException;

class StoreProductReservationRequest extends BaseProductReservationRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...$this->selectionRules(),
            'quote' => $this->has('pass_id') ? ['required', 'array'] : ['sometimes', 'required', 'array'],
        ];
    }

    /**
     * @param ProductReservationQuote $quote
     * @throws ValidationException
     * @return void
     */
    public function validateConfirmedQuote(ProductReservationQuote $quote): void
    {
        if ($this->has('quote') && !$quote->matches($this->validated('quote'))) {
            throw ValidationException::withMessages(['quote' => __('validation.product_reservation.quote_changed')]);
        }
    }

    /**
     * @param ProductReservationSelection $selection
     * @throws ValidationException
     * @return array
     */
    public function validateFields(ProductReservationSelection $selection): array
    {
        return $this->validateReservationFields($selection, forSubmission: true);
    }
}
