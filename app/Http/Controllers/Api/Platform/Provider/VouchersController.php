<?php

namespace App\Http\Controllers\Api\Platform\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\Provider\App\ProviderAppVoucherResource;
use App\Models\Voucher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class VouchersController extends Controller
{
    /**
     * @param BaseFormRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return ProviderAppVoucherResource
     */
    public function show(BaseFormRequest $request, Voucher $voucher): ProviderAppVoucherResource
    {
        $useAsProvider = Gate::inspect('useAsProvider', $voucher);

        if ($useAsProvider->denied()) {
            $canScanBudgetVoucher = $voucher->isBudgetType() && $request->isMeApp() && $request->client_version() >= 1
                && Gate::any([
                    'useChildVoucherAsProvider',
                    'viewRegularVoucherAvailableProductsAsProvider',
                ], $voucher);

            if (!$canScanBudgetVoucher) {
                $useAsProvider->authorize();
            }
        }

        return ProviderAppVoucherResource::create($voucher);
    }
}
