<?php

namespace App\Services\MeAppApiService;

use App\Models\Identity;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\VoucherTransactionQuery;
use App\Searches\VoucherTransactionsSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ProviderTransactionService
{
    /**
     * @param Identity $identity
     * @param array $filters
     * @param int|null $organizationId
     * @param string|null $orderBy
     * @param string|null $orderDir
     * @return Builder<VoucherTransaction>
     */
    public function employeeTransactionsQuery(
        Identity $identity,
        array $filters,
        ?int $organizationId,
        ?string $orderBy,
        ?string $orderDir,
    ): Builder {
        $search = new VoucherTransactionsSearch(Arr::only($filters, [
            'q', 'state', 'from', 'to', 'amount_min', 'amount_max', 'fund_state',
        ]), VoucherTransaction::query());

        $query = $search->query();

        $query->whereHas('employee', function (Builder $query) use ($identity, $organizationId) {
            $organizationIds = OrganizationQuery::queryForVoucherScanning($identity->address)->select('organizations.id');

            $query->where('identity_address', $identity->address);
            $query->whereIn('employees.organization_id', $organizationIds);

            if ($organizationId !== null) {
                $query->where('organization_id', $organizationId);
            }
        });

        $query->where('initiator', VoucherTransaction::INITIATOR_PROVIDER);

        return VoucherTransactionQuery::order($query, $orderBy, $orderDir);
    }
}
