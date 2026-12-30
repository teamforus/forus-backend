<?php

namespace App\Services\IdentityBsnService;

use App\Models\Employee;
use App\Models\Identity;
use App\Models\Record;
use App\Models\RecordType;
use App\Rules\BsnRule;
use App\Services\IdentityBsnService\Exceptions\IdentityBsnException;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

class IdentityBsnService
{
    /**
     * @param string $bsn
     * @return string
     */
    public function normalizeBsn(string $bsn): string
    {
        return str_pad(trim($bsn), 9, '0', STR_PAD_LEFT);
    }

    /**
     * @template T
     * @param string $bsn
     * @param Closure(): T $callback
     * @throws Throwable
     * @return T
     */
    public function transactionWithBsnLock(string $bsn, Closure $callback): mixed
    {
        return $this->transactionWithLockKeys([$this->normalizeBsn($bsn)], $callback, 3);
    }

    /**
     * The callback receives an identity or null for each normalized BSN.
     *
     * @template T
     * @param string[] $bsns
     * @param Closure(SupportCollection<int|string, Identity|null>): T $callback
     * @throws Throwable
     * @return T
     */
    public function transactionWithBsnLocks(array $bsns, Closure $callback): mixed
    {
        $rule = new BsnRule();
        $keys = [];

        if ($bsns === []) {
            throw ValidationException::withMessages(['bsn' => $rule->message()]);
        }

        foreach ($bsns as $bsn) {
            if (!is_string($bsn) || !$rule->passes('bsn', trim($bsn))) {
                throw ValidationException::withMessages(['bsn' => $rule->message()]);
            }

            $keys[] = $this->normalizeBsn($bsn);
        }

        $keys = array_unique($keys);
        sort($keys, SORT_STRING);

        return $this->transactionWithLockKeys($keys, function () use ($keys, $callback) {
            return $callback($this->lockIdentitiesByBsns($keys));
        });
    }

    /**
     * @param string $bsn
     * @param bool $lock
     * @return Identity|null
     */
    public function findIdentityByBsn(string $bsn, bool $lock = false): ?Identity
    {
        $bsn = $this->normalizeBsn($bsn);

        if ($lock) {
            return $this->lockIdentitiesByBsns([$bsn])[$bsn];
        }

        $records = Record::query()
            ->where('value', $bsn)
            ->where('record_type_id', RecordType::findByKey(RecordType::KEY_BSN)?->id);

        $matches = Identity::query()
            ->whereIn('address', $records->pluck('identity_address')->unique())
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            throw new IdentityBsnException(IdentityBsnException::AMBIGUOUS);
        }

        return $matches->first();
    }

    /**
     * Return distinct matches keyed by the supplied BSNs, including empty and ambiguous groups.
     *
     * @param string[] $bsns
     * @return SupportCollection<string, Collection<int, Identity>>
     */
    public function findIdentityMatchesByBsns(array $bsns): SupportCollection
    {
        if ($bsns === []) {
            return collect();
        }

        $normalized = collect($bsns)->mapWithKeys(fn (string $bsn) => [$bsn => $this->normalizeBsn($bsn)]);

        $records = Record::query()
            ->whereIn('value', $normalized->unique())
            ->where('record_type_id', RecordType::findByKey(RecordType::KEY_BSN)?->id)
            ->with('identity')->distinct()->get(['value', 'identity_address']);

        $matches = $records->groupBy('value')->map(fn (Collection $records) => new Collection(
            $records->pluck('identity')->filter()->unique('id')->values()->all(),
        ));

        return $normalized->map(fn (string $bsn) => $matches->get($bsn, new Collection()));
    }

    /**
     * @param string $bsn
     * @return Identity|null
     */
    public function findIdentityByBsnForUpdate(string $bsn): ?Identity
    {
        return $this->findIdentityByBsn($bsn, true);
    }

    /**
     * Resolve the identity within the caller's transaction. For a batch, reuse the collection from
     * transactionWithBsnLocks() so no additional BSNs are locked while processing individual members.
     *
     * @param string $bsn
     * @param Employee $employee
     * @param string $source
     * @param SupportCollection<int|string, Identity|null>|null $lockedIdentities
     * @throws Throwable
     * @return Identity
     */
    public function resolveProfileIdentity(
        string $bsn,
        Employee $employee,
        string $source,
        ?SupportCollection $lockedIdentities = null,
    ): Identity {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Profile identity resolution requires a transaction.');
        }

        $bsn = $this->normalizeBsn($bsn);

        if ($lockedIdentities === null) {
            $this->lockBsnKeys([$bsn]);
            $typeId = $this->lockBsnTypeId();
            $lockedIdentities = $this->lockIdentitiesByBsns([$bsn], $typeId);
        }

        if (!$lockedIdentities->has($bsn)) {
            throw new LogicException('The BSN was not included in the locked set.');
        }

        if ($identity = $lockedIdentities[$bsn]) {
            return $identity;
        }

        $identity = Identity::build(
            type: Identity::TYPE_PROFILE,
            employeeId: $employee->id,
            organizationId: $employee->organization_id,
        );

        $typeId ??= $this->lockBsnTypeId();
        $identity->setRelation('record_bsn', $this->createBsnRecord($identity, $bsn, $typeId, $source));
        $lockedIdentities->put($bsn, $identity);

        return $identity;
    }

    /**
     * @param Identity $identity
     * @param string $bsn
     * @throws Throwable
     * @return Record
     */
    public function assignBsn(Identity $identity, string $bsn): Record
    {
        $bsn = $this->normalizeBsn($bsn);

        return $this->transactionWithBsnLock($bsn, function () use ($identity, $bsn) {
            $matched = $this->findIdentityByBsnForUpdate($bsn);

            if ($matched && $matched->id !== $identity->id) {
                throw new IdentityBsnException(IdentityBsnException::ALREADY_ASSIGNED);
            }

            $lockedIdentity = $matched ?? Identity::query()->lockForUpdate()->findOrFail($identity->id);
            $recordType = RecordType::query()->where('key', RecordType::KEY_BSN)->firstOrFail();
            $record = $lockedIdentity->records()->where('record_type_id', $recordType->id)->lockForUpdate()->first();

            if ($record && $record->value !== $bsn) {
                abort(403, 'record.exceptions.bsn_record_cant_be_changed');
            }

            $record = $this->createBsnRecord($lockedIdentity, $bsn, $recordType->id);
            $identity->load('record_bsn');

            return $record;
        });
    }

    /**
     * @param Identity $identity
     * @param string $bsn
     * @param int $typeId
     * @param string|null $source
     * @throws RuntimeException
     * @return Record
     */
    private function createBsnRecord(Identity $identity, string $bsn, int $typeId, ?string $source = null): Record
    {
        $record = $identity->records()->create([
            'order' => 0,
            'value' => $bsn,
            'source' => $source,
            'record_type_id' => $typeId,
            'record_category_id' => null,
        ]);

        if (!$record->exists) {
            throw new RuntimeException('Could not save the BSN record.');
        }

        return $record;
    }

    /**
     * @template T
     * @param list<string> $keys
     * @param Closure(): T $callback
     * @param int $attempts
     * @throws Throwable
     * @return T
     */
    private function transactionWithLockKeys(array $keys, Closure $callback, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($keys, $callback) {
            $this->lockBsnKeys($keys);

            return $callback();
        }, $attempts);
    }

    /**
     * @param list<string> $keys
     * @return void
     */
    private function lockBsnKeys(array $keys): void
    {
        $rows = array_map(static fn (string $bsn) => ['bsn' => $bsn], $keys);

        // The no-op update holds an exclusive lock until the outer transaction ends.
        DB::table('identity_bsn_locks')->upsert($rows, ['bsn'], ['bsn']);
    }

    /**
     * @return int
     */
    private function lockBsnTypeId(): int
    {
        return RecordType::query()->where('key', RecordType::KEY_BSN)->sharedLock()->soleValue('id');
    }

    /**
     * Lock all BSNs first. Multiple records for the same BSN are valid if they belong to one identity.
     *
     * @param list<string> $bsns
     * @param int|null $typeId
     * @throws IdentityBsnException
     * @return SupportCollection<int|string, Identity|null>
     */
    private function lockIdentitiesByBsns(array $bsns, ?int $typeId = null): SupportCollection
    {
        $matches = collect(array_fill_keys($bsns, null));

        $records = Record::query()
            ->where('record_type_id', $typeId ?? $this->lockBsnTypeId())
            ->whereIn('value', $bsns)
            ->orderBy('value')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['value', 'identity_address']);

        if ($records->isEmpty()) {
            return $matches;
        }

        $identities = Identity::query()
            ->whereIn('address', $records->pluck('identity_address')->unique())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('address');

        $numbersByIdentity = [];

        foreach ($records as $record) {
            $identity = $identities->get($record->identity_address);
            $bsn = $record->value;

            if (!$identity || !$matches->has($bsn)) {
                throw new IdentityBsnException(IdentityBsnException::AMBIGUOUS);
            }

            $owner = $matches[$bsn];
            $numbersByIdentity[$identity->id] ??= $bsn;

            if (($owner && $owner->id !== $identity->id) || $numbersByIdentity[$identity->id] !== $bsn) {
                throw new IdentityBsnException(IdentityBsnException::AMBIGUOUS);
            }

            $matches->put($bsn, $identity);
        }

        return $matches;
    }
}
