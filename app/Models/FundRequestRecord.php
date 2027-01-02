<?php

namespace App\Models;

use App\Events\FundRequestRecords\FundRequestRecordUpdated;
use App\Services\EventLogService\Traits\HasLogs;
use App\Services\FileService\Traits\HasFiles;
use App\Services\FundRequest\HouseholdFormDefinition;
use App\Services\FundRequest\HouseholdMembership;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;
use Throwable;

/**
 * App\Models\FundRequestRecord.
 *
 * @property int $id
 * @property int $fund_request_id
 * @property int|null $fund_criterion_id
 * @property string $record_type_key
 * @property string $value
 * @property string $note
 * @property string $source
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Collection|\App\Services\FileService\Models\File[] $files
 * @property-read int|null $files_count
 * @property-read \App\Models\FundCriterion|null $fund_criterion
 * @property-read \App\Models\FundRequest $fund_request
 * @property-read Collection|\App\Models\FundRequestClarification[] $fund_request_clarifications
 * @property-read int|null $fund_request_clarifications_count
 * @property-read Collection|\App\Services\EventLogService\Models\EventLog[] $logs
 * @property-read int|null $logs_count
 * @property-read \App\Models\RecordType|null $record_type
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereFundCriterionId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereFundRequestId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereRecordTypeKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereSource($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundRequestRecord whereValue($value)
 * @mixin \Eloquent
 */
class FundRequestRecord extends Model
{
    use HasFiles;
    use HasLogs;

    public const string EVENT_CLARIFICATION_REQUESTED = 'clarification_requested';
    public const string EVENT_CLARIFICATION_UPDATED = 'clarification_updated';
    public const string EVENT_CLARIFICATION_CLOSED = 'clarification_closed';
    public const string EVENT_CLARIFICATION_RECEIVED = 'clarification_received';
    public const string EVENT_UPDATED = 'updated';

    public const string SOURCE_BRP = 'brp';
    public const string SOURCE_FORM = 'form';
    public const string SOURCE_SPONSOR = 'sponsor';

    protected $fillable = [
        'value', 'record_type_key', 'fund_request_id', 'fund_criterion_id', 'source',
    ];

    /**
     * @return bool
     */
    public function isBsn(): bool
    {
        return RecordType::isBsnKey($this->record_type_key);
    }

    /**
     * @return bool
     */
    public function isVisibleToRequester(): bool
    {
        return !$this->isBsn() && $this->source !== self::SOURCE_SPONSOR;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function fund_request(): BelongsTo
    {
        return $this->belongsTo(FundRequest::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function fund_criterion(): BelongsTo
    {
        return $this->belongsTo(FundCriterion::class);
    }

    /**
     * @return BelongsTo
     */
    public function record_type(): BelongsTo
    {
        return $this->belongsTo(RecordType::class, 'record_type_key', 'key');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     * @noinspection PhpUnused
     */
    public function fund_request_clarifications(): HasMany
    {
        return $this->hasMany(FundRequestClarification::class);
    }

    /**
     * Make and validate records for requester.
     * @return $this
     */
    public function makeValidation(): self
    {
        $this->makeValidationFor($this->fund_request->identity, $this->record_type);

        return $this;
    }

    /**
     * The caller must roll back household approval if validation fails.
     *
     * @param Identity $identity
     * @param RecordType $type
     * @return bool
     */
    public function makeValidationFor(Identity $identity, RecordType $type): bool
    {
        $request = $this->fund_request;

        if ($request->is_household) {
            if ($type->organization_id !== null && $type->organization_id !== $request->fund->organization_id) {
                return false;
            }

            $applicantAnswer = $identity->id === $request->identity_id &&
                $type->key === $this->record_type_key &&
                HouseholdFormDefinition::allowsAdditionalQuestion($type->key, $type->validation_key);

            $memberField = HouseholdFormDefinition::mapsToMemberField($this->record_type_key, $type);

            if (blank($this->value) || (!$applicantAnswer && !$memberField)) {
                return false;
            }
        }

        return $identity->makeRecord(type: $type, value: $this->value, fundRequest: $request)
            ->makeValidationRequest()
            ->approve($request->employee->identity, $request->fund->organization);
    }

    /**
     * @return Collection
     */
    public function historyLogs(): Collection
    {
        return $this->logs->sortByDesc('created_at')->where('event', self::EVENT_UPDATED);
    }

    /**
     * @param FundRequest $request
     * @param string $value
     * @param Closure(FundRequest, self): self $callback
     * @throws Throwable
     * @return self
     */
    public function withRecordUpdateLocks(FundRequest $request, string $value, Closure $callback): self
    {
        $update = function (FundRequest $locked) use ($callback): self {
            $records = $locked->is_household ? $locked->records : $locked->lockRecordsForUpdate();

            /** @var self $current */
            $current = $records->findOrFail($this->id);
            $current->setRelation('fund_request', $locked);

            return $callback($locked, $current);
        };

        return $request->is_household
            ? resolve(HouseholdMembership::class)->withRecordUpdateLocks($request, $this, $value, $update)
            : $request->withRequestLock($update);
    }

    /**
     * @param string $value
     * @param Employee $employee
     * @throws RuntimeException
     * @return self
     */
    public function updateAsValidator(string $value, Employee $employee): self
    {
        $previousValue = $this->value;

        if (!$this->update(compact('value'))) {
            throw new RuntimeException('Could not update the fund request answer.');
        }

        FundRequestRecordUpdated::dispatch($this, $employee, null, $previousValue);

        return $this;
    }
}
