<?php

namespace Tests\Feature\EventLogs;

use App\Events\MollieConnections\MollieConnectionCompleted;
use App\Events\MollieConnections\MollieConnectionCreated;
use App\Events\MollieConnections\MollieConnectionCurrentProfileChanged;
use App\Events\MollieConnections\MollieConnectionDeleted;
use App\Models\BankConnection;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Permission;
use App\Services\BIConnectionService\Models\BIConnection;
use App\Services\EventLogService\Models\EventLog;
use App\Services\IdentityProviderService\Models\IdentityProviderConnection;
use App\Services\MollieService\Models\MollieConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\MakesTestBankConnections;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestIdentityProviders;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\TestsEventLogs;

class ConnectionEventLogsTest extends TestCase
{
    use TestsEventLogs;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesTestBankConnections;
    use MakesTestIdentityProviders;

    /**
     * @return void
     */
    public function testBankConnectionStartedAndRejectedAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $implementation = $this->makeTestImplementation($organization);
        $employee = $organization->findEmployee($organization->identity_address);
        $bank = $this->makeBankConnection($organization)->bank;
        $lastLogId = $this->getLastEventLogId();

        $connection = $organization->makeBankConnection($bank, $employee, $implementation);

        $this->getJson('/api/v1/platform/bank-connections/redirect?' . http_build_query([
            'state' => $connection->redirect_token,
            'error' => 'access_denied',
        ]))->assertRedirect();

        $this->assertSame(BankConnection::STATE_REJECTED, $connection->refresh()->state);

        $rows = $this->assertOrganizationEventLogRows(
            ['created', 'rejected'],
            $organization,
            $organization->identity,
            ['bank_connection'],
            $lastLogId,
        );

        $this->assertStringContainsString("/organizations/$organization->id/bank-connections", $rows[0]['loggable_locale']);
    }

    /**
     * @return void
     */
    public function testBankConnectionActivatedAndReplacedAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $implementation = $this->makeTestImplementation($organization);
        $employee = $organization->findEmployee($organization->identity_address);
        $activeConnection = $this->makeBankConnection($organization);
        $lastLogId = $this->getLastEventLogId();

        $connection = $organization->makeBankConnection($activeConnection->bank, $employee, $implementation);
        $connection->setActive();

        $this->assertSame(BankConnection::STATE_REPLACED, $activeConnection->refresh()->state);
        $this->assertSame(BankConnection::STATE_ACTIVE, $connection->refresh()->state);

        $this->assertOrganizationEventLogRows(
            ['created', 'replaced', 'activated'],
            $organization,
            $organization->identity,
            ['bank_connection'],
            $lastLogId,
        );

        $this->assertSame(1, $activeConnection->logs()->where('event', BankConnection::EVENT_REPLACED)->count());
        $this->assertSame(1, $connection->logs()->where('event', BankConnection::EVENT_ACTIVATED)->count());
    }

    /**
     * @return void
     */
    public function testBIConnectionChangesAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization(['allow_bi_connection' => true]);
        $lastLogId = $this->getLastEventLogId();

        $url = "/api/v1/platform/organizations/$organization->id/bi-connection";
        $headers = $this->makeApiHeaders($organization->identity);

        $data = [
            'ips' => ['192.168.0.1'],
            'enabled' => true,
            'data_types' => ['employees'],
            'expiration_period' => BIConnection::EXPIRATION_PERIODS[0],
        ];

        $token = $this->postJson($url, $data, $headers)->assertSuccessful()->json('data.access_token');
        $this->patchJson($url, [...$data, 'ips' => ['192.168.0.2']], $headers)->assertSuccessful();
        $newToken = $this->getJson("$url/reset", $headers)->assertSuccessful()->json('data.access_token');

        $this->assertNotEmpty($token);
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($token, $newToken);

        $rows = $this->assertOrganizationEventLogRows(
            ['created', 'replaced', 'replaced'],
            $organization,
            $organization->identity,
            ['bi_connection'],
            $lastLogId,
        );

        // changed settings and a replaced token have the same event, but not the same sentence
        $this->assertNotSame($rows[1]['event_locale'], $rows[2]['event_locale']);

        $this->assertSame([
            [$token, null],
            [null, null],
            [$newToken, $token],
        ], $this->getEventLogRowsData($rows)->map(fn (array $data) => [
            Arr::get($data, 'access_token'),
            Arr::get($data, 'access_token_previous'),
        ])->toArray());

        $this->assertStringContainsString("/organizations/$organization->id/bi-connection", $rows[0]['loggable_locale']);

        // the tokens are not shown in the activity log
        $this->assertStringNotContainsString($token, $rows->toJson());
        $this->assertStringNotContainsString($newToken, $rows->toJson());
    }

    /**
     * @return void
     */
    public function testOldBIConnectionTokenLogsAreShownAsTokenReplaced(): void
    {
        $organization = $this->makeEventLogOrganization(['allow_bi_connection' => true]);

        $connection = BIConnection::createConnection($organization, [
            'ips' => ['192.168.0.1'],
            'enabled' => true,
            'data_types' => ['employees'],
            'expiration_period' => BIConnection::EXPIRATION_PERIODS[0],
        ]);

        $lastLogId = $this->getLastEventLogId();

        // older logs don't have the organization stored
        $connection->logs()->create(['event' => BIConnection::EVENT_UPDATED, 'data' => [
            'access_token_previous' => 'previous-token',
        ]]);

        $connection->resetToken();
        $connection->updateConnection(['enabled' => true, 'ips' => ['192.168.0.2']]);

        $rows = $this->assertOrganizationEventLogRows(
            ['replaced', 'replaced', 'replaced'],
            $organization,
            $organization->identity,
            ['bi_connection'],
            $lastLogId,
        );

        // the old row has the sentence of a replaced token and not of changed settings
        $this->assertSame($rows[1]['event_locale'], $rows[0]['event_locale']);
        $this->assertNotSame($rows[2]['event_locale'], $rows[0]['event_locale']);

        $this->assertStringContainsString("/organizations/$organization->id/bi-connection", $rows[0]['loggable_locale']);
    }

    /**
     * @return void
     */
    public function testIdentityProviderConnectionStateChangesAreLoggedForTheOwner(): void
    {
        Config::set('identity_providers.enabled', true);

        $organization = $this->makeEventLogOrganization(['allow_identity_providers' => true]);
        $owner = $organization->identity;
        $admin = $this->makeIdentity($this->makeUniqueEmail());
        $organization->addEmployee($admin, $organization->findEmployee($owner->address)->roles->pluck('id')->toArray());
        $lastLogId = $this->getLastEventLogId();

        $connection = $this->makeEntraConnection($organization);
        $connection->recordEvent(IdentityProviderConnection::EVENT_CONNECTION_CONNECTED, identity: $owner);

        // other events of the connection are not part of the activity log
        $connection->recordEvent(IdentityProviderConnection::EVENT_ENTRA_LOGIN_SUCCEEDED, identity: $owner);

        $proxy = $this->makeIdentityProxy($owner);
        $this->withHeaders(['Client-Type' => Implementation::FRONTEND_SPONSOR_DASHBOARD]);

        foreach (['pause', 'resume', 'disconnect'] as $action) {
            $this->apiChangeIdentityProviderConnectionStateRequest($organization, $connection, $action, $proxy)->assertSuccessful();
        }

        $rows = $this->assertOrganizationEventLogRows([
            'connection_connected',
            'connection_paused',
            'connection_resumed',
            'connection_disconnected',
        ], $organization, $owner, ['identity_provider_connection'], $lastLogId);

        $this->assertStringContainsString("/organizations/$organization->id/single-sign-on", $rows[0]['loggable_locale']);

        // only the owner of the organization can see the SSO rows
        $this->assertOrganizationEventLogRows([], $organization, $admin, ['identity_provider_connection'], $lastLogId);
    }

    /**
     * @return void
     */
    public function testMollieConnectionChangesAreLoggedAndStayVisibleAfterDelete(): void
    {
        $organization = $this->makeEventLogOrganization();
        $employee = $organization->findEmployee($organization->identity_address);
        $lastLogId = $this->getLastEventLogId();

        /** @var MollieConnection $connection */
        $connection = $organization->mollie_connections()->create([
            'organization_name' => 'Test organization',
            'connection_state' => MollieConnection::STATE_ACTIVE,
        ]);

        Event::dispatch(new MollieConnectionCreated($connection, $employee));
        Event::dispatch(new MollieConnectionCompleted($connection, $employee));
        Event::dispatch(new MollieConnectionCurrentProfileChanged($connection, $employee));
        Event::dispatch(new MollieConnectionDeleted($connection, $employee));

        $connection->delete();
        $this->assertSoftDeleted($connection);

        $rows = $this->assertOrganizationEventLogRows(
            ['created', 'completed', 'current_profile_changed', 'deleted'],
            $organization,
            $organization->identity,
            ['mollie_connection'],
            $lastLogId,
        );

        $this->assertStringContainsString("/organizations/$organization->id/payment-methods", $rows[0]['loggable_locale']);
    }

    /**
     * @return void
     */
    public function testDigidChangesAreLoggedWithoutTheValues(): void
    {
        $organization = $this->makeEventLogOrganization();
        $implementation = $this->makeTestImplementation($organization, ['name' => 'Test implementation']);
        $lastLogId = $this->getLastEventLogId();

        $data = [
            'digid_enabled' => true,
            'digid_app_id' => 'digid-app-id',
            'digid_shared_secret' => 'digid-shared-secret',
            'digid_a_select_server' => 'digid-a-select-server',
        ];

        // details added and DigiD enabled
        $this->updateDigid($implementation, $data);

        // the same values are not logged
        $this->updateDigid($implementation, $data);

        // only the details changed
        $this->updateDigid($implementation, [...$data, 'digid_shared_secret' => 'digid-new-shared-secret']);

        // only disabled
        $this->updateDigid($implementation, [
            ...$data,
            'digid_enabled' => false,
            'digid_shared_secret' => 'digid-new-shared-secret',
        ]);

        $rows = $this->assertOrganizationEventLogRows(
            ['digid_details_changed', 'digid_enabled', 'digid_details_changed', 'digid_disabled'],
            $organization,
            $organization->identity,
            ['implementation'],
            $lastLogId,
        );

        $this->assertStringContainsString('Test implementation', $rows[0]['loggable_locale']);

        $this->assertStringContainsString(
            "/organizations/$organization->id/implementations/$implementation->id/digid",
            $rows[0]['loggable_locale'],
        );

        $this->assertLogDataDoesNotContain($implementation, [
            'digid-app-id', 'digid-shared-secret', 'digid-new-shared-secret', 'digid-a-select-server',
        ]);
    }

    /**
     * @return void
     */
    public function testBackofficeChangesAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization(['backoffice_available' => true]);
        $fund = $this->makeTestFund($organization, ['name' => 'Test fund']);
        $lastLogId = $this->getLastEventLogId();

        // address added and backoffice enabled
        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => 'https://a.example.com']);

        // the same values are not logged
        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => 'https://a.example.com']);

        // only the address changed
        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => 'https://b.example.com']);

        // address removed and backoffice disabled
        $this->updateBackoffice($fund, ['backoffice_enabled' => false, 'backoffice_url' => null]);

        $rows = $this->assertOrganizationEventLogRows([
            'backoffice_api_address_added',
            'backoffice_enabled',
            'backoffice_api_address_changed',
            'backoffice_api_address_removed',
            'backoffice_disabled',
        ], $organization, $organization->identity, ['fund'], $lastLogId);

        // the rows of the address store the previous and the new address
        $this->assertSame([
            [null, 'https://a.example.com'],
            [null, null],
            ['https://a.example.com', 'https://b.example.com'],
            ['https://b.example.com', null],
            [null, null],
        ], $this->getEventLogRowsChanges($rows));

        // the key is not stored in the logs
        $this->assertLogDataDoesNotContain($fund, ['backoffice-key']);
    }

    /**
     * @return void
     */
    public function testBackofficeCertificateChangesAreLoggedWithoutTheCertificate(): void
    {
        $organization = $this->makeEventLogOrganization(['backoffice_available' => true]);
        $fund = $this->makeTestFund($organization, ['name' => 'Test fund']);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);
        $lastLogId = $this->getLastEventLogId();

        $this->updateBackoffice($fund, ['backoffice_certificate' => 'certificate-a']);

        // the same certificate is not logged
        $this->updateBackoffice($fund, ['backoffice_certificate' => 'certificate-a']);

        $this->updateBackoffice($fund, ['backoffice_certificate' => 'certificate-b']);
        $this->updateBackoffice($fund, ['backoffice_certificate' => null]);

        $events = [
            'backoffice_certificate_added',
            'backoffice_certificate_changed',
            'backoffice_certificate_removed',
        ];

        $this->assertOrganizationEventLogRows($events, $organization, $organization->identity, ['fund'], $lastLogId);
        $this->assertOrganizationEventLogRows($events, $organization, $viewer->identity, ['fund'], $lastLogId);

        $this->assertLogDataDoesNotContain($fund, ['certificate-a', 'certificate-b']);
    }

    /**
     * @return void
     */
    public function testBackofficeAddressIsHiddenFromEmployeesWhoCannotManageFunds(): void
    {
        $organization = $this->makeEventLogOrganization(['backoffice_available' => true]);
        $fund = $this->makeTestFund($organization, ['name' => 'Test fund']);
        $lastLogId = $this->getLastEventLogId();

        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);

        $manager = $this->makeTestEmployeeWithPermissions($organization, [
            Permission::VIEW_FUNDS, Permission::MANAGE_FUNDS,
        ]);

        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => 'https://a.example.com']);
        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => 'https://b.example.com']);
        $this->updateBackoffice($fund, ['backoffice_enabled' => true, 'backoffice_url' => null]);

        $events = [
            'backoffice_api_address_added',
            'backoffice_enabled',
            'backoffice_api_address_changed',
            'backoffice_api_address_removed',
        ];

        $managerRows = $this->assertOrganizationEventLogRows($events, $organization, $manager->identity, ['fund'], $lastLogId);
        $viewerRows = $this->assertOrganizationEventLogRows($events, $organization, $viewer->identity, ['fund'], $lastLogId);

        // employees who manage funds see the addresses
        $this->assertStringContainsString('https://a.example.com', $managerRows[0]['event_locale']);
        $this->assertStringContainsString('https://b.example.com', $managerRows[2]['event_locale']);
        $this->assertStringContainsString('https://b.example.com', $managerRows[3]['event_locale']);

        // other employees see the same rows without the addresses
        $this->assertStringNotContainsString('example.com', $viewerRows->pluck('event_locale')->join(' '));
    }

    /**
     * @return void
     */
    public function testConnectionLogsRequireThePermissionOfTheirType(): void
    {
        Config::set('identity_providers.enabled', true);

        $organization = $this->makeEventLogOrganization([
            'allow_bi_connection' => true,
            'allow_identity_providers' => true,
        ]);

        $implementation = $this->makeTestImplementation($organization);
        $lastLogId = $this->getLastEventLogId();

        $loggables = [
            'bank_connection' => $this->makeBankConnection($organization),
            'bi_connection' => $organization->bi_connection()->create(['access_token' => BIConnection::makeToken()]),
            'mollie_connection' => $organization->mollie_connections()->create(),
            'implementation' => $implementation,
            'identity_provider_connection' => $this->makeEntraConnection($organization),
        ];

        foreach ($loggables as $type => $loggable) {
            $loggable->logs()->create([
                'event' => Config::get("forus.event_permissions.$type.events")[0],
                'data' => [],
            ]);
        }

        $types = array_keys($loggables);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);

        // the owner sees all the types
        $this->assertSame($types, $this->getVisibleLoggableTypes($organization, $organization->identity, $types, $lastLogId));
        $this->assertSame([], $this->getVisibleLoggableTypes($organization, $viewer->identity, $types, $lastLogId));

        foreach ($types as $type) {
            $permissions = Config::get("forus.event_permissions.$type.permissions");
            $employee = $this->makeTestEmployeeWithPermissions($organization, $permissions ?: [Permission::VIEW_FUNDS]);

            // without permissions in the config only the owner can see the type
            $this->assertSame(
                $permissions ? [$type] : [],
                $this->getVisibleLoggableTypes($organization, $employee->identity, $types, $lastLogId),
            );
        }

        // rows of another organization are not visible
        $otherOrganization = $this->makeEventLogOrganization();

        $this->assertSame(
            [],
            $this->getVisibleLoggableTypes($otherOrganization, $otherOrganization->identity, $types, $lastLogId),
        );
    }

    /**
     * @return void
     */
    public function testLogLinksStayInTheDashboardOfTheUser(): void
    {
        Config::set('identity_providers.enabled', true);

        Implementation::general()->forceFill([
            'url_sponsor' => 'https://sponsor.example.com/',
            'url_provider' => 'https://provider.example.com/',
        ])->save();

        $organization = $this->makeEventLogOrganization(['allow_identity_providers' => true]);
        $lastLogId = $this->getLastEventLogId();

        // the types which are shown in the provider dashboard and the pages they link to
        $pages = [
            'employees' => 'employees',
            'organization' => 'edit',
            'mollie_connection' => 'payment-methods',
            'identity_provider_connection' => 'single-sign-on',
        ];

        $loggables = [
            'employees' => $organization->findEmployee($organization->identity_address),
            'organization' => $organization,
            'mollie_connection' => $organization->mollie_connections()->create(),
            'identity_provider_connection' => $this->makeEntraConnection($organization),
        ];

        foreach ($loggables as $type => $loggable) {
            $loggable->logs()->create([
                'event' => Config::get("forus.event_permissions.$type.events")[0],
                'data' => ['organization_id' => $organization->id],
            ]);
        }

        $hosts = [
            Implementation::FRONTEND_PROVIDER_DASHBOARD => 'https://provider.example.com',
            Implementation::FRONTEND_SPONSOR_DASHBOARD => 'https://sponsor.example.com',
        ];

        foreach ($hosts as $clientType => $host) {
            $this->withHeader('Client-Type', $clientType);

            foreach ($pages as $type => $page) {
                $rows = $this->getEventLogRows($organization, $organization->identity, [$type], $lastLogId);

                $this->assertCount(1, $rows);
                $this->assertStringContainsString("$host/organizations/$organization->id/$page", $rows[0]['loggable_locale']);
            }
        }
    }

    /**
     * @param array $organizationData
     * @return Organization
     */
    protected function makeEventLogOrganization(array $organizationData = []): Organization
    {
        return $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'name' => 'Test organization',
            ...$organizationData,
        ]);
    }

    /**
     * @param Implementation $implementation
     * @param array $data
     * @return void
     */
    protected function updateDigid(Implementation $implementation, array $data): void
    {
        $this->patchJson(
            "/api/v1/platform/organizations/$implementation->organization_id/implementations/$implementation->id/digid",
            $data,
            $this->makeApiHeaders($implementation->organization->identity),
        )->assertSuccessful();
    }

    /**
     * @param Fund $fund
     * @param array $data
     * @return void
     */
    protected function updateBackoffice(Fund $fund, array $data): void
    {
        $this->patchJson("/api/v1/platform/organizations/$fund->organization_id/funds/$fund->id/backoffice", [
            'backoffice_key' => 'backoffice-key',
            'backoffice_ineligible_policy' => 'fund_request',
            ...$data,
        ], $this->makeApiHeaders($fund->organization->identity))->assertSuccessful();
    }

    /**
     * @param Organization $organization
     * @param Identity $identity
     * @param array $types
     * @param int $afterId
     * @return array
     */
    protected function getVisibleLoggableTypes(
        Organization $organization,
        Identity $identity,
        array $types,
        int $afterId,
    ): array {
        $ids = $this->getEventLogRows($organization, $identity, $types, $afterId)->pluck('id');
        $visible = EventLog::whereIn('id', $ids)->pluck('loggable_type')->unique()->toArray();

        return array_values(array_filter($types, fn (string $type) => in_array($type, $visible, true)));
    }

    /**
     * @param Model $loggable
     * @param array $values
     * @return void
     */
    protected function assertLogDataDoesNotContain(Model $loggable, array $values): void
    {
        $data = EventLog::query()
            ->where('loggable_type', $loggable->getMorphClass())
            ->where('loggable_id', $loggable->getKey())
            ->pluck('data')
            ->toJson();

        $this->assertNotSame('[]', $data);

        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $data);
        }
    }
}
