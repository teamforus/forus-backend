<?php

namespace App\Http\Resources\Requester;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\BaseJsonResource;
use App\Modules\ProductReservation\Data\ProductReservationOptions;
use App\Modules\ProductReservation\Data\ProductReservationProfile;
use App\Modules\ProductReservation\Data\ProductReservationVoucherOption;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * @property-read ProductReservationOptions $resource
 */
class ProductReservationOptionsResource extends BaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $identityId = BaseFormRequest::createFrom($request)->auth_id();
        $passes = [];

        foreach ($this->resource->passes as $option) {
            $pass = $option['pass'];
            $profile = $option['profile'];
            $holder = $profile?->holder ?? $pass->holderProfileData();

            $holder['birth_date'] = $profile
                ? $profile->birthDate
                : ProductReservationProfile::validatedBirthDate($holder);

            $card = (new VoucherPassResource($pass))->cardFields($identityId, $holder);

            $addresses = [];

            foreach ($profile?->addresses ?? [] as $type => $address) {
                $addresses[] = ['type' => $type, ...$address];
            }

            $passes[] = [
                'id' => $pass->id,
                'code' => $pass->code,
                ...Arr::only($card, [
                    'access_type', 'label', 'first_name', 'last_name', 'owner_birth_date',
                    'owner_birth_date_locale', 'owner_municipality_code', 'style',
                ]),
                'voucher_ids' => $option['voucher_ids'],
                'profile_incomplete' => $profile?->incomplete ?? false,
                'addresses' => $addresses,
            ];
        }

        return [
            'vouchers' => array_map($this->voucherFields(...), $this->resource->vouchers),
            'direct_voucher_ids' => $this->resource->directVoucherIds,
            'passes' => $passes,
        ];
    }

    /**
     * @param Request $request
     * @param JsonResponse $response
     * @return void
     */
    public function withResponse(Request $request, JsonResponse $response): void
    {
        $response->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param ProductReservationVoucherOption $option
     * @return array
     */
    private function voucherFields(ProductReservationVoucherOption $option): array
    {
        $voucher = $option->voucher;

        return [
            'id' => $voucher->id,
            'number' => $voucher->number,
            'fund_id' => $voucher->fund_id,
            'issuer_name' => $voucher->fund->organization->name,
            'amount_locale' => $voucher->fund->fund_config->hide_voucher_amount
                ? null
                : currency_format_locale($voucher['balance']),
            'remaining_uses' => $option->remainingUses,
            ...$this->makeTimestamps([
                'reservable_expire_at' => $option->reservableExpireAt,
            ], dateOnly: true),
            'quote' => $option->quote->toArray(),
        ];
    }
}
