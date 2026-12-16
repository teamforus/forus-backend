<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\Reservations;

use App\Models\ProductReservation;
use App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses\BaseVoucherPassContentRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexVoucherPassReservationsRequest extends BaseVoucherPassContentRequest
{
    /**
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('viewContentRequester', $this->getVoucherPass());
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'page' => $this->pageRule(),
            'per_page' => $this->perPageRule(),
            'state' => ['sometimes', 'string', Rule::in([
                ProductReservation::STATE_PENDING, ProductReservation::STATE_ACCEPTED, 'expired',
            ])],
            ...$this->orderByRules('created_at'),
        ];
    }
}
