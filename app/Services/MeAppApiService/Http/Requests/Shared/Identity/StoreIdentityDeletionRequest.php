<?php

namespace App\Services\MeAppApiService\Http\Requests\Shared\Identity;

use App\Http\Requests\BaseFormRequest;

class StoreIdentityDeletionRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'comment' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
