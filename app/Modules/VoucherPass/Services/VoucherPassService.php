<?php

namespace App\Modules\VoucherPass\Services;

use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundRequestMember;
use App\Models\Organization;
use App\Modules\RequesterImport\Models\RequesterImportRow;
use App\Modules\VoucherPass\Data\VoucherPassChange;
use App\Modules\VoucherPass\Data\VoucherPassData;
use App\Modules\VoucherPass\Data\VoucherPassPreview;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Models\VoucherPassType;
use App\Modules\VoucherPass\Rules\VoucherPassRowsRule;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Random\RandomException;
use RuntimeException;
use Throwable;

class VoucherPassService
{
    public const int BATCH_SIZE = 100;

    /**
     * @param Organization $organization
     * @param array $rows Validated batch rows.
     * @throws ValidationException
     * @return array<int, VoucherPassPreview>
     */
    public function previewBatch(Organization $organization, array $rows): array
    {
        $results = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            try {
                $row = VoucherPassRowsRule::normalize($row);
                $pass = $this->findByExternalId($organization, $row['external_id']);
                $data = $this->prepareRow($organization, $row, $pass);
                $changes = $this->calculateChanges($this->rowValues($pass), $data->values);

                $results[] = new VoucherPassPreview(
                    index: $index,
                    id: $pass?->id,
                    code: $pass?->code,
                    action: $pass === null ? 'create' : ($changes === [] ? 'unchanged' : 'update'),
                    changes: $changes,
                );
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $errors['rows.' . $index . '.' . $field] = $messages;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $results;
    }

    /**
     * @param Organization $organization
     * @param array $rows Validated batch rows.
     * @param Employee|null $employee
     * @return array
     */
    public function importBatch(Organization $organization, array $rows, ?Employee $employee): array
    {
        abort_unless($employee === null || $employee->organization_id === $organization->id, 403);

        $results = [];

        foreach ($rows as $index => $row) {
            try {
                $result = $this->writeRow($organization, $row, $employee);
                $pass = $result['pass'];

                $results[] = [
                    'index' => $index,
                    'id' => $pass->id,
                    'code' => $pass->code,
                    'status' => $result['status'],
                    'changes' => $result['changes'],
                ];
            } catch (ValidationException $exception) {
                $results[] = [
                    'index' => $index,
                    'status' => 'failed',
                    'code' => 'validation_failed',
                    'message' => trans('validation.header'),
                    'errors' => $exception->errors(),
                ];
            } catch (Throwable $exception) {
                $conflict = $exception instanceof UniqueConstraintViolationException;

                $results[] = [
                    'index' => $index,
                    'status' => 'failed',
                    'code' => $conflict ? 'identifier_conflict' : 'import_failed',
                    'message' => trans($conflict ?
                        'voucher_pass::validation.identifier_conflict' : 'voucher_pass::validation.import_failed'),
                    'errors' => [],
                    'diagnostic_id' => $this->logFailure(
                        $exception,
                        $organization,
                        $employee,
                        'import',
                        rowIndex: $index,
                    ),
                ];
            }
        }

        return $results;
    }

    /**
     * A shared pass covers all linked funds, even those that do not issue a pass automatically.
     *
     * @param Organization $organization
     * @param bool $lock
     * @return array<int, array{name: string, funds: list<int>, triggers: list<int>}>
     */
    public function allocationTypes(Organization $organization, bool $lock = false): array
    {
        $query = $organization->voucher_pass_types()->toBase()
            ->join('voucher_pass_type_funds as links', 'voucher_pass_types.id', '=', 'links.voucher_pass_type_id')
            ->orderBy('voucher_pass_type_id')
            ->orderBy('fund_id');

        $links = ($lock ? $query->sharedLock() : $query)->get([
            'voucher_pass_type_id', 'voucher_pass_types.name', 'fund_id', 'auto_allocate',
        ]);

        $types = [];

        foreach ($links as $link) {
            $id = $link->voucher_pass_type_id;
            $types[$id] ??= ['name' => $link->name, 'funds' => [], 'triggers' => []];
            $types[$id]['funds'][] = $link->fund_id;

            if ($link->auto_allocate) {
                $types[$id]['triggers'][] = $link->fund_id;
            }
        }

        return $types;
    }

    /**
     * @param array<int, array{name: string, funds: list<int>, triggers: list<int>}> $types
     * @param int[] $fundIds
     * @return array<int, array{name: string, funds: list<int>, triggers: list<int>}>
     */
    public function matchingTypes(array $types, array $fundIds): array
    {
        return array_filter($types, fn (array $type) => array_intersect($type['triggers'], $fundIds) !== []);
    }

    /**
     * The caller must resolve the identities and pass type and start the transaction before creating the pass.
     *
     * @param Organization $organization
     * @param array{
     *     owner_identity_id: int, target_identity_id: int, voucher_pass_type_id: int|null,
     *     state: string, print_label: string, print_requested: bool, employee_id: int|null, external_id?: string|null
     * } $attributes
     * @param FundRequestMember|null $member
     * @throws RandomException
     * @throws RuntimeException
     * @return VoucherPass
     */
    public function create(
        Organization $organization,
        array $attributes,
        ?FundRequestMember $member = null,
    ): VoucherPass {
        $pass = new VoucherPass([
            ...$attributes,
            'organization_id' => $organization->id,
            'code' => VoucherPass::generateCode(),
        ]);

        if ($member) {
            $pass->fund_request_member()->associate($member);
        }

        if (!$pass->save()) {
            throw new RuntimeException('Could not create the voucher pass.');
        }

        return $pass;
    }

    /**
     * @param Organization $organization
     * @param VoucherPass $pass
     * @param array $row
     * @param Employee|null $employee
     * @throws Throwable
     * @return VoucherPass
     */
    public function update(
        Organization $organization,
        VoucherPass $pass,
        array $row,
        ?Employee $employee,
    ): VoucherPass {
        abort_unless($pass->organization_id === $organization->id, 403);
        abort_unless($employee === null || $employee->organization_id === $organization->id, 403);

        try {
            return $this->writeRow($organization, $row, $employee, $pass->id)['pass'];
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'external_id' => trans('voucher_pass::validation.uid_in_use'),
            ]);
        }
    }

    /**
     * @param Throwable $exception
     * @param Organization $organization
     * @param Employee|null $employee
     * @param string $operation
     * @param int|null $passId
     * @param int|null $rowIndex
     * @return string
     */
    public function logFailure(
        Throwable $exception,
        Organization $organization,
        ?Employee $employee,
        string $operation,
        ?int $passId = null,
        ?int $rowIndex = null,
    ): string {
        $diagnosticId = Str::uuid()->toString();

        try {
            Log::channel('voucher_passes')->log(
                $exception instanceof UniqueConstraintViolationException ? 'warning' : 'error',
                'Voucher pass operation failed.',
                [
                    'diagnostic_id' => $diagnosticId,
                    'operation' => $operation,
                    'organization_id' => $organization->id,
                    'employee_id' => $employee?->id,
                    'pass_id' => $passId,
                    'row_index' => $rowIndex,
                    'exception_class' => $exception::class,
                    'exception_file' => $exception->getFile(),
                    'exception_line' => $exception->getLine(),
                ],
            );
        } catch (Throwable) {
            // Logging failures must not replace the original response.
        }

        return $diagnosticId;
    }

    /**
     * @param Organization $organization
     * @param array $row
     * @param Employee|null $employee
     * @param int|null $passId
     * @throws Throwable
     * @return array{pass: VoucherPass, status: string, changes: array<int, VoucherPassChange>}
     */
    private function writeRow(
        Organization $organization,
        array $row,
        ?Employee $employee,
        ?int $passId = null,
    ): array {
        return DB::transaction(function () use ($organization, $row, $employee, $passId): array {
            $row = VoucherPassRowsRule::normalize($row);

            $pass = $passId !== null ?
                $organization->voucher_passes()->lockForUpdate()->findOrFail($passId) :
                $this->findByExternalId($organization, $row['external_id'], lock: true);

            $data = $this->prepareRow($organization, $row, $pass, lock: true, dashboardEdit: $passId !== null);
            $before = $this->rowValues($pass);
            $changes = $this->calculateChanges($before, $data->values);
            $created = $pass === null;

            if (!$created && $changes === []) {
                return ['pass' => $pass, 'status' => 'unchanged', 'changes' => []];
            }

            $attributes = [
                'external_id' => $data->values['external_id'],
                'owner_identity_id' => $data->ownerIdentityId,
                'target_identity_id' => $data->targetIdentityId,
                'voucher_pass_type_id' => $data->typeId,
                'print_label' => $data->values['print_label'],
                'state' => $data->values['state'],
                'print_requested' => $data->values['print_requested'],
                'employee_id' => $employee?->id,
            ];

            if ($created) {
                $pass = $this->create($organization, $attributes);
            } else {
                $pass->fill($attributes);
                $pass->updated_at = $pass->freshTimestamp();

                try {
                    $pass->save();
                } catch (UniqueConstraintViolationException $exception) {
                    if (!str_ends_with($exception->errorInfo[2] ?? '', "voucher_passes_member_type_unique'")) {
                        throw $exception;
                    }

                    throw ValidationException::withMessages([
                        'type_name' => trans('voucher_pass::validation.member_type_in_use'),
                    ]);
                }
            }

            $pass->explicit_funds()->sync($data->values['fund_ids']);
            $pass->refresh();

            return [
                'pass' => $pass,
                'status' => $created ? 'created' : 'updated',
                'changes' => $this->calculateChanges($before, $this->rowValues($pass)),
            ];
        });
    }

    /**
     * @param Organization $organization
     * @param string|null $externalId
     * @param bool $lock
     * @return VoucherPass|null
     */
    private function findByExternalId(
        Organization $organization,
        ?string $externalId,
        bool $lock = false,
    ): ?VoucherPass {
        if ($externalId === null) {
            return null;
        }

        $query = $organization->voucher_passes()->where('external_id', $externalId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param Organization $organization
     * @param array<string, string> $bsns
     * @param bool $lock
     * @return Collection<array-key, RequesterImportRow>
     */
    private function importsByBsn(Organization $organization, array $bsns, bool $lock): Collection
    {
        if (!$bsns) {
            return new Collection();
        }

        $query = RequesterImportRow::query()->where('organization_id', $organization->id)
            ->whereIn('bsn', $bsns)->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->with(['profile' => function (BelongsTo $query) use ($lock) {
            if ($lock) {
                $query->orderBy('id')->lockForUpdate();
            }
        }])->get()->keyBy('bsn');
    }

    /**
     * @param Organization $organization
     * @param array $row
     * @param VoucherPass|null $pass
     * @param bool $lock
     * @param bool $dashboardEdit
     * @throws ValidationException
     * @return VoucherPassData
     */
    private function prepareRow(
        Organization $organization,
        array $row,
        ?VoucherPass $pass,
        bool $lock = false,
        bool $dashboardEdit = false,
    ): VoucherPassData {
        $row = VoucherPassRowsRule::normalize($row);
        Validator::make($row, VoucherPassRowsRule::rules())->validate();

        $submittedFundIds = array_map('intval', $row['fund_ids']);

        $row['fund_ids'] = array_values(array_unique($submittedFundIds));
        $row['print_requested'] = (bool) $row['print_requested'];

        sort($row['fund_ids'], SORT_NUMERIC);

        $errors = [];
        $bsns = ['owner_bsn' => $row['owner_bsn'], 'target_bsn' => $row['target_bsn']];

        if ($dashboardEdit && $pass) {
            $pass->loadMissing('owner_identity.record_bsn', 'target_identity.record_bsn');
            $bsns = [];

            if ($row['owner_bsn'] !== $pass->owner_identity->bsn) {
                $errors['owner_bsn'][] = trans('voucher_pass::validation.owner_immutable');
            }

            if ($row['target_bsn'] !== $pass->target_identity->bsn) {
                if ($pass->canChangeRecipient()) {
                    $bsns['target_bsn'] = $row['target_bsn'];
                } else {
                    $errors['target_bsn'][] = trans('voucher_pass::validation.target_immutable');
                }
            }
        }

        $imports = $this->importsByBsn($organization, $bsns, $lock);
        $identityIds = [];

        foreach ($bsns as $field => $bsn) {
            $profile = $imports->get($bsn)?->profile;

            if ($profile?->organization_id !== $organization->id) {
                $errors[$field][] = trans('voucher_pass::validation.import_identity_required');
            } else {
                $identityIds[$field] = $profile->identity_id;
            }
        }

        $typeQuery = $organization->voucher_pass_types()->where('name', $row['type_name']);
        $fundsQuery = $organization->funds()->whereKey($row['fund_ids'])->orderBy('id');

        if ($lock) {
            $typeQuery->lockForUpdate();
            $fundsQuery->lockForUpdate();
        }

        /** @var VoucherPassType|null $type */
        $type = $row['type_name'] === null ? null : $typeQuery
            ->with(['funds' => function (BelongsToMany $query) use ($lock) {
                if ($lock) {
                    $query->orderBy('funds.id')->lockForUpdate();
                }
            }])
            ->first();

        $funds = $fundsQuery->get();

        if ($row['type_name'] !== null && !$type) {
            $errors['type_name'][] = trans('voucher_pass::validation.type_unknown', ['name' => $row['type_name']]);
        } elseif ($type && ($type->funds->isEmpty() || $type->funds->contains(fn (Fund $fund) =>
            $fund->organization_id !== $organization->id))) {
            $errors['type_name'][] = trans('voucher_pass::validation.type_funds_invalid', ['name' => $type->name]);
        }

        foreach ($submittedFundIds as $index => $fundId) {
            if (!$funds->contains('id', $fundId)) {
                $errors['fund_ids.' . $index][] = trans('voucher_pass::validation.fund_unavailable');
            }
        }

        if ($row['type_name'] === null && $row['fund_ids'] === []) {
            $errors['fund_ids'][] = trans('voucher_pass::validation.fund_selection_required');
        }

        $ownerId = $identityIds['owner_bsn'] ?? $pass?->owner_identity_id;
        $targetId = $identityIds['target_bsn'] ?? $pass?->target_identity_id;

        if ($pass !== null) {
            if ($pass->fund_request_member_id && $type && $type->id !== $pass->voucher_pass_type_id) {
                if ($organization->voucher_passes()
                    ->where('fund_request_member_id', $pass->fund_request_member_id)
                    ->where('voucher_pass_type_id', $type->id)
                    ->exists()) {
                    $errors['type_name'][] = trans('voucher_pass::validation.member_type_in_use');
                }
            }

            if ($ownerId !== null && $ownerId !== $pass->owner_identity_id) {
                $errors['owner_bsn'][] = trans('voucher_pass::validation.owner_immutable');
            }

            if ($targetId !== null && $targetId !== $pass->target_identity_id && !$pass->canChangeRecipient()) {
                $errors['target_bsn'][] = trans('voucher_pass::validation.target_immutable');
            }

            if ($pass->external_id !== null && $pass->external_id !== $row['external_id']) {
                $errors['external_id'][] = trans('voucher_pass::validation.external_id_immutable');
            }

            if ($row['external_id'] !== null && $organization->voucher_passes()
                ->where('external_id', $row['external_id'])->whereKeyNot($pass->id)->exists()) {
                $errors['external_id'][] = trans('voucher_pass::validation.uid_in_use');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new VoucherPassData($row, $ownerId, $targetId, $type?->id);
    }

    /**
     * @param VoucherPass|null $pass
     * @return array
     */
    private function rowValues(?VoucherPass $pass): array
    {
        if ($pass === null) {
            return array_fill_keys(VoucherPassRowsRule::FIELDS, null);
        }

        $pass->loadMissing('type', 'explicit_funds', 'owner_identity.record_bsn', 'target_identity.record_bsn');

        $fundIds = $pass->explicit_funds->modelKeys();
        sort($fundIds, SORT_NUMERIC);

        return [
            'external_id' => $pass->external_id,
            'owner_bsn' => $pass->owner_identity->bsn,
            'target_bsn' => $pass->target_identity->bsn,
            'type_name' => $pass->type?->name,
            'fund_ids' => $fundIds,
            'print_label' => $pass->print_label,
            'state' => $pass->state,
            'print_requested' => $pass->print_requested,
        ];
    }

    /**
     * @param array $previous
     * @param array $values
     * @return array<int, VoucherPassChange>
     */
    private function calculateChanges(array $previous, array $values): array
    {
        $changes = [];

        foreach (VoucherPassRowsRule::FIELDS as $field) {
            if ($previous[$field] !== $values[$field]) {
                $changes[] = new VoucherPassChange($field, $previous[$field], $values[$field]);
            }
        }

        return $changes;
    }
}
