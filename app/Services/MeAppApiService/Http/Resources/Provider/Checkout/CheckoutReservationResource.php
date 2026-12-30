<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Checkout;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\ProductReservation;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;

/**
 * @property-read ProductReservation $resource
 */
#[SchemaName('PassReservationResource')]
class CheckoutReservationResource extends MobileBaseJsonResource
{
    public const array LOAD = [
        'product',
        'voucher.fund.organization',
    ];

    public const array LOAD_NESTED = [
        'product.photos' => MediaSmallResource::class,
    ];

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $reservation = $this->resource;
        $photo = $reservation->product->photos->first();
        $requiresPrice = $reservation->requiresCheckoutPrice();

        return [
            'id' => $reservation->id,
            'code' => $reservation->code,
            'payment_source' => $reservation->payment_source,
            'checkout_price_required' => $requiresPrice,
            'price_type' => $reservation->price_type,
            'price_discount' => $reservation->price_discount,
            'amount_external' => $requiresPrice ? null : $reservation->amount_external,
            'amount_external_locale' => $requiresPrice ? null : currency_format_locale($reservation->amount_external),
            'product_id' => $reservation->product_id,
            'product_name' => $reservation->product->name,
            'product_photo' => $photo ? new MediaSmallResource($photo) : null,
            'fund_organization_name' => $reservation->voucher->fund->organization->name,
            'first_name' => $reservation->first_name,
            'last_name' => $reservation->last_name,
            ...$this->makeTimestamps($reservation->only([
                'birth_date', 'expire_at',
            ]), true),
            ...$this->makeTimestamps($reservation->only([
                'created_at',
            ])),
        ];
    }
}
