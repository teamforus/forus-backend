<?php

namespace App\Rules\FundRequests\Sponsor;

use App\Http\Requests\BaseFormRequest;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\RecordType;
use App\Rules\BsnRule;
use App\Rules\FundRequests\BaseFundRequestRule;

class FundRequestRecordValueSponsorRule extends BaseFundRequestRule
{
    /**
     * @param BaseFormRequest|null $request
     * @param FundRequestRecord $record
     * @param FundRequest $fund_request
     */
    public function __construct(
        protected ?BaseFormRequest $request,
        protected FundRequestRecord $record,
        protected FundRequest $fund_request,
    ) {
        parent::__construct($fund_request->fund, $request);
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, mixed $value): bool
    {
        $criterion = $this->record->fund_criterion;
        $household = $this->fund_request->is_household;

        if (!$household && $this->record->isBsn()) {
            $rule = new BsnRule(exactlyNineDigits: RecordType::isHouseholdBsnKey($this->record->record_type_key));

            if (!$rule->passes($attribute, $value)) {
                return $this->reject($rule->message());
            }
        }

        if ($criterion) {
            $values = $this->fund_request->records->pluck('value', 'record_type_key')->all();

            if (!$household) {
                $keys = $criterion->fund_criterion_rules->pluck('record_type_key')->all();
                $values = array_merge($this->fund->getTrustedRecordOfTypes($this->request->identity(), $keys), $values);
            }

            $referenceDate = $this->fund->effectiveReferenceDate();
            $validator = static::validateRecordValue($criterion, $value, referenceDate: $referenceDate);

            if (!$criterion->isExcludedByRules($values, referenceDate: $referenceDate) && !$validator->passes()) {
                return $this->reject($validator->errors()->first('value'));
            }

            $type = $criterion->record_type;
        } elseif ($this->record->source === $this->record::SOURCE_BRP) {
            $type = $this->record->record_type;
            $validator = static::validateSponsorRecordValueByType($type, $value);

            if (!$validator->passes()) {
                return $this->reject($validator->errors()->first('value'));
            }
        } else {
            return $this->reject(trans('validation.fund_request.record_edit_forbidden'));
        }

        if ($household || $type->validation_key) {
            return $this->passesProfileRules($type, $value);
        }

        return true;
    }
}
