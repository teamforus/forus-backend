<?php

namespace App\Http\Requests\Api\Identity;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;

class IdentityStoreShared2FATokenRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'client_type' => [
                'sometimes',
                'required',
                'string',
                Rule::in([
                    ...Config::get('forus.clients.requester_mobile'),
                    ...Config::get('forus.clients.provider_mobile'),
                ]),
            ],
        ];
    }
}
