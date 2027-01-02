<?php

namespace App\Rules\FundRequests;

use App\Helpers\Arr;
use App\Helpers\RecordDate;
use App\Helpers\Validation;
use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Models\FundCriterion;
use App\Models\RecordType;
use App\Rules\BaseRule;
use App\Rules\FundRequests\RecordTypes\BaseRecordTypeRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeBoolRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeCompletedYearsRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeDateRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeEmailRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeIbanRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeNumericRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeSelectNumberRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeSelectRule;
use App\Rules\FundRequests\RecordTypes\RecordTypeStringRule;
use App\Rules\FundRequests\Sponsor\RecordTypes\SponsorBaseRecordTypeRule;
use App\Rules\FundRequests\Sponsor\RecordTypes\SponsorRecordTypeDateRule;
use App\Rules\FundRequests\Sponsor\RecordTypes\SponsorRecordTypeNumericRule;
use App\Rules\FundRequests\Sponsor\RecordTypes\SponsorRecordTypeStringRule;
use App\Rules\ProfileRecordValueRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;

abstract class BaseFundRequestRule extends BaseRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param BaseFormRequest|null $request
     */
    public function __construct(
        protected ?Fund $fund,
        protected ?BaseFormRequest $request = null,
    ) {
    }

    /**
     * @param FundCriterion $criterion
     * @param ?string $label
     * @param CarbonImmutable|null $referenceDate
     * @return BaseRecordTypeRule|null
     */
    public static function recordTypeRuleFor(
        FundCriterion $criterion,
        ?string $label = null,
        ?CarbonImmutable $referenceDate = null,
    ): ?BaseRecordTypeRule {
        $recordType = $criterion->record_type;

        return match ($recordType->type) {
            $recordType::TYPE_STRING => new RecordTypeStringRule($criterion, $label),
            $recordType::TYPE_NUMBER => new RecordTypeNumericRule($criterion, $label),
            $recordType::TYPE_SELECT => new RecordTypeSelectRule($criterion, $label),
            $recordType::TYPE_SELECT_NUMBER => new RecordTypeSelectNumberRule($criterion, $label),
            $recordType::TYPE_EMAIL => new RecordTypeEmailRule($criterion, $label),
            $recordType::TYPE_IBAN => new RecordTypeIbanRule($criterion, $label),
            $recordType::TYPE_BOOL => new RecordTypeBoolRule($criterion, $label),
            $recordType::TYPE_DATE => $criterion->compare_as_completed_years
                ? new RecordTypeCompletedYearsRule(
                    $criterion,
                    $referenceDate ?? $criterion->fund->effectiveReferenceDate(),
                    $label,
                )
                : new RecordTypeDateRule($criterion, $label),
            default => null,
        };
    }

    /**
     * @param FundCriterion $criterion
     * @param mixed $value
     * @param string|null $label
     * @param CarbonImmutable|null $referenceDate
     * @return Validator
     */
    public static function validateRecordValue(
        FundCriterion $criterion,
        mixed $value,
        ?string $label = null,
        ?CarbonImmutable $referenceDate = null,
    ): Validator {
        $rule = self::recordTypeRuleFor($criterion, $label, $referenceDate);

        if ($rule instanceof RecordTypeCompletedYearsRule || $rule instanceof RecordTypeDateRule) {
            return Validation::check($value, [$criterion->optional ? 'nullable' : 'required', $rule], $label);
        }

        if ($rule) {
            return Validation::check($value, $rule);
        }

        return Validation::check('', ['required', Rule::in([])]);
    }

    /**
     * @param RecordType $recordType
     * @param mixed $value
     * @param string|null $label
     * @return Validator
     */
    public static function validateSponsorRecordValueByType(RecordType $recordType, mixed $value, ?string $label = null): Validator
    {
        $rule = self::sponsorRecordTypeRule($recordType, $label);

        if ($rule) {
            return Validation::check($value, $rule);
        }

        return Validation::check('', ['required', Rule::in([])]);
    }

    /**
     * @param RecordType $recordType
     * @param ?string $label
     * @return SponsorBaseRecordTypeRule|null
     */
    public static function sponsorRecordTypeRule(RecordType $recordType, string $label = null): ?SponsorBaseRecordTypeRule
    {
        return match ($recordType->type) {
            $recordType::TYPE_STRING => new SponsorRecordTypeStringRule($recordType, $label),
            $recordType::TYPE_DATE => new SponsorRecordTypeDateRule($recordType, $label),
            $recordType::TYPE_NUMBER => new SponsorRecordTypeNumericRule($recordType, $label),
            default => null,
        };
    }

    /**
     * @param RecordType $type
     * @param mixed $value
     * @return bool
     */
    protected function passesProfileRules(RecordType $type, mixed $value): bool
    {
        if ($type->isTypeDate() && filled($value)) {
            $value = RecordDate::parse($value)?->format('Y-m-d') ?? $value;
        }

        $validator = Validation::check($value, [new ProfileRecordValueRule($type)]);

        return $validator->passes() || $this->reject($validator->errors()->first('value'));
    }

    /**
     * @param string $attribute
     * @param array $records
     * @return FundCriterion|null
     */
    protected function findCriterion(string $attribute, array $records): ?FundCriterion
    {
        if (!str_starts_with($attribute, 'records.')) {
            throw new LogicException("Invalid attribute path in BaseFundRequestRule::findCriterion: '$attribute'");
        }

        $index = explode('.', $attribute)[1] ?? null;
        $record = Arr::get($records, $index);

        return $this->fund->criteria->firstWhere('id', $record['fund_criterion_id'] ?? null);
    }

    /**
     * @param array $records
     * @return array
     */
    protected function mapRecordValues(array $records): array
    {
        $fundCriteriaById = $this->fund->criteria->pluck('record_type_key', 'id');

        $values = [];

        foreach ($records as $id => $value) {
            if ($key = $fundCriteriaById[$id] ?? null) {
                $values[$key] = $value;
            }
        }

        return $values;
    }
}
