<?php

namespace App\Http\Resources\Validator;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\BaseJsonResource;
use App\Http\Resources\EmployeeResource;
use App\Http\Resources\FileResource;
use App\Http\Resources\FundAmountPresetResource;
use App\Http\Resources\FundCriterionResource;
use App\Http\Resources\FundFormulaProductResource;
use App\Http\Resources\FundFormulaResource;
use App\Http\Resources\FundRequestClarificationResource;
use App\Http\Resources\FundRequestMissedRecordResource;
use App\Http\Resources\TagResource;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\Organization;
use App\Models\Permission;
use App\Scopes\Builders\EmployeeQuery;
use App\Scopes\Builders\FundRequestQuery;
use App\Services\EventLogService\Models\EventLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * @property FundRequest $resource
 */
class ValidatorFundRequestResource extends BaseJsonResource
{
    /**
     * @var string[]
     */
    public const array LOAD = [
        'records.fund_request',
        'records.logs',
        'records.record_type.translations',
        'records.record_type.record_type_options.translations',
        'identity.primary_email',
        'fund.fund_config',
        'missed_records',
    ];

    public const array LOAD_NESTED = [
        'records.files' => FileResource::class,
        'records.fund_request_clarifications' => FundRequestClarificationResource::class,
        'employee' => EmployeeResource::class,
        'fund.tags' => TagResource::class,
        'fund.criteria' => FundCriterionResource::class,
        'fund.amount_presets' => FundAmountPresetResource::class,
        'fund.fund_formulas' => FundFormulaResource::class,
        'fund.fund_formula_products' => FundFormulaProductResource::class,
    ];
    protected ?Employee $viewer = null;
    protected bool $detail = false;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $fundRequest = $this->resource;
        $baseFormRequest = BaseFormRequest::createFrom($request);

        /** @var Organization $organization */
        $organization = $baseFormRequest->route('organization') or abort(403);
        $allowedEmployees = $this->getAllowedRequestEmployeesQuery($baseFormRequest, $organization)->get();
        $employee = $this->viewer ?? $baseFormRequest->employee($organization) or abort(403);
        $bsnEnabled = $organization->bsn_enabled;

        $visibleRecords = $bsnEnabled && $fundRequest->isAssignedOrAssignableTo($employee->id)
            ? $fundRequest->records
            : $fundRequest->records->reject->isBsn()->values();

        $household = [];

        if ($fundRequest->is_household) {
            $visibleRecords = $visibleRecords->where('source', '!=', FundRequestRecord::SOURCE_SPONSOR)->values();
            $household['is_household'] = true;

            if (
                $this->detail && $fundRequest->isApproved() && $fundRequest->employee_id === $employee->id &&
                $organization->identityCan($baseFormRequest->identity(), Permission::VALIDATE_RECORDS)
            ) {
                $household['household_outcomes'] = ValidatorHouseholdResource::history($fundRequest);
            }
        }

        return [
            ...$household,
            ...$fundRequest->only([
                'id', 'state', 'fund_id', 'note', 'lead_time_days', 'lead_time_locale',
                'contact_information', 'state_locale', 'employee_id', 'identity_id',
                'missing_records_approved', 'expired',
            ]),
            'bsn' => $bsnEnabled ? $fundRequest->identity->bsn : null,
            'fund' => $this->fundDetails($fundRequest->fund),
            'email' => $fundRequest->identity->email,
            'records' => $visibleRecords
                ->map(fn (FundRequestRecord $record) => static::recordToArray($record, $employee, $bsnEnabled))
                ->toArray(),
            'record_groups' => $fundRequest->fund->getRecordGroups($visibleRecords),
            'missed_records' => FundRequestMissedRecordResource::collection($fundRequest->missed_records),
            'replaced' => $this->isReplaced($fundRequest),
            'employee' => new EmployeeResource($fundRequest->employee),
            'allowed_employees' => $allowedEmployees->map(fn (Employee $employee) => [
                ...$employee->only([
                    'id', 'organization_id', 'identity_address',
                ]),
                'email' => $employee->identity?->email,
            ])->toArray(),
            ...$this->makeTimestamps($fundRequest->only([
                'created_at', 'updated_at', 'resolved_at', 'expire_at',
            ])),
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @param FundRequestRecord $record
     * @param Employee $employee
     * @param bool $bsnEnabled
     * @return array
     */
    public static function recordToArray(
        FundRequestRecord $record,
        Employee $employee,
        bool $bsnEnabled,
    ): array {
        $visible = $record->fund_request->isAssignedOrAssignableTo($employee->id);
        $hiddenBsn = $record->isBsn() && (!$bsnEnabled || !$visible);

        $baseFields = array_merge($record->only([
            'id', 'record_type_key', 'fund_request_id', 'fund_criterion_id', 'source',
        ]), [
            'value' => $visible && !$hiddenBsn ? $record->value : null,
        ]);

        $relations = [
            'files' => $hiddenBsn ? [] : FileResource::collection($record->files),
            'history' => $visible && !$hiddenBsn ? self::getHistory($record)->values() : [],
            'clarifications' => $hiddenBsn ? [] : FundRequestClarificationResource::collection(
                $record->fund_request_clarifications,
            ),
        ];

        return array_merge($baseFields, $relations, [
            'record_type' => [
                ...$record->record_type->only(['name', 'key', 'type']),
                'options' => $record->record_type->getOptions(),
            ],

        ], static::staticTimestamps($record, 'created_at', 'updated_at'));
    }

    /**
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @return Builder|Relation
     */
    protected function getAllowedRequestEmployeesQuery(
        BaseFormRequest $request,
        Organization $organization,
    ): Relation|Builder {
        $employeesQuery = $organization->employees()->with('identity');

        $isManagerQuery = $organization
            ->employeesWithPermissionsQuery(Permission::MANAGE_VALIDATORS)
            ->where('identity_address', $request->auth_address())
            ->exists();

        if (!$isManagerQuery) {
            $employeesQuery->where('identity_address', $request->auth_address());
        }

        return EmployeeQuery::whereHasPermissionFilter($employeesQuery, [
            Permission::VALIDATE_RECORDS,
        ]);
    }

    /**
     * @param Fund $fund
     * @return array
     */
    protected function fundDetails(Fund $fund): array
    {
        return [
            ...$fund->only([
                'id', 'name', 'description', 'organization_id', 'state', 'type',
            ]),
            ...$fund->fund_config->only([
                'allow_custom_amounts', 'allow_preset_amounts',
                'allow_custom_amounts_validator', 'allow_preset_amounts_validator',
                'custom_amount_min', 'custom_amount_max',
                'allow_fund_request_profile_copy',
            ]),
            'tags' => TagResource::collection($fund->tags),
            'criteria' => FundCriterionResource::collection($fund->criteria),
            'amount_presets' => FundAmountPresetResource::collection(
                $fund->fund_config?->allow_preset_amounts_validator ? $fund->amount_presets : [],
            ),
            'formulas' => FundFormulaResource::collection($fund->fund_formulas),
            'formula_products' => FundFormulaProductResource::collection($fund->fund_formula_products),
        ];
    }

    /**
     * @param FundRequest $request
     * @return bool
     */
    protected function isReplaced(FundRequest $request): bool
    {
        return $request->isDisregarded() && FundRequestQuery::wherePendingOrApprovedAndVoucherIsActive(
            $request->fund->fund_requests()->where('id', '!=', $request->id),
            $request->identity_id,
        )->exists();
    }

    /**
     * @param FundRequestRecord $record
     * @return \Illuminate\Support\Collection
     */
    private static function getHistory(FundRequestRecord $record): Collection
    {
        return $record->historyLogs()->map(static function (EventLog $eventLog) {
            $data = $eventLog->data;
            $encrypted = $data['fund_request_record_encrypted_change'] ?? null;

            return [
                'id' => $eventLog->id,
                ...($encrypted ? Crypt::decrypt($encrypted) : [
                    'new_value' => $data['fund_request_record_value'] ?? '',
                    'old_value' => $data['fund_request_record_previous_value'] ?? '',
                ]),
                'employee_email' => $data['employee_email'] ?? '',
                ...self::makeTimestampsStatic($eventLog->only([
                    'created_at',
                ])),
            ];
        });
    }
}
