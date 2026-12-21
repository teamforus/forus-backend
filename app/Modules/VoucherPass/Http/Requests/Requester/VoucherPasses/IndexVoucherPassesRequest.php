<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses;

use App\Http\Requests\BaseFormRequest;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexVoucherPassesRequest extends BaseFormRequest
{
    /**
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('viewAnyRequester', VoucherPass::class);
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...$this->orderByRules('created_at', 'id'),
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
            'state' => ['sometimes', 'string', Rule::in(VoucherPass::STATES)],
        ];
    }
}
