<?php

namespace App\Http\Requests\Api\Platform\ProductReservations;

use App\Modules\ProductReservation\Data\ProductReservationSelection;
use Illuminate\Validation\ValidationException;

class ValidateProductReservationFieldsRequest extends BaseProductReservationRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return $this->selectionRules();
    }

    /**
     * @param ProductReservationSelection $selection
     * @throws ValidationException
     * @return array
     */
    public function validateFields(ProductReservationSelection $selection): array
    {
        return $this->validateReservationFields($selection, forSubmission: false);
    }
}
