<?php

namespace App\Http\Requests\Api\Platform\Vouchers;

use App\Http\Requests\BaseFormRequest;
use App\Models\Voucher;

class IndexVouchersRequest extends BaseFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return $this->isAuthenticated();
    }

    /**
     * @return bool
     */
    public function onlyInternalVouchers(): bool
    {
        return $this->isMeApp();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'state' => 'nullable|in:' . implode(',', Voucher::STATES),
            'per_page' => $this->perPageRule(),
            'fund_ids' => ['sometimes', 'array', 'max:50'],
            'fund_ids.*' => ['integer', 'min:1'],
            'product_id' => 'nullable|integer|exists:products,id',
            'type' => 'nullable|in:' . implode(',', Voucher::TYPES),
            'archived' => 'nullable|boolean',
            'allow_reimbursements' => 'nullable|boolean',
            'implementation_id' => 'nullable|exists:implementations,id',
            'implementation_key' => 'nullable|exists:implementations,key',
            ...$this->orderByRules('created_at', 'voucher_type', 'amount'),
        ];
    }
}
