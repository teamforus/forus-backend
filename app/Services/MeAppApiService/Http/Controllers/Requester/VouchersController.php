<?php

namespace App\Services\MeAppApiService\Http\Controllers\Requester;

use App\Http\Controllers\Api\Platform\VouchersController as LegacyVouchersController;
use App\Http\Controllers\Controller;
use App\Http\Resources\VoucherCollectionResource as LegacyVoucherCollectionResource;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\VoucherTransactionQuery;
use App\Searches\VoucherTransactionsSearch;
use App\Services\MeAppApiService\Http\Requests\Requester\Vouchers\IndexVouchersRequest;
use App\Services\MeAppApiService\Http\Requests\Requester\Vouchers\IndexVoucherTransactionsRequest;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherResource;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherTransactionResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VouchersController extends Controller
{
    /**
     * List your vouchers.
     *
     * @param IndexVouchersRequest $request
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(IndexVouchersRequest $request): AnonymousResourceCollection
    {
        $response = resolve(LegacyVouchersController::class)->index($request);
        $paginator = $response->resource;

        $paginator->setCollection($response->collection->map(
            static fn (LegacyVoucherCollectionResource $resource): Voucher => $resource->resource,
        ));

        return VoucherResource::collection($paginator);
    }

    /**
     * Get voucher details.
     *
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return VoucherResource
     */
    public function show(Voucher $voucher): VoucherResource
    {
        $response = resolve(LegacyVouchersController::class)->show($voucher);

        return new VoucherResource($response->resource);
    }

    /**
     * List voucher transactions.
     *
     * @param IndexVoucherTransactionsRequest $request
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function transactions(IndexVoucherTransactionsRequest $request, Voucher $voucher): AnonymousResourceCollection
    {
        $this->authorize('show', $voucher);

        $query = VoucherTransactionQuery::whereForRequesterVoucher(VoucherTransaction::query(), $voucher);

        $search = new VoucherTransactionsSearch([
            'targets' => VoucherTransaction::TARGETS,
            ...$request->safe()->only([
                'direction', 'from', 'to', 'order_by', 'order_dir',
            ]),
        ], $query);

        return VoucherTransactionResource::queryCollection($search->searchRequester(), $request);
    }

    /**
     * Email your voucher.
     *
     * @param Voucher $voucher
     * @throws AuthorizationException
     * @return JsonResponse
     */
    public function sendEmail(Voucher $voucher): JsonResponse
    {
        return resolve(LegacyVouchersController::class)->sendEmail($voucher);
    }
}
