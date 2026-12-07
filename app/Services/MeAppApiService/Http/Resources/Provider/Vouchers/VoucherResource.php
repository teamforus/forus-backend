<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Vouchers;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Enums\FundState;
use App\Models\Fund;
use App\Models\Voucher;
use App\Modules\Voucher\Data\VoucherCheckoutSummary;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\CheckoutProductResource;
use App\Services\MeAppApiService\Http\Resources\Shared\OrganizationResource;
use Illuminate\Http\Request;

/**
 * @property-read Voucher $resource
 */
class VoucherResource extends MobileBaseJsonResource
{
    public const array LOAD_NESTED = [
        'fund.logo' => MediaSmallResource::class,
        'fund.organization' => OrganizationResource::class,
        'product' => CheckoutProductResource::class,
    ];

    protected VoucherCheckoutSummary $summary;

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $voucher = $this->resource;
        $balance = $this->summary->visibleBalance;

        return [
            'id' => $voucher->id,
            'type' => $voucher->type,
            'fund' => $this->fundDetails($voucher->fund, $request),
            'balance' => $balance,
            'balance_locale' => $balance === null ? null : currency_format_locale($balance),
            'can_charge_amount' => $this->summary->canChargeAmount,
            'redeemable_reservations_count' => $this->summary->redeemableReservationsCount,
            'purchasable_products_count' => $this->summary->purchasableProductsCount,
            'product' => $voucher->product ? new CheckoutProductResource($voucher->product) : null,
            'reservation_id' => $voucher->product_reservation_id,
        ];
    }

    /**
     * @param Fund $fund
     * @param Request $request
     * @return array
     */
    private function fundDetails(Fund $fund, Request $request): array
    {
        return [
            ...$fund->only([
                'id', 'name',
            ]),
            'state' => FundState::forFund($fund),
            'organization' => (new OrganizationResource($fund->organization))->toArray($request),
            'logo' => (new MediaSmallResource($fund->logo))->toArray($request),
        ];
    }
}
