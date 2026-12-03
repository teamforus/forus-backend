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
     * @return ProviderAppVoucherResource|\Illuminate\Auth\Access\Response
     */
    public function show(BaseFormRequest $request, Voucher $voucher)
    {
        $useAsProvider = Gate::inspect('useAsProvider', $voucher);
        $useChildVouchers = Gate::allows('useChildVoucherAsProvider', $voucher);
        $sellProductsToVouchers = Gate::allows('viewRegularVoucherAvailableProductsAsProvider', $voucher);

        $isMobileClient = $request->isMeApp();
        $clientVersion = $request->client_version();
        $isUpdatedClient = $isMobileClient && $clientVersion && $clientVersion >= 1;

        if ($useAsProvider->allowed() || ($isUpdatedClient && ($useChildVouchers || $sellProductsToVouchers))) {
            return ProviderAppVoucherResource::create($voucher);
        }

        return $useAsProvider->authorize();
    }
}
