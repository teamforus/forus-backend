<?php

namespace App\Rules\FundRequests\FundRequestRecords;

use App\Helpers\Validation;
use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Models\FundCriterion;
use App\Models\RecordType;
use App\Rules\FundRequests\BaseFundRequestRule;
use App\Services\FileService\Models\File;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

class FundRequestRecordFilesRule extends BaseFundRequestRule
{
    /**
     * Create a new rule instance.
     *
     * @param Fund|null $fund
     * @param BaseFormRequest|null $request
     * @param array $submittedRecords
     * @param array $submittedRawRecords
     * @param bool $household
     */
    public function __construct(
        protected ?Fund $fund,
        protected ?BaseFormRequest $request,
        protected array $submittedRecords,
        protected array $submittedRawRecords,
        private readonly bool $household = false,
    ) {
        parent::__construct($fund, $request);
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
        $criterion = $this->findCriterion($attribute, $this->submittedRawRecords);
        $label = trans('validation.attributes.file');

        if (!$criterion) {
            return $this->reject(__('validation.in', [$attribute => $label]));
        }

        $answer = $this->submittedRecords[$criterion->id] ?? null;

        if (!$this->household && $criterion->show_attachment) {
            $answer = $this->mapRecordValues($this->submittedRecords)[$criterion->record_type_key] ?? null;
        }

        $required = self::requiresAttachment($criterion, $answer, $this->household);

        if (
            !$criterion->show_attachment ||
            ($this->household && !$required && self::isCheckbox($criterion, household: true))
        ) {
            return empty($value) || $this->reject(__('validation.in', [$attribute => $label]));
        }

        // value is an array
        if (!is_array($value)) {
            return $this->reject(__('validation.array', [$attribute => $label]));
        }

        $validator = Validation::check($value, $required ? 'required|array|min:1' : 'nullable|array', $label);

        // files must be an array (if criterion not optional - not empty array)
        if ($validator->fails()) {
            return $this->reject($validator->errors()->first('value'));
        }

        // validate each file
        foreach ($value as $index => $file) {
            $validation = Validation::check($file, [
                $required ? 'required' : 'nullable',
                Rule::exists('files', 'uid')->where(function (Builder|File $builder) {
                    $builder->where('identity_address', $this->request->auth_address());
                    $builder->where('type', 'fund_request_record_proof');
                    $builder->whereNull('fileable_type');
                    $builder->whereNull('fileable_id');
                }),
            ], $attribute . '.' . $index);

            if ($validation->fails()) {
                return $this->reject($validation->errors()->first($attribute . '.' . $index));
            }
        }

        return true;
    }

    /**
     * @param FundCriterion $criterion
     * @param mixed $value
     * @param bool $household
     * @return bool
     */
    public static function requiresAttachment(FundCriterion $criterion, mixed $value, bool $household): bool
    {
        return $criterion->show_attachment && (!$criterion->optional || (
            self::isCheckbox($criterion, $household) && filled($value) &&
            $value === ($household ? $criterion->value : RecordType::TYPE_BOOL_OPTION_YES)
        ));
    }

    /**
     * @param FundCriterion $criterion
     * @param bool $household
     * @return bool
     */
    private static function isCheckbox(FundCriterion $criterion, bool $household): bool
    {
        $type = $criterion->record_type;

        if ($household && $type->type === RecordType::TYPE_STRING && $criterion->operator === '=') {
            return true;
        }

        return $type->type === RecordType::TYPE_BOOL && $type->control_type === RecordType::CONTROL_TYPE_CHECKBOX;
    }
}
