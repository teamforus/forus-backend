<?php

namespace Tests\Traits;

use App\Models\Identity;
use App\Models\Organization;
use App\Services\EventLogService\Models\EventLog;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * @mixin TestCase
 */
trait TestsEventLogs
{
    /**
     * @return int
     */
    protected function getLastEventLogId(): int
    {
        return (int) EventLog::query()->max('id');
    }

    /**
     * @param Organization $organization
     * @param Identity $identity
     * @param array $loggable
     * @param int $afterId
     * @return Collection
     */
    protected function getEventLogRows(
        Organization $organization,
        Identity $identity,
        array $loggable,
        int $afterId = 0,
    ): Collection {
        $response = $this->apiGetOrganizationLogsRequest($organization, $identity, [
            'loggable' => $loggable,
            'per_page' => 100,
        ]);

        $response->assertSuccessful();

        return collect($response->json('data'))
            ->where('id', '>', $afterId)
            ->sortBy('id')
            ->values();
    }

    /**
     * @param Collection $rows
     * @return Collection
     */
    protected function getEventLogRowsData(Collection $rows): Collection
    {
        $logs = EventLog::whereIn('id', $rows->pluck('id'))->get()->keyBy('id');

        return $rows->map(fn (array $row) => $logs[$row['id']]->data);
    }

    /**
     * @param Collection $rows
     * @return array
     */
    protected function getEventLogRowsChanges(Collection $rows): array
    {
        return $this
            ->getEventLogRowsData($rows)
            ->map(fn (array $data) => [Arr::get($data, 'old_value'), Arr::get($data, 'value')])
            ->toArray();
    }

    /**
     * Assert the events of the rows (the oldest first) and that each row has a sentence.
     *
     * @param array $expectedEvents
     * @param Collection $rows
     * @return void
     */
    protected function assertEventLogRows(array $expectedEvents, Collection $rows): void
    {
        $this->assertSame($expectedEvents, $rows->pluck('event')->toArray());

        $rows->each(fn (array $row) => $this->assertEventLogRowHasSentence($row));
    }

    /**
     * @param array $row
     * @return void
     */
    protected function assertEventLogRowHasSentence(array $row): void
    {
        $sentence = trim(strip_tags((string) $row['event_locale']));
        $message = "The sentence of the \"{$row['event']}\" event: \"$sentence\".";

        $this->assertNotSame('', $sentence, $message);

        // a missing translation is returned as its key
        $this->assertStringNotContainsString('events.', $sentence, $message);

        // a variable which is missing in the log is left in the sentence as ":variable"
        $this->assertDoesNotMatchRegularExpression('/:[a-z_]+/', $sentence, $message);
    }

    /**
     * @param array $expectedEvents
     * @param Organization $organization
     * @param Identity $identity
     * @param array $loggable
     * @param int $afterId
     * @return Collection
     */
    protected function assertOrganizationEventLogRows(
        array $expectedEvents,
        Organization $organization,
        Identity $identity,
        array $loggable,
        int $afterId = 0,
    ): Collection {
        $rows = $this->getEventLogRows($organization, $identity, $loggable, $afterId);
        $this->assertEventLogRows($expectedEvents, $rows);

        return $rows;
    }
}
