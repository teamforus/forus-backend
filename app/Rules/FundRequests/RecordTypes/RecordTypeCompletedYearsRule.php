<?php

namespace App\Rules\FundRequests\RecordTypes;

use App\Helpers\RecordDate;
use App\Helpers\Validation;
use App\Models\FundCriterion;
use Carbon\CarbonImmutable;

class RecordTypeCompletedYearsRule extends RecordTypeNumericRule
{
    /**
     * @param FundCriterion $criterion
     * @param CarbonImmutable $referenceDate
     * @param string|null $label
     */
    public function __construct(FundCriterion $criterion, private readonly CarbonImmutable $referenceDate, ?string $label = null)
    {
        parent::__construct($criterion, $label);
    }

    /**
     * @param string $attribute
     * @param mixed $value
     * @return bool
     */
    public function passes($attribute, mixed $value): bool
    {
        $label = $this->attributeLabel();

        if ($value === null || $value === '') {
            return $this->criterion->optional || $this->reject(__('validation.required', ['attribute' => $label]));
        }

        $years = RecordDate::completedYearsAt($value, $this->referenceDate);

        if ($years === null) {
            return $this->reject(__('validation.date', ['attribute' => $label]));
        }

        $validator = Validation::check($years, $this->rules(), $label);

        return $validator->passes() || $this->reject($validator->errors()->first('value'));
    }
}
