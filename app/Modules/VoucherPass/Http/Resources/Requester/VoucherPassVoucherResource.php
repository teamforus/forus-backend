<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherFundResource;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherProductResource;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherResource;
use Exception;
use Illuminate\Http\Request;

/**
 * @property-read Voucher $resource
 */
class VoucherPassVoucherResource extends VoucherResource
{
    public const array LOAD = [
        ...parent::LOAD,
        'product_vouchers',
    ];

    public const array LOAD_NESTED = [
        'fund' => VoucherFundResource::class,
        'product' => VoucherProductResource::class,
    ];

    /**
     * @param Request $request
     * @throws Exception
     * @return array
     */
    public function toArray(Request $request): array
    {
        return $this->getSharedFields($this->resource);
    }
}
