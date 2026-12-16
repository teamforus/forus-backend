<?php

namespace App\Http\Controllers\Api\Platform\Provider\Vouchers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Provider\Vouchers\Products\IndexProductsRequest;
use App\Http\Resources\Provider\App\ProviderAppProductResource;
use App\Models\Enums\ProductCheckoutChannel;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Voucher;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\ProductQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Throwable;

class ProductsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param IndexProductsRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException|Throwable
     * @return AnonymousResourceCollection
     */
    public function index(
        IndexProductsRequest $request,
        Voucher $voucher
    ): AnonymousResourceCollection {
        $this->authorize('viewAnyPublic', Product::class);
        $allowExternalReservations = $request->isDashboard() && $request->boolean('reservable');

        $this->authorize('viewRegularVoucherAvailableProductsAsProvider', [
            $voucher, $allowExternalReservations,
        ]);

        $checkForReservableFlag = $request->get('reservable', false);

        $organizationQuery = OrganizationQuery::queryByIdentityPermissions(
            $request->auth_address(),
            Permission::SCAN_VOUCHERS,
        );

        if ($request->get('organization_id') !== null) {
            $organizationQuery->where('id', $request->input('organization_id'));
        }

        $query = ProductQuery::whereAvailableForVoucher(
            Product::query(),
            $voucher,
            $organizationQuery->select('id'),
            $checkForReservableFlag,
            channel: $allowExternalReservations
                ? ProductCheckoutChannel::DashboardReservation
                : ProductCheckoutChannel::LegacyProvider,
        );

        // Product approved to be bought by target voucher
        return ProviderAppProductResource::queryCollection($query->orderBy('products.id'), $request, [
            'voucher' => $voucher,
            'reservable' => !!$checkForReservableFlag,
        ]);
    }
}
