<?php

namespace App\Modules\VoucherPass\Http\Controllers\Requester;

use App\Http\Controllers\Controller;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\IndexVoucherPassesRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Transactions\IndexVoucherPassTransactionsRequest;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Vouchers\IndexVoucherPassVouchersRequest;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassResource;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassTransactionResource;
use App\Modules\VoucherPass\Http\Resources\Requester\VoucherPassVoucherResource;
use App\Modules\VoucherPass\Http\Resources\Requester\WebshopVoucherPassTransactionResource;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Modules\VoucherPass\Searches\VoucherPassSearch;
use App\Searches\VouchersSearch;
use App\Searches\VoucherTransactionsSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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

        $search = new VoucherPassSearch([
            'state' => $request->validated('state', VoucherPass::STATE_ACTIVE),
            'order_by' => $request->validated('order_by') ?? 'created_at',
            'order_dir' => $request->validated('order_dir') ?? 'desc',
        ], VoucherPassQuery::forIdentity($request->auth_id()));

        return VoucherPassResource::queryCollection($search->query(), $request->validated('per_page', 15));
    }

    /**
     * Get pass details.
     *
     * @param VoucherPass $voucherPass
     * @throws AuthorizationException
     * @return VoucherPassResource
     */
    public function show(VoucherPass $voucherPass): VoucherPassResource
    {
        $this->authorize('viewRequester', $voucherPass);

        return VoucherPassResource::create($voucherPass);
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

        $query = VoucherPassQuery::vouchers($voucherPass);

        $search = new VouchersSearch([
            'archived' => false,
            ...$request->safe()->only([
                'archived', 'type', 'fund_ids', 'order_by', 'order_dir',
            ]),
        ], $query);

        return VoucherPassVoucherResource::queryCollection($search->query(), $request->validated('per_page', 15));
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

        $query = VoucherPassQuery::transactions($voucherPass);

        return new VoucherTransactionsSearch([
            'targets' => VoucherTransaction::TARGETS,
            ...$request->safe()->only([
                'voucher_id', 'fund_ids', 'direction', 'from', 'to', 'order_by', 'order_dir',
            ]),
        ], $query);
    }
}
