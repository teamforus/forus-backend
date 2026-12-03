<?php

namespace App\Http\Requests\Api\Platform\Organizations\ProductReservations;

use App\Http\Requests\BaseFormRequest;
use App\Models\Organization;
use App\Models\ProductReservation;
use App\Rules\ProductReservations\ProviderProductReservationBatchItemPermissionsRule;
use App\Rules\ProductReservations\ProviderProductReservationBatchItemStockRule;
use App\Rules\ProductReservations\ProviderProductReservationBatchRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * @property Organization $organization
 */
class StoreProductReservationBatchRequest extends BaseFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('createProviderBatch', [ProductReservation::class, $this->organization]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @param array|null $reservations
     * @return array
     */
    public function rules(?array $reservations = null): array
    {
        $rows = $reservations ?? $this->input('reservations');
        $reservationsRule = new ProviderProductReservationBatchRule();

        $rules = [
            'reservations' => ['bail', 'required', 'array', ...$reservations === null ? ['list'] : [], 'min:1'],
            'reservations.*' => ['bail', 'required', 'array', $reservationsRule],
        ];

        if (Validator::make(['reservations' => $rows], $rules)->passes()) {
            $data = $reservationsRule->inflateReservationsData($rows);

            $rules['reservations.*'][] = new ProviderProductReservationBatchItemPermissionsRule($this->organization, $data);
            $rules['reservations.*'][] = new ProviderProductReservationBatchItemStockRule($this->organization, $data);
        }

        return [...$rules, ...$this->uploadedCSVFileRules()];
    }

    /**
     * @param array $reservations
     * @return \Illuminate\Validation\Validator
     */
    public function validateRows(array $reservations = []): \Illuminate\Validation\Validator
    {
        return Validator::make(compact('reservations'), $this->rules($reservations));
    }
}
