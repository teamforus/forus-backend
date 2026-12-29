<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\VoucherPasses;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read Voucher $resource
 */
class PassBudgetVoucherResource extends MobileBaseJsonResource
{
    public const array LOAD = [
        'fund.fund_config',
        'fund.organization',
        'top_up_transactions',
        'transactions',
        'product_vouchers',
        'reimbursements_pending',
    ];

    public const array LOAD_NESTED = [
        'fund.logo' => MediaSmallResource::class,
    ];

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $voucher = $this->resource;
        $balance = $voucher->fund->fund_config->voucher_amount_visible ? $voucher->amount_available_cached : null;

        return [
            'id' => $voucher->id,
            'fund' => [
                'id' => $voucher->fund->id,
                'name' => $voucher->fund->name,
                'organization_name' => $voucher->fund->organization->name,
                'logo' => $voucher->fund->logo ? new MediaSmallResource($voucher->fund->logo) : null,
            ],
            'balance' => $balance,
            'balance_locale' => $balance === null ? null : currency_format_locale($balance),
        ];
    }
}
