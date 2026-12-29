<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Transactions;

use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\BaseVoucherPassContentRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexVoucherPassTransactionsRequest extends BaseVoucherPassContentRequest
{
    /**
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('viewTransactionsRequester', $this->getVoucherPass());
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
            'voucher_id' => ['sometimes', 'integer', 'min:1'],
            'fund_ids' => ['sometimes', 'array', 'max:50'],
            'fund_ids.*' => ['integer', 'min:1'],
            'direction' => ['sometimes', 'string', Rule::in(['incoming', 'outgoing'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            ...$this->orderByRules('created_at', 'amount'),
        ];
    }
}
