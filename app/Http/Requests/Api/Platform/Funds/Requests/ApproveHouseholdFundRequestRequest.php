<?php

namespace App\Http\Requests\Api\Platform\Funds\Requests;

use App\Http\Requests\BaseFormRequest;
use App\Models\FundRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class ApproveHouseholdFundRequestRequest extends BaseFormRequest
{
    /**
     * @throws AuthorizationException
     * @return bool
     */
    public function authorize(): bool
    {
        Gate::authorize('reviewHousehold', [
            $this->getRouteModel('fund_request', FundRequest::class),
            $this->getRouteOrganization(),
        ]);

        return true;
    }

    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            'note' => 'nullable|string|between:0,2000',
            'preview_version' => ['bail', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'print_requested' => 'required|boolean:strict',
        ];
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        return [
            'preview_version.*' => trans('validation.fund_request.stale_review'),
            'print_requested.*' => trans('validation.fund_request.print_requested'),
        ];
    }
}
