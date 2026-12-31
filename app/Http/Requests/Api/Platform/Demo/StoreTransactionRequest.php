<?php

namespace App\Http\Requests\Api\Platform\Demo;

use App\Http\Requests\BaseFormRequest;
use App\Models\Organization;
use App\Models\Permission;
use App\Scopes\Builders\OrganizationQuery;
use Illuminate\Validation\Rule;

class StoreTransactionRequest extends BaseFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'organization_id' => [
                'nullable',
                'integer',
                Rule::in($this->availableOrganizationIds()),
            ],
        ];
    }

    /**
     * @return array
     */
    protected function availableOrganizationIds(): array
    {
        if (!$this->input('organization_id')) {
            return [];
        }

        return OrganizationQuery::whereHasPermissions(
            Organization::query(),
            $this->auth_address(),
            Permission::SCAN_VOUCHERS,
        )->pluck('id')->toArray();
    }
}
