<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Vouchers;

use App\Models\Enums\VoucherType;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\BaseVoucherPassContentRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexVoucherPassVouchersRequest extends BaseVoucherPassContentRequest
{
    /**
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('viewVouchersRequester', $this->getVoucherPass());
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
            'fund_ids' => ['sometimes', 'array', 'max:50'],
            'fund_ids.*' => ['integer', 'min:1'],
            'archived' => ['sometimes', 'boolean'],
            'type' => ['sometimes', Rule::enum(VoucherType::class)],
            ...$this->orderByRules('created_at', 'amount'),
        ];
    }
}
