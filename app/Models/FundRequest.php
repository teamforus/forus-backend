<?php

namespace App\Models;

use App\Events\FundRequests\FundRequestAssigned;
use App\Events\FundRequests\FundRequestPhysicalCardRequestEvent;
use App\Events\FundRequests\FundRequestResigned;
use App\Events\FundRequests\FundRequestResolved;
use App\Helpers\Validation;
use App\Models\Data\FundRequestProfileRecordPreview;
use App\Models\Traits\ApprovesMissedRecords;
use App\Models\Traits\HasNotes;
use App\Rules\Base\IbanRule;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\FundRequest\FundRequestProfileRecords;
use App\Services\FundRequest\HouseholdApproval;
use App\Services\FundRequest\HouseholdMembership;
use Carbon\Constants\DiffOptions;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * App\Models\FundRequest.
 *
 * @property int $id
 * @property int|null $identity_id
 * @property int $fund_id
 * @property string $identity_address
 * @property int|null $employee_id
 * @property bool $is_household
 * @property-read Collection<int, FundRequestMember> $members
 * @property string|null $contact_information
 * @property string $note
 * @property string $disregard_note
 * @property bool $disregard_notify
 * @property string $state
 * @property bool $missing_records_approved
 * @property numeric|null $amount
 * @property int|null $fund_amount_preset_id
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property \Illuminate\Support\Carbon|null $expire_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Collection|\App\Models\FundRequestClarification[] $clarifications
 * @property-read int|null $clarifications_count
 * @property-read \App\Models\Employee|null $employee
 * @property-read \App\Models\Fund $fund
 * @property-read \App\Models\FundAmountPreset|null $fund_amount_preset
 * @property-read bool $expired
 * @property-read int|null $lead_time_days
 * @property-read string $lead_time_locale
 * @property-read string $state_locale
 * @property-read \App\Models\Identity|null $identity
 * @property-read Collection|\App\Services\EventLogService\Models\EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read Collection|\App\Models\FundRequestMissedRecord[] $missed_records
 * @property-read int|null $missed_records_count
 * @property-read Collection|\App\Models\Note[] $notes
 * @property-read int|null $notes_count
 * @property-read Collection|\App\Models\PhysicalCardRequest[] $physical_card_requests
 * @property-read int|null $physical_card_requests_count
 * @property-read Collection|\App\Models\FundRequestRecord[] $records
 * @property-read int|null $records_count
 * @property-read Collection|\App\Models\Voucher[] $vouchers
 * @property-read int|null $vouchers_count
 * @method static Builder<static>|FundRequest newModelQuery()
 * @method static Builder<static>|FundRequest newQuery()
 * @method static Builder<static>|FundRequest query()
 * @method static Builder<static>|FundRequest whereAmount($value)
 * @method static Builder<static>|FundRequest whereContactInformation($value)
 * @method static Builder<static>|FundRequest whereCreatedAt($value)
 * @method static Builder<static>|FundRequest whereDisregardNote($value)
 * @method static Builder<static>|FundRequest whereDisregardNotify($value)
 * @method static Builder<static>|FundRequest whereEmployeeId($value)
 * @method static Builder<static>|FundRequest whereExpireAt($value)
 * @method static Builder<static>|FundRequest whereFundAmountPresetId($value)
 * @method static Builder<static>|FundRequest whereFundId($value)
 * @method static Builder<static>|FundRequest whereId($value)
 * @method static Builder<static>|FundRequest whereIdentityAddress($value)
 * @method static Builder<static>|FundRequest whereIdentityId($value)
 * @method static Builder<static>|FundRequest whereMissingRecordsApproved($value)
 * @method static Builder<static>|FundRequest whereNote($value)
 * @method static Builder<static>|FundRequest whereResolvedAt($value)
 * @method static Builder<static>|FundRequest whereState($value)
 * @method static Builder<static>|FundRequest whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class FundRequest extends Model
{
    use ApprovesMissedRecords;
    use HasLogs;
    use HasNotes;

    public const string EVENT_CREATED = 'created';
    public const string EVENT_APPROVED = 'approved';
    public const string EVENT_DECLINED = 'declined';
    public const string EVENT_RESOLVED = 'resolved';
    public const string EVENT_ASSIGNED = 'assigned';
    public const string EVENT_RESIGNED = 'resigned';
    public const string EVENT_DISREGARDED = 'disregarded';
    public const string EVENT_RECORDS_UPDATED = 'records_updated';

    public const string STATE_PENDING = 'pending';
    public const string STATE_APPROVED = 'approved';
    public const string STATE_DECLINED = 'declined';
    public const string STATE_DISREGARDED = 'disregarded';

    public const array EVENTS = [
        self::EVENT_CREATED,
        self::EVENT_APPROVED,
        self::EVENT_DECLINED,
        self::EVENT_RESOLVED,
        self::EVENT_ASSIGNED,
        self::EVENT_RESIGNED,
    ];

    public const array STATES = [
        self::STATE_PENDING,
        self::STATE_APPROVED,
        self::STATE_DECLINED,
        self::STATE_DISREGARDED,
    ];

    public const array STATES_RESOLVED = [
        self::STATE_APPROVED,
        self::STATE_DECLINED,
        self::STATE_DISREGARDED,
    ];

    public const array STATES_ARCHIVED = [
        self::STATE_DECLINED,
    ];

    protected $fillable = [
        'fund_id', 'employee_id', 'note', 'state', 'resolved_at',
        'disregard_note', 'disregard_notify', 'identity_id', 'contact_information',
        'missing_records_approved', 'expire_at',
    ];

    protected $hidden = [
        'is_household', 'members',
    ];

    protected $casts = [
        'is_household' => 'boolean',
        'expire_at' => 'datetime',
        'resolved_at' => 'datetime',
        'disregard_notify' => 'boolean',
        'missing_records_approved' => 'boolean',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return int|null
     * @noinspection PhpUnused
     */
    public function getLeadTimeDaysAttribute(): ?int
    {
        return (int) ($this->resolved_at ?: now())->diffInDays($this->created_at);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getLeadTimeLocaleAttribute(): string
    {
        return ($this->resolved_at ?: now())->diffForHumans($this->created_at, [
            'parts' => 5,
            'join' => ', ',
            'syntax' => DiffOptions::DIFF_ABSOLUTE,
            'skip' => ['seconds', 'weeks'],
        ]);
    }

    /**
     * @return string
     * @noinspection PhpUnused
     */
    public function getStateLocaleAttribute(): string
    {
        return match ($this->state) {
            self::STATE_PENDING => trans('states.fund_requests.pending'),
            self::STATE_APPROVED => trans('states.fund_requests.approved'),
            self::STATE_DECLINED => trans('states.fund_requests.declined'),
            self::STATE_DISREGARDED => trans('states.fund_requests.disregarded'),
            default => $this->state,
        };
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function fund_amount_preset(): BelongsTo
    {
        return $this->belongsTo(FundAmountPreset::class)->withTrashed();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function records(): HasMany
    {
        return $this->hasMany(FundRequestRecord::class);
    }

    /**
     * @return HasMany
     */
    public function members(): HasMany
    {
        return $this->hasMany(FundRequestMember::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function physical_card_requests(): HasMany
    {
        return $this->hasMany(PhysicalCardRequest::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough
     */
    public function clarifications(): HasManyThrough
    {
        return $this->hasManyThrough(
            FundRequestClarification::class,
            FundRequestRecord::class
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function missed_records(): HasMany
    {
        return $this->hasMany(FundRequestMissedRecord::class);
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function getExpiredAttribute(): bool
    {
        return $this->fund->end_date->endOfDay()->isPast() || $this->expire_at?->endOfDay()->isPast();
    }

    /**
     * @template T
     * @param Closure(self): T $callback
     * @throws Throwable
     * @return T
     */
    public function withRequestLock(Closure $callback): mixed
    {
        return DB::transaction(fn () => $callback($this->lockForChange()));
    }

    /**
     * @return Collection<int, FundRequestRecord>
     */
    public function lockRecordsForUpdate(): Collection
    {
        $records = $this->records()->orderBy('id')->lockForUpdate()->get();
        $this->setRelation('records', $records);

        return $records;
    }

    /**
     * @throws ValidationException
     * @return self
     */
    public function lockForChange(): self
    {
        $locked = self::query()->lockForUpdate()->findOrFail($this->id);

        if (
            $locked->state !== $this->state || $locked->employee_id !== $this->employee_id ||
            $locked->fund_id !== $this->fund_id || $locked->identity_id !== $this->identity_id ||
            $locked->is_household !== $this->is_household
        ) {
            throw ValidationException::withMessages([
                'records' => trans('validation.fund_request.household_changed'),
            ]);
        }

        return $locked;
    }

    /**
     * @param string|null $note
     * @throws Throwable
     * @return FundRequest
     */
    public function decline(?string $note = null): self
    {
        $this->update([
            'note' => $note ?: '',
            'state' => FundRequest::STATE_DECLINED,
            'resolved_at' => now(),
        ]);

        FundRequestResolved::dispatch($this);

        return $this;
    }

    /**
     * @param Employee|null $employee
     * @param array $attributes
     * @param string|null $note
     * @param bool $copyToProfile
     * @throws Throwable
     * @return FundRequest
     */
    public function approve(
        ?Employee $employee = null,
        array $attributes = [],
        ?string $note = null,
        bool $copyToProfile = false,
    ): self {
        return $this->identity->transactionWithFundAwardLock(function (Identity $identity) use (
            $employee,
            $attributes,
            $note,
            $copyToProfile,
        ): self {
            $locked = self::query()->lockForUpdate()->findOrFail($this->id);

            if ($locked->is_household || $locked->fund->blocksOrdinaryApplication()) {
                throw ValidationException::withMessages([
                    'records' => trans('validation.fund_request.household_changed'),
                ]);
            }

            $this->setRawAttributes($locked->getAttributes(), true);
            $this->setRelations(['identity' => $identity, 'fund' => $locked->fund]);

            $records = $this->lockRecordsForUpdate();

            if ($employee || $copyToProfile) {
                Gate::forUser($employee?->identity)->authorize(
                    $copyToProfile ? 'copyToProfileAsValidator' : 'approveAsValidator',
                    [$this, $this->fund->organization],
                );
            }

            if (!$this->isPending()) {
                return $this;
            }

            if ($copyToProfile) {
                $profileFields = FundRequestProfileRecords::forCopy(
                    $records,
                    $this->profileRecordTypesForCopy($records),
                );

                $values = array_map(fn (array $record): string => $record['value'], $profileFields);
                $profile = $this->fund->organization->findOrMakeProfile($identity);

                foreach ($profile->updateRecords($values, $employee) as $key => $profileRecord) {
                    $profileRecord->origin()->associate($profileFields[$key]['record'])->save();
                }
            }

            $this->forceFill(Arr::only($attributes, [
                'amount', 'fund_amount_preset_id',
            ]))->markApproved();

            $records->load('record_type')->each(function (FundRequestRecord $record) {
                $record->setRelation('fund_request', $this)->makeValidation();
            });

            FundRequestResolved::dispatch($this);

            if ($note) {
                $this->addNote($note, $employee);
            }

            return $this;
        });
    }

    /**
     * @param Identity $actor
     * @param string|null $note
     * @param string $previewVersion
     * @param bool $printRequested
     * @throws Throwable
     * @return FundRequest
     */
    public function approveHousehold(
        Identity $actor,
        ?string $note,
        string $previewVersion,
        bool $printRequested,
    ): self {
        return resolve(HouseholdMembership::class)->withApprovalLocks($this, function (
            self $locked,
            SupportCollection $identitiesByBsn,
            array $bsns,
        ) use ($actor, $note, $previewVersion, $printRequested): self {
            $sponsor = $locked->fund->organization;
            $employee = $sponsor->employees()->whereKey($locked->employee_id)->sharedLock()->first();
            $locked->setRelation('employee', $employee);

            Gate::forUser($actor)->authorize('reviewHousehold', [$locked, $sponsor]);

            resolve(HouseholdApproval::class)->apply(
                $locked,
                $identitiesByBsn,
                $bsns,
                $previewVersion,
                $printRequested,
            );

            if (!$locked->markApproved()) {
                throw ValidationException::withMessages([
                    'records' => trans('validation.fund_request.household_conflict'),
                ]);
            }

            if (filled($note) && !$locked->addNote($note, $employee)->exists) {
                throw ValidationException::withMessages([
                    'records' => trans('validation.fund_request.household_conflict'),
                ]);
            }

            FundRequestResolved::dispatch($locked);

            return $locked;
        })->unsetRelations();
    }

    /**
     * Set all fund request pending records assigned to given employee as disregarded.
     *
     * @param string|null $note
     * @param bool $notify
     * @return FundRequest
     */
    public function disregard(?string $note = null, bool $notify = false): self
    {
        $this->update([
            'disregard_note' => $note ?: '',
            'disregard_notify' => $notify,
            'state' => FundRequest::STATE_DISREGARDED,
        ]);

        FundRequestResolved::dispatch($this);

        return $this;
    }

    /**
     * @throws Throwable
     * @return self
     */
    public function disregardUndo(): self
    {
        $restore = static function (self $request): self {
            $request->update(['state' => self::STATE_PENDING]);

            return $request;
        };

        return $this->is_household
            ? resolve(HouseholdMembership::class)->withDisregardUndoLocks($this, $restore)
            : $restore($this);
    }

    /**
     * Assign all available pending fund request records to given employee.
     * @param Employee $employee
     * @param Employee|null $supervisorEmployee
     * @return $this
     */
    public function assignEmployee(Employee $employee, ?Employee $supervisorEmployee = null): self
    {
        if ($this->employee) {
            $this->resignEmployee($this->employee, $supervisorEmployee);
        }

        $this->update([
            'employee_id' => $employee->id,
        ]);

        FundRequestAssigned::dispatch($this, $employee, $supervisorEmployee);

        return $this;
    }

    /**
     * Remove all assigned fund request records from employee.
     * @param Employee $employee
     * @param Employee|null $supervisorEmployee
     * @return $this
     */
    public function resignEmployee(Employee $employee, ?Employee $supervisorEmployee = null): self
    {
        if (!$this->is_household) {
            $this->records()->where([
                'record_type_key' => 'partner_bsn',
            ])->forceDelete();
        }

        $this->update([
            'employee_id' => null,
        ]);

        FundRequestResigned::dispatch($this, $employee, $supervisorEmployee);

        return $this;
    }

    /**
     * @param int $employeeId
     * @return bool
     */
    public function isAssignedOrAssignableTo(int $employeeId): bool
    {
        return $this->employee_id === $employeeId || (!$this->employee_id && $this->isPending());
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isPending(): bool
    {
        return $this->state === self::STATE_PENDING;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isDisregarded(): bool
    {
        return $this->state === self::STATE_DISREGARDED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isApproved(): bool
    {
        return $this->state === self::STATE_APPROVED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isDeclined(): bool
    {
        return $this->state === self::STATE_DECLINED;
    }

    /**
     * @return bool
     * @noinspection PhpUnused
     */
    public function isResolved(): bool
    {
        return in_array($this->state, self::STATES_RESOLVED);
    }

    /**
     * @return array
     */
    public function formulaPreview(): array
    {
        $referenceDate = $this->fund->effectiveReferenceDate();
        $totalAmount = 0;
        $values = $this->getTrustedAndPendingRecordValues();

        $products = $this->fund
            ->matchingProductFormulas($values, $referenceDate)
            ->sortByDesc('product_id')
            ->values()
            ->map(fn ($formula) => [
                'record' => $formula->record_type ? $formula->record_type->name : 'Product tegoed',
                'type' => $formula->record_type_key_multiplier ? 'Multiply' : 'Vastgesteld',
                'value' => $formula->product->name,
                'count' => $formula->record_type_key_multiplier ? Arr::get($values, $formula->record_type_key_multiplier) : 1,
                'total' => $formula->product->name,
            ]);

        $formula = $this->fund->matchingBudgetFormulas($values, $referenceDate)
            ->map(function (FundFormula $formula) use ($values, $referenceDate, &$totalAmount) {
                $isMultiplyVouchers = $formula->type === FundFormula::TYPE_MULTIPLY_VOUCHERS;
                $count = $isMultiplyVouchers
                    ? $this->fund->getFormulaMultipleVouchersCount($formula, $this->identity, $values, $referenceDate)
                    : ($formula->record_type_key ? (float) Arr::get($values, $formula->record_type_key) : 1);

                $total = $isMultiplyVouchers ? $formula->amount * $count : $formula->calculateAmount($values);
                $totalAmount += $total;

                return [
                    'record' => $formula->record_type ? $formula->record_type->name : 'Vastbedrag',
                    'type' => $formula->type_locale,
                    'value' => $formula->amount_locale,
                    'count' => $count,
                    'total' => currency_format_locale($total),
                ];
            });

        return [
            'total_products' => $products->sum('count'),
            'total_amount' => currency_format_locale($totalAmount),
            'products' => $products->toArray(),
            'items' => $formula,
        ];
    }

    /**
     * @return FundAmountPreset|string|null
     */
    public function getPaymentAmount(): FundAmountPreset|string|null
    {
        return $this->fund_amount_preset ?: $this->amount;
    }

    /**
     * @param bool $useTrusted
     * @return string
     */
    public function getIban(bool $useTrusted = true): string
    {
        if ($useTrusted) {
            return $this->fund->getTrustedRecordOfType(
                $this->identity,
                $this->fund->fund_config->iban_record_key,
            )?->value ?: '';
        }

        return $this->records
            ?->firstWhere('record_type_key', $this->fund->fund_config->iban_record_key)
            ?->value ?: '';
    }

    /**
     * @param bool $useTrusted
     * @return string
     */
    public function getIbanName(bool $useTrusted = true): string
    {
        if ($useTrusted) {
            return $this->fund->getTrustedRecordOfType(
                $this->identity,
                $this->fund->fund_config->iban_name_record_key,
            )?->value ?: '';
        }

        return $this->records
            ?->firstWhere('record_type_key', $this->fund->fund_config->iban_name_record_key)
            ?->value ?: '';
    }

    /**
     * @return string|null
     */
    public function getResolvingError(): ?string
    {
        if ($this->fund->fund_config->isPayoutOutcome()) {
            $values = $this->getTrustedAndPendingRecordValues();

            if (!Arr::get($values, $this->fund?->fund_config->iban_record_key) ||
                !Arr::get($values, $this->fund?->fund_config->iban_name_record_key)) {
                return 'invalid_iban_record_values';
            }

            if (Validation::check(Arr::get($values, $this->fund?->fund_config->iban_record_key), [
                'required', new IbanRule(),
            ])->fails()) {
                return 'invalid_iban_format';
            }

            return $this->fund->getResolvingError();
        }

        return null;
    }

    /**
     * @param array $address
     * @return PhysicalCardRequest
     */
    public function makePhysicalCardRequest(array $address): PhysicalCardRequest
    {
        /** @var PhysicalCardRequest $cardRequest */
        $cardRequest = $this->physical_card_requests()->create(Arr::only($address, [
            'address', 'house', 'house_addition', 'postcode', 'city', 'employee_id', 'physical_card_type_id',
        ]));

        Event::dispatch(new FundRequestPhysicalCardRequestEvent($this, $cardRequest));

        return $cardRequest;
    }

    /**
     * @param string $type
     * @param array $fields
     * @return void
     */
    public function storeMissedFields(string $type, array $fields): void
    {
        foreach ($fields as $key => $values) {
            foreach ($values as $value) {
                $this->missed_records()->firstOrCreate([
                    'group' => $key,
                    'field' => $value,
                    'type' => $type,
                ]);
            }
        }
    }

    /**
     * @param array $fundPrefills
     * @return array|null
     */
    public function prepareRecords(array $fundPrefills): ?array
    {
        return [
            ...Fund::preparePrefillRecords($fundPrefills),
            ...$this->records->pluck('value', 'record_type_key')->toArray(),
        ];
    }

    /**
     * @param array $data
     * @return void
     */
    public function addRecords(array $data): void
    {
        $isApproved = $this->isApproved();
        $criteria = $this->fund->criteria->keyBy('record_type_key');

        foreach ($data as $item) {
            $record = $this->records()->create([
                ...$item,
                'source' => FundRequestRecord::SOURCE_BRP,
                'fund_criterion_id' => $criteria[$item['record_type_key']]->id ?? null,
            ]);

            if ($isApproved) {
                $record->makeValidation();
            }
        }
    }

    /**
     * @throws ValidationException
     * @return array{profile_id: int|null, records: array<int, FundRequestProfileRecordPreview>}
     */
    public function profileCopyPreview(): array
    {
        $records = $this->records()->orderBy('id')->get();
        $recordTypes = $this->profileRecordTypesForCopy($records);
        $profileFields = FundRequestProfileRecords::forCopy($records, $recordTypes);
        $profile = $this->identity->profiles()->where('organization_id', $this->fund->organization_id)->first();

        $currentRecords = $profile?->profile_records()
            ->whereIn('record_type_id', $recordTypes->pluck('id'))
            ->get()
            ->unique('record_type_id')
            ->keyBy('record_type_id');

        $preview = [];

        foreach ($records->unique('record_type_key') as $record) {
            $key = $record->record_type_key;
            $recordType = $recordTypes->get($key);

            if (!$recordType) {
                continue;
            }

            /** @var ProfileRecord|null $current */
            $current = $currentRecords?->get($recordType->id);
            $value = $profileFields[$key]['value'] ?? null;

            $preview[] = new FundRequestProfileRecordPreview(
                recordTypeKey: $key,
                recordTypeName: $recordType->name ?: $key,
                currentValue: $current?->value,
                applicationValue: $value,
                action: match (true) {
                    $value === null => 'not_copied',
                    !Profile::shouldUpdateRecord($current, $value, null) => 'unchanged',
                    $current === null => 'add',
                    default => 'update',
                },
            );
        }

        return ['profile_id' => $profile?->id, 'records' => $preview];
    }

    /**
     * @return bool
     */
    private function markApproved(): bool
    {
        return $this->forceFill([
            'state' => self::STATE_APPROVED,
            'resolved_at' => now(),
        ])->save();
    }

    /**
     * @param Collection<int, FundRequestRecord> $records
     * @return SupportCollection<string, RecordType>
     */
    private function profileRecordTypesForCopy(Collection $records): SupportCollection
    {
        return RecordType::searchRecordTypes(
            organizationId: $this->fund->organization_id,
            profileRecords: true,
            includeKeys: $records->reject->isBsn()->pluck('record_type_key')->unique()->all(),
        );
    }

    /**
     * @return array
     */
    private function getTrustedAndPendingRecordValues(): array
    {
        $trustedValues = $this->fund->formulaTrustedRecordValues($this->identity);

        return  [
            ...$trustedValues,
            ...$this->records->pluck('value', 'record_type_key')->toArray(),
        ];
    }
}
