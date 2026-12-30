<?php

namespace App\Listeners;

use App\Events\Organizations\OrganizationCreated;
use App\Events\Organizations\OrganizationDataExported;
use App\Events\Organizations\OrganizationOwnershipTransferred;
use App\Events\Organizations\OrganizationUpdated;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Role;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Arr;
use League\CommonMark\Exception\CommonMarkException;
use Throwable;

class OrganizationSubscriber
{
    /**
     * @param OrganizationCreated $organizationCreated
     * @throws CommonMarkException
     * @return void
     * @noinspection PhpUnused
     */
    public function onOrganizationCreated(OrganizationCreated $organizationCreated): void
    {
        /** @var Employee $employee */
        $organization = $organizationCreated->getOrganization();
        $employee = $organization->employees()->firstOrCreate($organization->only('identity_address'));

        $employee->roles()->sync(Role::pluck('id'));
        $organization->syncMarkdownTexts();

        try {
            if ($organization->kvk != Organization::GENERIC_KVK) {
                foreach (resolve('kvk_api')->getOffices($organization->kvk) as $office) {
                    $organization->offices()->create(Arr::only($office, ['address', 'lon', 'lat']));
                }
            }
        } catch (Throwable) {
        }

        $organization->log($organization::EVENT_CREATED, compact('organization'), [
            'organization_kvk' => $organization->kvk,
            'organization_iban' => $organization->iban,
            'organization_email' => $organization->email,
        ]);
    }

    /**
     * @param OrganizationUpdated $organizationUpdated
     * @noinspection PhpUnused
     * @throws CommonMarkException
     */
    public function onOrganizationUpdated(OrganizationUpdated $organizationUpdated): void
    {
        $organization = $organizationUpdated->getOrganization();
        $organization->syncMarkdownTexts();

        $organization->log($organization::EVENT_UPDATED, compact('organization'), [
            'organization_kvk' => $organization->kvk,
            'organization_iban' => $organization->iban,
            'organization_email' => $organization->email,
        ]);

        if ($organizationUpdated->getPreviousValues() !== null) {
            $this->logChangedFields($organization, $organizationUpdated->getPreviousValues());
        }
    }

    /**
     * @param OrganizationOwnershipTransferred $event
     * @noinspection PhpUnused
     */
    public function onOrganizationOwnershipTransferred(OrganizationOwnershipTransferred $event): void
    {
        $organization = $event->getOrganization();

        $organization->log($organization::EVENT_OWNERSHIP_TRANSFERRED, compact('organization'), [
            'old_value' => $event->getPreviousOwnerEmail(),
            'value' => $event->getNewOwnerEmail(),
        ]);
    }

    /**
     * @param OrganizationDataExported $event
     * @noinspection PhpUnused
     */
    public function onOrganizationDataExported(OrganizationDataExported $event): void
    {
        $organization = $event->getOrganization();
        $organization->log($event->getLogEvent(), compact('organization'), $event->getExportDetails());
    }

    /**
     * The events' dispatcher.
     *
     * @param Dispatcher $events
     * @noinspection PhpUnused
     */
    public function subscribe(Dispatcher $events): void
    {
        $class = '\\' . static::class;

        $events->listen(OrganizationCreated::class, "$class@onOrganizationCreated");
        $events->listen(OrganizationDataExported::class, "$class@onOrganizationDataExported");
        $events->listen(OrganizationOwnershipTransferred::class, "$class@onOrganizationOwnershipTransferred");
        $events->listen(OrganizationUpdated::class, "$class@onOrganizationUpdated");
    }

    /**
     * @param Organization $organization
     * @param array $previousValues
     * @return void
     */
    protected function logChangedFields(Organization $organization, array $previousValues): void
    {
        foreach ($organization->getLoggableValues() as $field => $value) {
            $oldValue = $previousValues[$field] ?? null;

            if ((string) $oldValue === (string) $value) {
                continue;
            }

            $event = $field . '_changed';

            $organization->log($event, compact('organization'), $event === $organization::EVENT_LOGO_CHANGED ? [] : [
                'old_value' => $oldValue,
                'value' => $value,
            ]);
        }
    }
}
