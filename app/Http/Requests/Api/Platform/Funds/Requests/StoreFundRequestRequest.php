<?php

namespace App\Http\Requests\Api\Platform\Funds\Requests;

use App\Http\Requests\BaseFormRequest;
use App\Models\Fund;
use App\Models\FundCriterion;
use App\Models\FundRequest;
use App\Models\RecordType;
use App\Rules\FundRequests\FundRequestRecordRules;
use App\Services\FundRequest\HouseholdAnswers;
use App\Services\FundRequest\HouseholdFormDefinition;
use App\Services\IConnectApiService\IConnectPrefill;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreFundRequestRequest extends BaseFormRequest
{
    protected ?array $iConnectPrefill = null;
    protected bool $isValidationRequest = false;

    private ?HouseholdFormDefinition $householdFormDefinition = null;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        $fund = $this->getRouteModel('fund', Fund::class);

        return
            Gate::allows('check', $fund) &&
            Gate::allows('createAsRequester', [FundRequest::class, $fund]) &&
            $fund->state === Fund::STATE_ACTIVE &&
            !$fund->getResolvingError();
    }

    /**
     * @return array
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'physical_card_request_address.city' => trans('validation.attributes.city'),
            'physical_card_request_address.street' => trans('validation.attributes.street'),
            'physical_card_request_address.house_nr' => trans('validation.attributes.house_nr'),
            'physical_card_request_address.house_nr_addition' => trans('validation.attributes.house_nr_addition'),
            'physical_card_request_address.postal_code' => trans('validation.attributes.postal_code'),
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @throws ValidationException
     * @return array
     */
    public function rules(): array
    {
        $fund = $this->getRouteModel('fund', Fund::class);
        $usesHouseholdForm = $fund->usesHouseholdForm();

        return [
            ...$this->submittedRecordRules($fund, $usesHouseholdForm),
            ...$this->contactInformationRule($fund),
            ...($usesHouseholdForm ? [] : $this->physicalCardRequestRule($fund)),
        ];
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        $messages = [];
        $records = $this->input('records', []);

        foreach (is_array($records) ? $records : [] as $val) {
            $record_type_key = Arr::get($val, 'record_type_key', false);

            if ($record_type_key) {
                $prefix = (Str::endsWith($record_type_key, '_eligible') ? 'eligible_' : '');

                $messages['records.*.value.required'] = trans(
                    "validation.fund_request_request_{$prefix}field_incomplete",
                );
            }
        }

        return $messages;
    }

    /**
     * @throws ValidationException
     * @return HouseholdAnswers
     */
    public function householdAnswers(): HouseholdAnswers
    {
        return new HouseholdAnswers(
            $this->householdFormDefinition(),
            $this->validated('records'),
            $this->getRouteModel('fund', Fund::class)->effectiveReferenceDate(),
            $this->identity()->bsn,
        );
    }

    /**
     * @param Fund $fund
     * @return array|null
     */
    public function getIConnectPrefills(Fund $fund): ?array
    {
        if ($this->iConnectPrefill !== null) {
            return $this->iConnectPrefill;
        }

        if (Gate::allows('viewPersonBsnApiRecords', $fund)) {
            $this->iConnectPrefill = IConnectPrefill::getBsnApiPrefills($fund, $this->identity()->bsn, true);
        }

        return $this->iConnectPrefill;
    }

    /**
     * @param Fund $fund
     * @return array
     */
    protected function physicalCardRequestRule(Fund $fund): array
    {
        if (!$fund->fund_config->getApplicationPhysicalCardRequestType()) {
            return [];
        }

        if ($this->isValidationRequest && !$this->has('physical_card_request_address')) {
            return [];
        }

        return [
            'physical_card_request_address' => ['required', 'array'],
            'physical_card_request_address.city' => ['required', 'city_name'],
            'physical_card_request_address.street' => ['required', 'street_name'],
            'physical_card_request_address.house_nr' => ['required', 'house_number'],
            'physical_card_request_address.house_nr_addition' => ['nullable', 'house_addition'],
            'physical_card_request_address.postal_code' => ['required', 'postcode'],
        ];
    }

    /**
     * @param Fund $fund
     * @return array
     */
    protected function contactInformationRule(Fund $fund): array
    {
        $isEnabled = $fund->fund_config->contact_info_enabled;
        $isRequired = $fund->fund_config->contact_info_required;
        $emailIsKnown = !empty($this->identity()->email);

        return [
            'contact_information' => $isEnabled && !$emailIsKnown ? [
                !$this->isValidationRequest && $isRequired ? 'required' : 'nullable',
                'string',
                'min:5',
                'max:2000',
            ] : ['nullable', 'string'],
        ];
    }

    /**
     * @return void
     */
    protected function prepareForValidation(): void
    {
        $groups = $this->getRouteModel('fund', Fund::class)->criteria_groups->where('required', true);

        $this->merge(['criteria_groups' => $groups->pluck('id', 'id')->all()]);
    }

    /**
     * @param Fund $fund
     * @param bool $usesHouseholdForm
     * @throws ValidationException
     * @return array
     */
    private function submittedRecordRules(Fund $fund, bool $usesHouseholdForm): array
    {
        if ($this->isValidationRequest && !$this->has('records')) {
            return [];
        }

        $input = $this->input('records');
        $records = is_array($input) ? $input : [];
        $referenceDate = $fund->effectiveReferenceDate();

        return $usesHouseholdForm
            ? $this->householdRecordRules($fund, $records, $referenceDate)
            : $this->ordinaryRecordRules($fund, $records, $referenceDate);
    }

    /**
     * @param Fund $fund
     * @param array $records
     * @param CarbonImmutable $referenceDate
     * @throws ValidationException
     * @return array
     */
    private function householdRecordRules(Fund $fund, array $records, CarbonImmutable $referenceDate): array
    {
        $records = $this->prepareHouseholdRecords($this->householdFormDefinition(), $records);
        $this->merge(compact('records'));

        $rules = new FundRequestRecordRules($fund, $records, $referenceDate);

        return $rules->forSubmission($this, $this->isValidationRequest, household: true);
    }

    /**
     * @param Fund $fund
     * @param array $records
     * @param CarbonImmutable $referenceDate
     * @return array
     */
    private function ordinaryRecordRules(Fund $fund, array $records, CarbonImmutable $referenceDate): array
    {
        $fund->criteria->loadMissing('fund_criterion_rules');
        $prefills = $records ? $this->getIConnectPrefills($fund) : null;
        $prefillValues = $prefills ? Fund::preparePrefillRecords($prefills) : [];

        if ($prefillValues) {
            $records = $this->fillBlankPrefillAnswers($fund, $records, $prefillValues);
            $this->merge(compact('records'));
        }

        $rules = new FundRequestRecordRules($fund, $records, $referenceDate);

        return $rules->forSubmission(
            $this,
            $this->isValidationRequest,
            prefillValues: $prefillValues,
            prefillError: $prefills['error']['message'] ?? null,
        );
    }

    /**
     * @throws ValidationException
     * @return HouseholdFormDefinition
     */
    private function householdFormDefinition(): HouseholdFormDefinition
    {
        return $this->householdFormDefinition ??= HouseholdFormDefinition::forFund(
            $this->getRouteModel('fund', Fund::class),
        );
    }

    /**
     * @param HouseholdFormDefinition $household
     * @param array $records
     * @throws ValidationException
     * @return array
     */
    private function prepareHouseholdRecords(HouseholdFormDefinition $household, array $records): array
    {
        if (!array_is_list($records)) {
            throw ValidationException::withMessages(['records' => trans('validation.fund_request.extra_records')]);
        }

        $criteria = $household->criteria->keyBy('id');
        $seen = [];

        foreach ($records as $index => $record) {
            $id = $record['fund_criterion_id'] ?? null;
            $criterion = is_int($id) || is_string($id) ? $criteria->get($id) : null;

            if (!$criterion || isset($seen[$id])) {
                throw ValidationException::withMessages([
                    "records.$index.fund_criterion_id" => trans('validation.fund_request.extra_records'),
                ]);
            }

            $seen[$id] = true;

            if (!array_key_exists('value', $record)) {
                continue;
            }

            $value = $record['value'];

            if ($value !== null && !is_scalar($value)) {
                throw ValidationException::withMessages([
                    "records.$index.value" => trans('validation.string', ['attribute' => $criterion->record_type_key]),
                ]);
            }

            $type = $criterion->record_type;

            if ($criterion->record_type_key === HouseholdFormDefinition::CHILDREN_COUNT && blank($value)) {
                $records[$index]['value'] = '0';
            } elseif ((is_int($value) || is_float($value)) && $type->isTypeNumeric()) {
                $records[$index]['value'] = (string) $value;
            } elseif (
                $type->type === RecordType::TYPE_BOOL &&
                !in_array($criterion->record_type_key, $household->additionalQuestionKeys, true) &&
                (is_bool($value) || blank($value))
            ) {
                $records[$index]['value'] = $value === true
                    ? RecordType::TYPE_BOOL_OPTION_YES
                    : RecordType::TYPE_BOOL_OPTION_NO;
            } elseif (blank($value)) {
                $records[$index]['value'] = null;
            }
        }

        return $records;
    }

    /**
     * @param Fund $fund
     * @param array $records
     * @param array $prefillValues
     * @return array
     */
    private function fillBlankPrefillAnswers(Fund $fund, array $records, array $prefillValues): array
    {
        $criteria = $fund->criteria->where('fill_type', FundCriterion::FILL_TYPE_PREFILL)->keyBy('id');

        foreach ($records as $index => $record) {
            $id = $record['fund_criterion_id'] ?? null;

            if (!is_numeric($id) || !array_key_exists('value', $record)) {
                continue;
            }

            $criterion = $criteria->get($id);

            if (!$criterion || !in_array($record['value'], [null, ''], true)) {
                continue;
            }

            $key = $criterion->record_type_key;

            if (blank($prefillValues[$key] ?? null)) {
                continue;
            }

            if ($criterion->optional && filled($fund->getTrustedRecordOfType($this->identity(), $key)?->value)) {
                continue;
            }

            $records[$index]['value'] = $prefillValues[$key];
        }

        return $records;
    }
}
