<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Api\Platform\Provider\VouchersController as LegacyVouchersController;
use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Models\Voucher;
use App\Services\MeAppApiService\Http\Resources\Provider\ProviderVoucherResource;
use Illuminate\Auth\Access\AuthorizationException;

class VouchersController extends Controller
{
    /**
     * Get a scanned voucher.
     *
     * @param BaseFormRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return ProviderVoucherResource
     */
    public function show(BaseFormRequest $request, Voucher $voucher): ProviderVoucherResource
    {
        $response = resolve(LegacyVouchersController::class)->show($request, $voucher);

        return new ProviderVoucherResource($response->resource);
    }
}
