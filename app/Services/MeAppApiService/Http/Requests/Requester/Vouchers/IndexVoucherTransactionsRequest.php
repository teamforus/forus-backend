<?php

namespace App\Services\MeAppApiService\Http\Requests\Requester\Vouchers;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

class IndexVoucherTransactionsRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
            'direction' => ['sometimes', 'string', Rule::in(['incoming', 'outgoing'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            ...$this->orderByRules('created_at', 'amount'),
        ];
    }
}
