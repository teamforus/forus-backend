<?php

namespace App\Http\Requests\Api\Platform\Organizations\ProductReservations;

use App\Http\Requests\BaseFormRequest;
use App\Models\Organization;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Rules\ProductReservations\ProductIdToReservationRule;
use App\Traits\ThrottleWithMeta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization
 */
class StoreProductReservationRequest extends BaseFormRequest
{
    use ThrottleWithMeta;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @throws \App\Exceptions\AuthorizationJsonException
     * @return bool
     */
    public function authorize(): bool
    {
        $this->throttleKeyPrefix = 'provider_reservations';
        $this->maxAttempts = $this->organization->provider_throttling_value;
        $this->decayMinutes = 180;

        $this->throttleWithKey('to_many_attempts', $this, 'provider_reservation_store');

        return Gate::allows('createProvider', [ProductReservation::class, $this->organization]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $number = $this->input('number');
        $voucher = is_string($number) || is_int($number) ? Voucher::findByPhysicalCard((string) $number) : null;
        $canReserve = $voucher && Gate::allows('availableForProviderReservation', $voucher);

        return [
            'number' => [
                'required',
                ...$canReserve ? [] : [Rule::in([])],
            ],
            'product_id' => [
                'bail', 'required', 'integer',
                Rule::exists('products', 'id')->where('organization_id', $this->organization->id),
                ...$canReserve ? [
                    new ProductIdToReservationRule(
                        $voucher->id,
                        allowExternalPayment: $this->isDashboard(),
                        forImmediateAcceptance: true,
                    ),
                ] : [],
            ],
            'note' => 'nullable|string|max:2000',
        ];
    }

    /**
     * Get the throttle key for the given request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    protected function throttleKey(Request $request): string
    {
        return Str::lower(($this->throttleKeyPrefix ?: '') . $this->organization->id);
    }
}
