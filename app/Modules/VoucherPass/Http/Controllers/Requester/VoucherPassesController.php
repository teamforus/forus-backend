<?php

namespace App\Modules\VoucherPass\Http\Controllers\Requester;

use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\IndexVoucherPassesRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Reservations\IndexVoucherPassReservationsRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Transactions\IndexVoucherPassTransactionsRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\UpdateOwnerDeactivationRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Vouchers\IndexVoucherPassVouchersRequest;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassReservationResource;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassResource;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassTransactionResource;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassVoucherResource;
use App\Modules\VoucherPass\Http\Resources\Requester\WebshopVoucherPassTransactionResource;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Modules\VoucherPass\Searches\VoucherPassSearch;
use App\Searches\ProductReservationsSearch;
use App\Searches\VouchersSearch;
use App\Searches\VoucherTransactionsSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

class VoucherPassesController extends Controller
{
    /**
     * List your passes.
     *
     * @param IndexVoucherPassesRequest $request
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(IndexVoucherPassesRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAnyRequester', VoucherPass::class);

        $query = VoucherPassQuery::whereEffectiveState(
            VoucherPassQuery::forIdentity($request->auth_id()),
            $request->validated('state', VoucherPass::STATE_ACTIVE),
        );

        $fundIds = VoucherPassQuery::webshopFundIds($request->client_type(), $request->implementation());

        if ($fundIds !== null) {
            VoucherPassQuery::whereCoversFunds($query, $fundIds);
        }

        $search = new VoucherPassSearch([
            'order_by' => $request->validated('order_by') ?? 'created_at',
            'order_dir' => $request->validated('order_dir') ?? 'desc',
        ], $query);

        return VoucherPassResource::queryCollection($search->query(), $request->validated('per_page', 15), [
            'webshopFundIds' => $fundIds,
        ]);
    }

    /**
     * Get pass details.
     *
     * @param BaseFormRequest $request
     * @param VoucherPass $voucherPass
     * @throws AuthorizationException
     * @return VoucherPassResource
     */
    public function show(BaseFormRequest $request, VoucherPass $voucherPass): VoucherPassResource
    {
        $this->authorize('viewRequester', $voucherPass);

        return VoucherPassResource::create($voucherPass, [
            'webshopFundIds' => $this->authorizedFundIds($request, $voucherPass),
        ]);
    }

    /**
     * Deactivate or reactivate your pass.
     *
     * @param UpdateOwnerDeactivationRequest $request
     * @param VoucherPass $voucherPass
     * @throws AuthorizationException
     * @throws Throwable
     * @return VoucherPassResource
     */
    public function updateOwnerDeactivation(
        UpdateOwnerDeactivationRequest $request,
        VoucherPass $voucherPass,
    ): VoucherPassResource {
        [$pass, $fundIds] = DB::transaction(function () use ($request, $voucherPass): array {
            $pass = VoucherPass::query()->lockForUpdate()->findOrFail($voucherPass->id);
            $this->authorize('updateOwnerDeactivation', $pass);
            $fundIds = $this->authorizedFundIds($request, $pass);

            $pass->deactivated_by_owner = $request->boolean('deactivated_by_owner');

            if ($pass->isDirty('deactivated_by_owner')) {
                $pass->save();
            }

            return [$pass, $fundIds];
        });

        return VoucherPassResource::create($pass, ['webshopFundIds' => $fundIds]);
    }

    /**
     * List the vouchers covered by a pass.
     *
     * @param IndexVoucherPassVouchersRequest $request
     * @param VoucherPass $voucherPass
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function vouchers(
        IndexVoucherPassVouchersRequest $request,
        VoucherPass $voucherPass,
    ): AnonymousResourceCollection {
        $this->authorize('viewVouchersRequester', $voucherPass);

        $fundIds = $this->authorizedFundIds($request, $voucherPass);
        $query = VoucherPassQuery::vouchers($voucherPass, fundIds: $fundIds);

        $search = new VouchersSearch([
            'archived' => false,
            ...$request->safe()->only([
                'archived', 'type', 'fund_ids', 'order_by', 'order_dir',
            ]),
        ], $query);

        return VoucherPassVoucherResource::queryCollection($search->query(), $request->validated('per_page', 15));
    }

    /**
     * List reservations for a pass's covered vouchers.
     *
     * @param IndexVoucherPassReservationsRequest $request
     * @param VoucherPass $voucherPass
     * @return AnonymousResourceCollection
     */
    public function reservations(
        IndexVoucherPassReservationsRequest $request,
        VoucherPass $voucherPass,
    ): AnonymousResourceCollection {
        $fundIds = $this->authorizedFundIds($request, $voucherPass);
        $search = new ProductReservationsSearch(Arr::whereNotNull($request->safe()->only([
            'state', 'order_by', 'order_dir',
        ])), VoucherPassQuery::reservations($voucherPass, $fundIds));

        return VoucherPassReservationResource::queryCollection($search->query(), $request->validated('per_page', 15));
    }

    /**
     * List transactions for a pass's covered vouchers.
     *
     * @param IndexVoucherPassTransactionsRequest $request
     * @param VoucherPass $voucherPass
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function transactions(
        IndexVoucherPassTransactionsRequest $request,
        VoucherPass $voucherPass,
    ): AnonymousResourceCollection {
        return VoucherPassTransactionResource::queryCollection(
            $this->transactionSearch($request, $voucherPass)->searchRequester(),
            $request->validated('per_page', 10),
        );
    }

    /**
     * @throws AuthorizationException
     */
    public function webshopTransactions(
        IndexVoucherPassTransactionsRequest $request,
        VoucherPass $voucherPass,
    ): AnonymousResourceCollection {
        return WebshopVoucherPassTransactionResource::queryCollection(
            $this->transactionSearch($request, $voucherPass)->searchRequester(),
            $request->validated('per_page', 10),
        );
    }

    /**
     * @throws AuthorizationException
     */
    private function transactionSearch(
        IndexVoucherPassTransactionsRequest $request,
        VoucherPass $voucherPass,
    ): VoucherTransactionsSearch {
        $this->authorize('viewTransactionsRequester', $voucherPass);

        $fundIds = $this->authorizedFundIds($request, $voucherPass);
        $query = VoucherPassQuery::transactions($voucherPass, $fundIds);

        return new VoucherTransactionsSearch([
            'targets' => VoucherTransaction::TARGETS,
            ...$request->safe()->only([
                'voucher_id', 'fund_ids', 'direction', 'from', 'to', 'order_by', 'order_dir',
            ]),
        ], $query);
    }

    /**
     * @param BaseFormRequest $request
     * @param VoucherPass $pass
     * @return int[]|null
     */
    private function authorizedFundIds(BaseFormRequest $request, VoucherPass $pass): ?array
    {
        $fundIds = VoucherPassQuery::webshopFundIds($request->client_type(), $request->implementation());

        if ($fundIds !== null) {
            $query = VoucherPassQuery::whereCoversFunds(VoucherPass::whereKey($pass->id), $fundIds);
            abort_unless($query->exists(), 403);
        }

        return $fundIds;
    }
}
