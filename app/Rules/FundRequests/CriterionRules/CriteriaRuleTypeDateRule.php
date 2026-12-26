<?php

namespace App\Rules\FundRequests\CriterionRules;

use App\Helpers\RecordDate;
use Illuminate\Validation\Rule;

class CriteriaRuleTypeDateRule extends BaseCriteriaRuleTypeRule
{
    /**
     * @return array
     */
    public function rules(): array
    {
        $cutoff = RecordDate::parse($this->rule->value)?->format($this->dateFormat);

        if ($cutoff === null) {
            return [Rule::in([])];
        }

        return [
            'date',
            "date_format:$this->dateFormat",
            match ($this->rule->operator) {
                '=' => "date_equals:$cutoff",
                '!=' => Rule::notIn([$cutoff]),
                '>' => "after:$cutoff",
                '<' => "before:$cutoff",
                '>=' => "after_or_equal:$cutoff",
                '<=' => "before_or_equal:$cutoff",
                default => Rule::in([]),
            },
        ];
    }
}
