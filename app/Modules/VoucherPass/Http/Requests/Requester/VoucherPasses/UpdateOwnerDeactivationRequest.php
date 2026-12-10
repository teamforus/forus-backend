<?php

namespace App\Modules\VoucherPass\Http\Requests\Requester\VoucherPasses;

use App\Http\Requests\BaseFormRequest;

class UpdateOwnerDeactivationRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'deactivated_by_owner' => ['required', 'boolean'],
        ];
    }
}
