<?php

namespace App\Http\Controllers\Api\Platform\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Provider\Transactions\IndexTransactionsRequest;
use App\Http\Resources\Provider\ProviderVoucherTransactionEmployeeResource;
use App\Models\VoucherTransaction;
use App\Services\MeAppApiService\ProviderTransactionService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TransactionsController extends Controller
{
    /**
     * @param IndexTransactionsRequest $request
     * @throws \Illuminate\Auth\Access\AuthorizationException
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
