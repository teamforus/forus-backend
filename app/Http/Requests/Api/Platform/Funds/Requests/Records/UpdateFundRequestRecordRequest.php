<?php

namespace App\Http\Requests\Api\Platform\Funds\Requests\Records;

use App\Http\Requests\BaseFormRequest;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Rules\FundRequests\Sponsor\FundRequestRecordValueSponsorRule;
use Illuminate\Support\Facades\Gate;

class UpdateFundRequestRecordRequest extends BaseFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return Gate::allows('updateAsValidator', [
            $this->getRouteModel('fund_request_record', FundRequestRecord::class),
            $this->getRouteModel('fund_request', FundRequest::class),
            $this->getRouteOrganization(),
        ]);
    }

    /**
     * Validate JSON numbers in the same format as numeric answers submitted by the dashboard.
     *
     * @return array
     */
    public function validationData(): array
    {
        $data = parent::validationData();
        $value = $data['value'] ?? null;

        if (is_int($value) || is_float($value)) {
            $record = $this->getRouteModel('fund_request_record', FundRequestRecord::class);

            if (!$record->isBsn() && $record->record_type?->isTypeNumeric()) {
                $data['value'] = (string) $value;
            }
        }

        return $data;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'value' => [
                'bail',
                'required',
                'string',
                new FundRequestRecordValueSponsorRule(
                    $this,
                    $this->getRouteModel('fund_request_record', FundRequestRecord::class),
                    $this->getRouteModel('fund_request', FundRequest::class),
                ),
            ],
        ];
    }
}
