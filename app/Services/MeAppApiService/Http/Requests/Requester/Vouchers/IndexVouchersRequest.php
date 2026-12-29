<?php

namespace App\Services\MeAppApiService\Http\Requests\Requester\Vouchers;

use App\Http\Requests\Api\Platform\Vouchers\IndexVouchersRequest as LegacyIndexVouchersRequest;
use Illuminate\Support\Arr;

class IndexVouchersRequest extends LegacyIndexVouchersRequest
{
    /**
     * @return bool
     */
    public function onlyInternalVouchers(): bool
    {
        return false;
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), ['product_id', 'allow_reimbursements']);
    }
}
