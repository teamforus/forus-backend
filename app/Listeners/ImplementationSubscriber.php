<?php

namespace App\Listeners;

use App\Events\Implementations\ImplementationDigidUpdated;
use App\Models\Implementation;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Arr;

class ImplementationSubscriber
{
    /**
     * @param ImplementationDigidUpdated $event
     * @noinspection PhpUnused
     */
    public function onImplementationDigidUpdated(ImplementationDigidUpdated $event): void
    {
        $implementation = $event->getImplementation();
        $previousValues = $event->getPreviousValues();
        $currentValues = $implementation->only(Implementation::DIGID_LOGGABLE_FIELDS);

        $detailsChanged = array_filter(
            Arr::except($currentValues, 'digid_enabled'),
            fn ($value, $key) => (string) $value !== (string) ($previousValues[$key] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($detailsChanged) {
            $this->log($implementation, Implementation::EVENT_DIGID_DETAILS_CHANGED);
        }

        if ((bool) $currentValues['digid_enabled'] !== (bool) ($previousValues['digid_enabled'] ?? false)) {
            $this->log($implementation, $currentValues['digid_enabled']
                ? Implementation::EVENT_DIGID_ENABLED
                : Implementation::EVENT_DIGID_DISABLED);
        }
    }

    /**
     * The events dispatcher.
     *
     * @param Dispatcher $events
     * @noinspection PhpUnused
     */
    public function subscribe(Dispatcher $events): void
    {
        $class = '\\' . static::class;

        $events->listen(ImplementationDigidUpdated::class, "$class@onImplementationDigidUpdated");
    }

    /**
     * @param Implementation $implementation
     * @param string $event
     * @return void
     */
    protected function log(Implementation $implementation, string $event): void
    {
        $implementation->log($event, [
            'implementation' => $implementation,
            'organization' => $implementation->organization,
        ]);
    }
}
