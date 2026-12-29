<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Models\VoucherTransaction;
use App\Services\MeAppApiService\Http\Requests\Provider\Transactions\IndexTransactionsRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\ProviderVoucherTransactionEmployeeResource;
use App\Services\MeAppApiService\ProviderTransactionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TransactionsController extends Controller
{
    /**
     * List your provider transactions.
     *
     * @param IndexTransactionsRequest $request
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(IndexTransactionsRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', VoucherTransaction::class);

        $service = resolve(ProviderTransactionService::class);

        $query = $service->employeeTransactionsQuery(
            $request->identity(),
            $request->safe()->all(),
            organizationId: $request->validated('organization_id'),
            orderBy: $request->validated('order_by'),
            orderDir: $request->validated('order_dir'),
        );

        return ProviderVoucherTransactionEmployeeResource::queryCollection($query, $request);
    }
}
