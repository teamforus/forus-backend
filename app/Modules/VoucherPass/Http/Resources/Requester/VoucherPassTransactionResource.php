<?php

namespace App\Modules\VoucherPass\Http\Resources\Requester;

use App\Models\VoucherTransaction;
use App\Services\MeAppApiService\Http\Resources\Requester\VoucherTransactionResource;

/**
 * @property-read VoucherTransaction $resource
 */
class VoucherPassTransactionResource extends VoucherTransactionResource
{
    public const array LOAD = [
        'product.organization', 'voucher.fund.fund_config',
    ];

    /**
     * @param VoucherTransaction $transaction
     * @return array
     */
    protected function getOptionalFields(VoucherTransaction $transaction): array
    {
        return [];
    }
}
