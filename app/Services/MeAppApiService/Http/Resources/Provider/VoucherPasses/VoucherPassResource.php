<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses;

use App\Modules\VoucherPass\Data\PassCheckoutSummary;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read PassCheckoutSummary $resource
 */
class VoucherPassResource extends MobileBaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $summary = $this->resource;

        return [
            'id' => $summary->passId,
            'can_charge_amount' => $summary->canChargeAmount,
            'redeemable_reservations_count' => $summary->redeemableReservationsCount,
            'purchasable_products_count' => $summary->purchasableProductsCount,
        ];
    }
}
