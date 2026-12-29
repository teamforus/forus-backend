<?php

namespace App\Services\MeAppApiService\Http\Requests\Provider\Transactions;

use App\Http\Requests\Api\Platform\Provider\Transactions\IndexTransactionsRequest as LegacyIndexTransactionsRequest;
use App\Scopes\Builders\OrganizationQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

class IndexTransactionsRequest extends LegacyIndexTransactionsRequest
{
    /**
     * @return array
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'organization_id' => [
                'required', 'integer',
                Rule::exists('organizations', 'id')->where(function (Builder $query) {
                    $query->whereIn('id', OrganizationQuery::queryForVoucherScanning($this->auth_address() ?? '')
                        ->select('id'));
                }),
            ],
        ];
    }
}
