<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\ProductReservation;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @property-read ProductReservation $resource
 */
class VoucherPassReservationResource extends MobileBaseJsonResource
{
    public const array LOAD = [
        'product.organization', 'voucher.fund.fund_config', 'fund_provider_product_with_trashed', 'voucher_transaction',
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
        $product = $reservation->product;
        $fund = $reservation->voucher->fund;
        $photo = $product->photos->first();

        return [
            ...$reservation->only([
                'id', 'code', 'state', 'state_locale',
            ]),
            'expired' => $reservation->isExpired(),
            'price_voucher_locale' => $reservation->requesterPriceSnapshot()->price_locale,
            'external_price_locale' => $reservation->externalPriceLocale(),
            'amount_extra_locale' => $reservation->amount_extra > 0 ? currency_format_locale($reservation->amount_extra) : null,
            'can_view_detail' => Gate::allows('view', $reservation),
            'product' => [
                'id' => $product->id,
                ...$product->translateColumns($product->only([
                    'name',
                ])),
                'photo' => $photo ? new MediaSmallResource($photo) : null,
                'organization' => $product->organization->only([
                    'id', 'name',
                ]),
            ],
            'fund' => [
                'id' => $fund->id,
                ...$fund->translateColumns($fund->only([
                    'name',
                ])),
            ],
            ...$this->makeTimestamps($reservation->only([
                'created_at',
            ])),
        ];
    }
}
