<?php

namespace Tests\Traits;

use App\Models\BusinessType;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\FundProductLimit;
use App\Models\FundProvider;
use App\Models\FundRequest;
use App\Models\FundRequestClarification;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Models\IdentityEmail;
use App\Models\IdentityProxy;
use App\Models\Implementation;
use App\Models\Note;
use App\Models\Organization;
use App\Models\PrevalidationRequest;
use App\Models\PrevalidationRequestRecord;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductReservation;
use App\Models\ProviderMessage;
use App\Models\ReservationField;
use App\Models\Traits\HasDbTokens;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\DCP\Models\DCPOrder;
use App\Modules\DCP\Models\DCPOrderBulk;
use App\Modules\RequesterImport\Models\RequesterImportRow;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Services\BIConnectionService\Models\BIConnection;
use App\Services\DigIdService\Models\DigIdSession;
use App\Services\FileService\Models\File;
use App\Services\IdentityProviderService\Models\IdentityProviderConnection;
use App\Services\IdentityProviderService\Models\IdentityProviderMembership;
use App\Services\IdentityProviderService\Models\IdentityProviderOidcSession;
use App\Services\IdentityProviderService\Models\IdentityProviderScimCredential;
use App\Traits\DoesTesting;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;

trait MakesApiRequests
{
    use WithFaker;
    use HasDbTokens;
    use DoesTesting;
    use MakesTestProducts;
    use TestsReservations;

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @param array $query
     * @return TestResponse
     */
    public function apiGetOrganizationLogsRequest(
        Organization $organization,
        Identity|bool $identity,
        array $query,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/logs?" . http_build_query($query),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetVoucherPassDCPIdsRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes/dcp/ids",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity|bool $identity
     * @param bool $preview
     * @return TestResponse
     */
    public function apiPrepareVoucherPassDCPRequest(
        Organization $organization,
        array $data,
        Identity|bool $identity,
        bool $preview = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes/dcp/" .
            ($preview ? 'preview' : 'sync'),
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @param array $query
     * @return TestResponse
     */
    public function apiGetDCPOrdersRequest(
        Organization $organization,
        Identity|bool $identity,
        array $query = [],
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-orders?" . http_build_query($query),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param DCPOrder $order
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPOrderRequest(
        Organization $organization,
        DCPOrder $order,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-orders/$order->id",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param DCPOrder $order
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPOrderLogsRequest(
        Organization $organization,
        DCPOrder $order,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-orders/$order->id/logs",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPOrderBulksRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-order-bulks",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param DCPOrderBulk $bulk
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPOrderBulkRequest(
        Organization $organization,
        DCPOrderBulk $bulk,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-order-bulks/$bulk->id",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param DCPOrderBulk $bulk
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPOrderBulkLogsRequest(
        Organization $organization,
        DCPOrderBulk $bulk,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-order-bulks/$bulk->id/logs",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetDCPReadyCountRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-order-bulks/ready-count",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiApproveDCPOrderBulkRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/dcp-order-bulks",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetVoucherPassConfigurationRequest(
        Organization $organization,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes/configs",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetVoucherPassesRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $rows
     * @param Identity|bool $identity
     * @param bool $validate
     * @return TestResponse
     */
    public function apiStoreVoucherPassesRequest(
        Organization $organization,
        array $rows,
        Identity|bool $identity,
        bool $validate = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes/batch" .
            ($validate ? '/validate' : ''),
            ['rows' => $rows],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param VoucherPass $pass
     * @param array $data
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiUpdateVoucherPassRequest(
        Organization $organization,
        VoucherPass $pass,
        array $data,
        Identity|bool $identity,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/voucher-passes/$pass->id",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetRequesterImportSyncIdsRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports/sync/ids",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity|bool $identity
     * @param bool $preview
     * @return TestResponse
     */
    public function apiSyncRequesterImportRowsRequest(
        Organization $organization,
        array $data,
        Identity|bool $identity,
        bool $preview = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports/sync" .
            ($preview ? '/preview' : ''),
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetRequesterImportConfigurationRequest(
        Organization $organization,
        Identity|bool $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports/configs",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiGetRequesterImportRowsRequest(Organization $organization, Identity|bool $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $rows
     * @param Identity|bool $identity
     * @param bool $validate
     * @return TestResponse
     */
    public function apiStoreRequesterImportRowsRequest(
        Organization $organization,
        array $rows,
        Identity|bool $identity,
        bool $validate = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports/batch" .
            ($validate ? '/validate' : ''),
            ['rows' => $rows],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param RequesterImportRow $row
     * @param array $data
     * @param Identity|bool $identity
     * @return TestResponse
     */
    public function apiUpdateRequesterImportRowRequest(
        Organization $organization,
        RequesterImportRow $row,
        array $data,
        Identity|bool $identity,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/requester-imports/$row->id",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiGetIdentityRequest(Identity|IdentityProxy $identity): TestResponse
    {
        return $this->getJson('/api/v1/identity', $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param string $clientType
     * @param array $query
     * @return TestResponse
     */
    public function apiGetNotificationsRequest(Identity $identity, string $clientType, array $query = []): TestResponse
    {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/notifications$queryString",
            $this->makeApiHeaders($identity, ['Client-Type' => $clientType]),
        );
    }

    /**
     * @param IdentityEmail $email
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiGetIdentityEmailRequest(IdentityEmail $email, Identity|IdentityProxy $identity): TestResponse
    {
        return $this->getJson("/api/v1/identity/emails/$email->id", $this->makeApiHeaders($identity));
    }

    /**
     * @param array $data
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiStoreIdentityEmailRequest(array $data, Identity|IdentityProxy $identity): TestResponse
    {
        return $this->postJson('/api/v1/identity/emails', $data, $this->makeApiHeaders($identity));
    }

    /**
     * @param IdentityEmail $email
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiSetIdentityEmailPrimaryRequest(IdentityEmail $email, Identity|IdentityProxy $identity): TestResponse
    {
        return $this->patchJson("/api/v1/identity/emails/$email->id/primary", [], $this->makeApiHeaders($identity));
    }

    /**
     * @param IdentityEmail $email
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiDeleteIdentityEmailRequest(IdentityEmail $email, Identity|IdentityProxy $identity): TestResponse
    {
        return $this->deleteJson("/api/v1/identity/emails/$email->id", [], $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity|IdentityProxy $identity
     * @param array $headers
     * @return TestResponse
     */
    public function apiGetProfileRequest(Identity|IdentityProxy $identity, array $headers = []): TestResponse
    {
        return $this->getJson('/api/v1/platform/profile', $this->makeApiHeaders($identity, $headers));
    }

    /**
     * @param Identity $identity
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    public function apiUpdateProfileRequest(Identity $identity, array $data, array $headers = []): TestResponse
    {
        return $this->patchJson('/api/v1/platform/profile', $data, $this->makeApiHeaders($identity, $headers));
    }

    /**
     * @param Identity $identity
     * @param array $filters
     * @param array $headers
     * @return TestResponse
     */
    public function apiGetRecordTypesRequest(Identity $identity, array $filters, array $headers = []): TestResponse
    {
        return $this->getJson(
            '/api/v1/identity/record-types?' . http_build_query($filters),
            $this->makeApiHeaders($identity, $headers),
        );
    }

    /**
     * @param array $data
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiMakeOrganizationRequest(array $data, Identity|IdentityProxy $identity): TestResponse
    {
        return $this->postJson('/api/v1/platform/organizations', $data, $this->makeApiHeaders($identity));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiUpdateOrganizationReservationFieldsRequest(
        Organization $organization,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/update-reservation-fields",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiTransferOrganizationOwnershipRequest(
        Organization $organization,
        Employee $employee,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/transfer-ownership",
            ['employee_id' => $employee->id],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param array $data
     * @param Identity $identity
     * @return Organization
     */
    public function apiMakeOrganization(array $data, Identity $identity): Organization
    {
        $response = $this
            ->apiMakeOrganizationRequest([
                'name' => $this->faker->text(16),
                'iban' => $this->faker->iban('NL'),
                'email' => $this->makeUniqueEmail(),
                'phone' => '1234567890',
                'kvk' => '00000000',
                'business_type_id' => BusinessType::inRandomOrder()->first()->id,
                ...$data,
            ], $identity)
            ->assertSuccessful();

        return $identity->organizations()->findOrFail($response->json('data.id'));
    }

    /**
     * @param Implementation $implementation
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiUpdateImplementationAuthPageRequest(
        Implementation $implementation,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->patchJson(
            sprintf(
                '/api/v1/platform/organizations/%s/implementations/%s/auth-page',
                $implementation->organization_id,
                $implementation->id,
            ),
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|IdentityProxy $identity
     * @param IdentityProviderConnection|null $connection
     * @return TestResponse
     */
    public function apiGetIdentityProviderConnectionRequest(
        Organization $organization,
        Identity|IdentityProxy $identity,
        ?IdentityProviderConnection $connection = null,
    ): TestResponse {
        $url = "/api/v1/platform/organizations/$organization->id/identity-providers/entra";

        return $this->getJson(
            $connection ? "$url/connections/$connection->uid" : $url,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param IdentityProviderConnection $connection
     * @param Identity|IdentityProxy $identity
     * @param string $accountType
     * @return TestResponse
     */
    public function apiIssueIdentityProviderScimCredentialRequest(
        Organization $organization,
        IdentityProviderConnection $connection,
        Identity|IdentityProxy $identity,
        string $accountType = IdentityProviderMembership::ACCOUNT_TYPE_REQUESTER,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/identity-providers/entra/connections/$connection->uid/scim-credentials",
            ['account_type' => $accountType],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param IdentityProviderConnection $connection
     * @param IdentityProviderScimCredential $credential
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiRevokeIdentityProviderScimCredentialRequest(
        Organization $organization,
        IdentityProviderConnection $connection,
        IdentityProviderScimCredential $credential,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        $url = "/api/v1/platform/organizations/$organization->id/identity-providers/entra/connections/$connection->uid";

        return $this->deleteJson(
            "$url/scim-credentials/$credential->uid",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param IdentityProviderConnection $connection
     * @param string $token
     * @param string|null $uid
     * @param array $query
     * @return TestResponse
     */
    public function apiGetIdentityProviderScimUsersRequest(
        IdentityProviderConnection $connection,
        string $token,
        ?string $uid = null,
        array $query = [],
    ): TestResponse {
        return $this->apiIdentityProviderScimUsersRequest('GET', $connection, $token, $query, $uid);
    }

    /**
     * @param string $method
     * @param IdentityProviderConnection $connection
     * @param string $token
     * @param array $data
     * @param string|null $uid
     * @return TestResponse
     */
    public function apiIdentityProviderScimUsersRequest(
        string $method,
        IdentityProviderConnection $connection,
        string $token,
        array $data = [],
        ?string $uid = null,
    ): TestResponse {
        $url = "/api/v1/scim/$connection->uid/v2/Users" . ($uid ? "/$uid" : '');

        if ($method === 'GET' && $data) {
            $url .= '?' . http_build_query($data);
            $data = [];
        }

        $headers = $this->defaultHeaders;
        $this->flushHeaders();

        try {
            return $this->json($method, $url, $data, [
                'Accept' => 'application/scim+json',
                'Authorization' => "Bearer $token",
            ]);
        } finally {
            $this->defaultHeaders = $headers;
        }
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiGetIdentityProviderConnectionHistoryRequest(
        Organization $organization,
        array $query,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/identity-providers/entra/connections$queryString",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param IdentityProviderConnection $connection
     * @param array $query
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiGetIdentityProviderConnectionEventsRequest(
        Organization $organization,
        IdentityProviderConnection $connection,
        array $query,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/identity-providers/entra/connections/$connection->uid/events$queryString",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param IdentityProviderConnection $connection
     * @param string $action
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiChangeIdentityProviderConnectionStateRequest(
        Organization $organization,
        IdentityProviderConnection $connection,
        string $action,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/identity-providers/entra/connections/$connection->uid/$action",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiStartIdentityProviderConsentRequest(
        Organization $organization,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/identity-providers/entra/consent",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param array $query
     * @return TestResponse
     */
    public function apiIdentityProviderOidcCallbackRequest(array $query): TestResponse
    {
        return $this->get('/api/v1/platform/identity-providers/entra/oidc/callback?' . http_build_query($query));
    }

    /**
     * @param array $query
     * @return TestResponse
     */
    public function apiIdentityProviderAdminConsentCallbackRequest(array $query): TestResponse
    {
        return $this->get('/api/v1/platform/identity-providers/entra/admin-consent/callback?' . http_build_query($query));
    }

    /**
     * @param array $data
     * @return TestResponse
     */
    public function apiStartIdentityProviderLoginRequest(array $data = []): TestResponse
    {
        return $this->postJson('/api/v1/platform/identity-providers/entra/login', $data);
    }

    /**
     * @param array $data
     * @return TestResponse
     */
    public function apiExchangeIdentityProviderLoginRequest(array $data): TestResponse
    {
        return $this->postJson('/api/v1/platform/identity-providers/entra/exchange', $data);
    }

    /**
     * @param string $type
     * @param IdentityProxy|false $sourceProxy
     * @return TestResponse
     */
    public function apiCreateIdentityProxyRequest(string $type, IdentityProxy|false $sourceProxy = false): TestResponse
    {
        return $this->postJson("/api/v1/identity/proxy/$type", [], $this->makeApiHeaders($sourceProxy));
    }

    /**
     * @param string $type
     * @param array $data
     * @param IdentityProxy $sourceProxy
     * @return TestResponse
     */
    public function apiAuthorizeIdentityProxyRequest(string $type, array $data, IdentityProxy $sourceProxy): TestResponse
    {
        return $this->postJson("/api/v1/identity/proxy/authorize/$type", $data, $this->makeApiHeaders($sourceProxy));
    }

    /**
     * @param string $type
     * @param string $token
     * @return TestResponse
     */
    public function apiExchangeIdentityProxyRequest(string $type, string $token): TestResponse
    {
        return $this->getJson("/api/v1/identity/proxy/$type/exchange/$token");
    }

    /**
     * @param string $accessToken
     * @return TestResponse
     */
    public function apiCheckIdentityProxyTokenRequest(string $accessToken): TestResponse
    {
        return $this->getJson('/api/v1/identity/proxy/check-token', ['Access-Token' => $accessToken]);
    }

    /**
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiGetIdentityProviderLinksRequest(Identity|IdentityProxy $identity): TestResponse
    {
        return $this->getJson('/api/v1/platform/identity-providers/entra/links', $this->makeApiHeaders($identity));
    }

    /**
     * @param IdentityProviderConnection $connection
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiStartIdentityProviderLinkRequest(
        IdentityProviderConnection $connection,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/identity-providers/entra/connections/$connection->uid/links",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param IdentityProviderMembership $membership
     * @param Identity|IdentityProxy $identity
     * @return TestResponse
     */
    public function apiDeleteIdentityProviderLinkRequest(
        IdentityProviderMembership $membership,
        Identity|IdentityProxy $identity,
    ): TestResponse {
        return $this->deleteJson(
            "/api/v1/platform/identity-providers/entra/links/$membership->uid",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param IdentityProviderOidcSession $session
     * @param array $data
     * @param Identity|IdentityProxy|false $identity
     * @return TestResponse
     */
    public function apiCompleteIdentityProviderLinkRequest(
        IdentityProviderOidcSession $session,
        array $data,
        Identity|IdentityProxy|false $identity = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/identity-providers/entra/links/$session->uid/complete",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMakeFundRequest(Organization $organization, array $data, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/funds",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return Fund
     */
    public function apiMakeFund(Organization $organization, array $data, Identity $identity): Fund
    {
        // workaround for start date having to be at least 5 days from now
        $now = now();
        $this->travelTo($now->copy()->subDays(6));

        $response = $this
            ->apiMakeFundRequest($organization, [
                'name' => $this->faker->text(16),
                'outcome_type' => 'voucher',
                'start_date' => $now->copy()->format('Y-m-d'),
                'end_date' => $now->copy()->addYear()->format('Y-m-d'),
                ...$data,
            ], $identity)
            ->assertSuccessful();

        $this->travelBack();

        return $organization->funds()->findOrFail($response->json('data.id'));
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiApplyForFundRequest(Fund $fund, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/funds/$fund->id/apply",
            [],
            $this->makeWebshopHeaders($identity, $fund),
        );
    }

    /**
     * @param array $filters
     * @param array $headers
     * @return TestResponse
     */
    public function apiGetWebshopFundsRequest(array $filters = [], array $headers = []): TestResponse
    {
        return $this->getJson('/api/v1/platform/funds?' . http_build_query($filters), $headers);
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetOrganizationFundRequest(Fund $fund, Identity $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$fund->organization_id/funds/$fund->id",
            $this->makeApiHeaders($identity, ['Client-Type' => Implementation::FRONTEND_SPONSOR_DASHBOARD]),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity $identity
     * @param array $filters
     * @return TestResponse
     */
    public function apiGetOrganizationFundsRequest(
        Organization $organization,
        Identity $identity,
        array $filters = [],
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/funds?" . http_build_query($filters),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetProfileVoucherCandidateIdsRequest(
        Organization $organization,
        Identity $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/vouchers/from-profiles/ids",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @param bool $preview
     * @return TestResponse
     */
    public function apiStoreVouchersFromProfilesRequest(
        Organization $organization,
        array $data,
        Identity $identity,
        bool $preview = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/vouchers/from-profiles" .
            ($preview ? '/preview' : ''),
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Implementation $implementation
     * @param array $data
     * @return TestResponse
     */
    public function apiCalculatePreCheckRequest(Implementation $implementation, array $data): TestResponse
    {
        return $this->postJson('/api/v1/platform/pre-checks/calculate', $data, $this->makeApiHeaders(false, [
            'Client-Type' => Implementation::FRONTEND_WEBSHOP,
            'Client-Key' => $implementation->key,
        ]));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiExportOrganizationFinancesRequest(
        Organization $organization,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/finances-overview-export?" . http_build_query($data),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiCheckFundRequest(Fund $fund, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/funds/$fund->id/check",
            [],
            $this->makeWebshopHeaders($identity, $fund),
        );
    }

    /**
     * @param Fund $fund
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiRedeemFundRequest(Fund $fund, array $data, Identity $identity): TestResponse
    {
        return $this->postJson('/api/v1/platform/funds/redeem', $data, $this->makeWebshopHeaders($identity, $fund));
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetFundProductLimitsRequest(
        Organization $organization,
        array $query,
        Identity $identity,
    ): TestResponse {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-product-limits$queryString",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param FundProductLimit $fundProductLimit
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetFundProductLimitRequest(
        Organization $organization,
        FundProductLimit $fundProductLimit,
        Identity $identity,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-product-limits/$fundProductLimit->id",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMakeFundProductLimitRequest(
        Organization $organization,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-product-limits",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param FundProductLimit $fundProductLimit
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiUpdateFundProductLimitRequest(
        Organization $organization,
        FundProductLimit $fundProductLimit,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-product-limits/$fundProductLimit->id",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param FundProductLimit $fundProductLimit
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiDeleteFundProductLimitRequest(
        Organization $organization,
        FundProductLimit $fundProductLimit,
        Identity $identity,
    ): TestResponse {
        return $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/fund-product-limits/$fundProductLimit->id",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Product $product
     * @param Identity|IdentityProxy $identity
     * @param array $headers
     * @return TestResponse
     */
    public function apiGetProductRequest(
        Product $product,
        Identity|IdentityProxy $identity,
        array $headers = [],
    ): TestResponse {
        return $this->getJson("/api/v1/platform/products/$product->id", $this->makeApiHeaders($identity, $headers));
    }

    /**
     * @param FundProvider $fundProvider
     * @param array $query
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetSponsorFundProviderProductsRequest(
        FundProvider $fundProvider,
        array $query,
        Identity $identity,
    ): TestResponse {
        $url = $this->sponsorFundProviderProductsUrl($fundProvider);
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson($url . $queryString, $this->makeApiHeaders($identity, ['Client-Type' => 'sponsor']));
    }

    /**
     * @param FundProvider $fundProvider
     * @param Product $product
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetSponsorFundProviderProductRequest(
        FundProvider $fundProvider,
        Product $product,
        Identity $identity,
    ): TestResponse {
        $url = $this->sponsorFundProviderProductsUrl($fundProvider);

        return $this->getJson("$url/$product->id", $this->makeApiHeaders($identity, ['Client-Type' => 'sponsor']));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMakeProductRequest(Organization $organization, array $data, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/products",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return Product
     */
    public function apiMakeProduct(Organization $organization, array $data, Identity $identity): Product
    {
        $response = $this
            ->apiMakeProductRequest($organization, [
                'name' => $this->faker->text(16),
                'description' => $this->faker->text(512),
                'price_type' => 'regular',
                'price' => '10',
                'product_category_id' => ProductCategory::inRandomOrder()->first()->id,
                'total_amount' => 10,
                ...$data,
            ], $identity)
            ->assertSuccessful();

        return $organization->products()->findOrFail($response->json('data.id'));
    }

    /**
     * @param Organization $organization
     * @param Product $product
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiDeleteProductRequest(Organization $organization, Product $product, Identity $identity): TestResponse
    {
        return $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/products/$product->id",
            [],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Product $product
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiDeleteProduct(Organization $organization, Product $product, Identity $identity): TestResponse
    {
        return $this
            ->apiDeleteProductRequest($organization, $product, $identity)
            ->assertSuccessful();
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiApplyProviderToFundRequest(Organization $organization, Fund $fund, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/provider/funds",
            ['fund_id' => $fund->id],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param Identity $identity
     * @return FundProvider
     */
    public function apiApplyProviderToFund(Organization $organization, Fund $fund, Identity $identity): FundProvider
    {
        $response = $this
            ->apiApplyProviderToFundRequest($organization, $fund, $identity)
            ->assertSuccessful();

        return $organization->fund_providers()->findOrFail($response->json('data.id'));
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param array $data
     * @param Identity $identity
     * @param bool $validate
     * @return TestResponse
     */
    public function apiMakeVoucherAsSponsorRequest(
        Organization $organization,
        Fund $fund,
        array $data,
        Identity $identity,
        bool $validate = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/vouchers" . ($validate ? '/validate' : ''),
            ['fund_id' => $fund->id, 'amount' => '1000', ...$data],
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param array $data
     * @param Identity $identity
     * @return Voucher
     */
    public function apiMakeVoucherAsSponsor(Organization $organization, Fund $fund, array $data, Identity $identity): Voucher
    {
        $response = $this
            ->apiMakeVoucherAsSponsorRequest($organization, $fund, $data, $identity)
            ->assertSuccessful();

        return Voucher::where('id', $response->json('data.id'))->firstOrFail();
    }

    /**
     * @param Organization $organization
     * @param FundProvider $fundProvider
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiUpdateFundProviderRequest(
        Organization $organization,
        FundProvider $fundProvider,
        array $data,
        Identity $identity
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/funds/$fundProvider->fund_id/providers/$fundProvider->id",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param FundProvider $fundProvider
     * @param array $data
     * @param Identity $identity
     * @return FundProvider
     */
    public function apiUpdateFundProvider(
        Organization $organization,
        FundProvider $fundProvider,
        array $data,
        Identity $identity
    ): FundProvider {
        $response = $this
            ->apiUpdateFundProviderRequest($organization, $fundProvider, $data, $identity)
            ->assertSuccessful();

        return FundProvider::findOrFail($response->json('data.id'));
    }

    /**
     * @param Voucher $voucher
     * @param Identity $identity
     * @param string|null $scanCode
     * @return TestResponse
     */
    public function apiMeAppVoucherAsProviderRequest(
        Voucher $voucher,
        Identity $identity,
        ?string $scanCode = null,
    ): TestResponse {
        return $this->getJson(
            '/api/v1/platform/provider/vouchers/' . ($scanCode ?? $voucher->address),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Voucher $voucher
     * @param Identity $identity
     * @return FundProvider
     */
    public function apiMeAppVoucherAsProvider(
        Voucher $voucher,
        Identity $identity
    ): FundProvider {
        $response = $this
            ->apiMeAppVoucherAsProviderRequest($voucher, $identity)
            ->assertSuccessful();

        return FundProvider::findOrFail($response->json('data.id'));
    }

    /**
     * @param Voucher|string $voucher
     * @param Identity $identity
     * @param array $query
     * @return TestResponse
     */
    public function apiMeAppVoucherProductsAsProviderRequest(
        Voucher|string $voucher,
        Identity $identity,
        array $query = [],
    ): TestResponse {
        $address = $voucher instanceof Voucher ? $voucher->address : $voucher;
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/provider/vouchers/$address/products$queryString",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Voucher $voucher
     * @param Identity $identity
     * @return FundProvider
     */
    public function apiMeAppVoucherProductsAsProvider(
        Voucher $voucher,
        Identity $identity
    ): FundProvider {
        $response = $this
            ->apiMeAppVoucherProductsAsProviderRequest($voucher, $identity)
            ->assertSuccessful();

        return FundProvider::findOrFail($response->json('data.id'));
    }

    /**
     * @param Voucher $voucher
     * @param Organization $organization
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMeAppVoucherProductVouchersAsProviderRequest(
        Voucher $voucher,
        Organization $organization,
        Identity $identity
    ): TestResponse {
        $address = $voucher->address;

        return $this->getJson(
            "/api/v1/platform/provider/vouchers/$address/product-vouchers?organization_id=$organization->id",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Voucher $voucher
     * @param Organization $organization
     * @param Identity $identity
     * @return FundProvider
     */
    public function apiMeAppVoucherProductVouchersAsProvider(
        Voucher $voucher,
        Organization $organization,
        Identity $identity
    ): FundProvider {
        $response = $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($voucher, $organization, $identity)
            ->assertSuccessful();

        return FundProvider::findOrFail($response->json('data.id'));
    }

    /**
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMakeProductReservationRequest(
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->apiStoreProductReservationRequest($data, $this->makeApiHeaders($identity));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiMakeProductReservationAsProviderRequest(
        Organization $organization,
        array $data,
        Identity $identity,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/product-reservations",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param array $data
     * @param Identity $identity
     * @return ProductReservation
     */
    public function apiMakeProductReservation(
        array $data,
        Identity $identity
    ): ProductReservation {
        $response = $this
            ->apiMakeProductReservationRequest($data, $identity)
            ->assertSuccessful();

        return ProductReservation::findOrFail($response->json('data.id'));
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiCancelProductReservationRequest(
        ProductReservation $reservation,
        Identity $identity,
    ): TestResponse {
        return $this->apiCancelWebshopReservationRequest($reservation, $this->makeApiHeaders($identity));
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    public function apiAcceptProductReservationByProviderRequest(
        ProductReservation $reservation,
        Identity $identity,
        array $data = [],
    ): TestResponse {
        return $this->postJson(
            $this->apiProductReservationProviderUrl($reservation) . '/accept',
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @return ProductReservation
     */
    public function apiCancelProductReservation(
        ProductReservation $reservation,
        Identity $identity,
    ): ProductReservation {
        $response = $this
            ->apiCancelProductReservationRequest($reservation, $identity)
            ->assertSuccessful();

        return ProductReservation::findOrFail($response->json('data.id'));
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    public function apiCancelProductReservationByProviderRequest(
        ProductReservation $reservation,
        Identity $identity,
        array $data = [],
    ): TestResponse {
        return $this->postJson(
            $this->apiProductReservationProviderUrl($reservation) . '/reject',
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @param array $data
     * @return ProductReservation
     */
    public function apiCancelReservationByProvider(
        ProductReservation $reservation,
        Identity $identity,
        array $data = [],
    ): ProductReservation {
        $response = $this
            ->apiCancelProductReservationByProviderRequest($reservation, $identity, $data)
            ->assertSuccessful();

        return ProductReservation::findOrFail($response->json('data.id'));
    }

    /**
     * @param Organization $organization
     * @param ProductReservation $reservation
     * @param ReservationField $field
     * @param array $data
     * @return TestResponse
     */
    public function apiUpdateProductReservationFieldByProviderRequest(
        Organization $organization,
        ProductReservation $reservation,
        ReservationField $field,
        array $data = [],
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/product-reservations/$reservation->id/fields/$field->id",
            $data,
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param ProductReservation $reservation
     * @param ReservationField $field
     * @param array $data
     * @return ProductReservation
     */
    public function apiUpdateProductReservationFieldByProvider(
        Organization $organization,
        ProductReservation $reservation,
        ReservationField $field,
        array $data = [],
    ): ProductReservation {
        $response = $this
            ->apiUpdateProductReservationFieldByProviderRequest($organization, $reservation, $field, $data)
            ->assertSuccessful();

        return ProductReservation::findOrFail($response->json('data.id'));
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetProductReservationByProviderRequest(
        ProductReservation $reservation,
        Identity $identity,
    ): TestResponse {
        return $this->getJson(
            $this->apiProductReservationProviderUrl($reservation),
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiGetProductReservationProviderMessagesRequest(
        ProductReservation $reservation,
        Identity $identity,
    ): TestResponse {
        return $this->getJson(
            $this->apiProductReservationProviderUrl($reservation) . '/provider-messages',
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param ProductReservation $reservation
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    public function apiStoreProductReservationProviderMessageRequest(
        ProductReservation $reservation,
        Identity $identity,
        array $data,
    ): TestResponse {
        return $this->postJson(
            $this->apiProductReservationProviderUrl($reservation) . '/provider-messages',
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param ProductReservation $reservation
     * @param ProviderMessage $message
     * @param Identity $identity
     * @return TestResponse
     */
    public function apiExportProductReservationProviderMessageRequest(
        ProductReservation $reservation,
        ProviderMessage $message,
        Identity $identity,
    ): TestResponse {
        return $this->get(
            $this->apiProductReservationProviderUrl($reservation) . "/provider-messages/$message->id/export",
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @return TestResponse
     */
    public function apiGetProductReservationsByProviderRequest(
        Organization $organization,
        array $query = [],
    ): TestResponse {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/product-reservations$queryString",
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param string|null $primaryKey
     * @return TestResponse
     */
    public function apiMakePrevalidationForTestCriteriaRequest(
        Organization $organization,
        Fund $fund,
        ?string $primaryKey = null,
    ): TestResponse {
        return $this->apiMakeStorePrevalidationRequest($organization, $fund, [
            $this->makeRequestCriterionValue($fund, 'test_bool', 'Ja'),
            $this->makeRequestCriterionValue($fund, 'test_iban', fake()->iban()),
            $this->makeRequestCriterionValue($fund, 'test_date', '01-01-2010'),
            $this->makeRequestCriterionValue($fund, 'test_email', fake()->email()),
            $this->makeRequestCriterionValue($fund, 'test_string', 'lorem_ipsum'),
            $this->makeRequestCriterionValue($fund, 'test_string_any', 'ipsum_lorem'),
            $this->makeRequestCriterionValue($fund, 'test_number', 7),
            $this->makeRequestCriterionValue($fund, 'test_select', 'foo'),
            $this->makeRequestCriterionValue($fund, 'test_select_number', 2),
        ], [
            $fund->fund_config->csv_primary_key => $primaryKey ?: token_generator()->generate(32),
        ]);
    }

    /**
     * @param Organization $organization
     * @param string $ip
     * @param array $dataTypes
     * @return string
     */
    protected function createBiConnectionToken(Organization $organization, string $ip, array $dataTypes): string
    {
        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($organization->identity), [
            'Client-Type' => 'sponsor',
        ]);

        $response = $this->postJson("/api/v1/platform/organizations/$organization->id/bi-connection", [
            'ips' => [$ip],
            'enabled' => true,
            'data_types' => $dataTypes,
            'expiration_period' => BIConnection::EXPIRATION_PERIODS[0],
        ], $apiHeaders);

        $response->assertSuccessful();

        return $response->json('data.access_token');
    }

    /**
     * @param string $token
     * @return TestResponse
     */
    protected function getBiExportResponse(string $token): TestResponse
    {
        return $this->getJson('/api/v1/bi/export', [BIConnection::AUTH_TYPE_HEADER_NAME => $token]);
    }

    /**
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiExportFundRequestsRequest(Employee $employee): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$employee->organization_id/fund-requests/export?data_format=csv",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Fund $fund
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiGetFundPrefillsRequest(Fund $fund, Identity $identity): TestResponse
    {
        return $this->getJson("/api/v1/platform/funds/$fund->id/prefills", $this->makeWebshopHeaders($identity, $fund));
    }

    /**
     * @param int $productId
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetReservationOptionsRequest(int $productId, array $headers): TestResponse
    {
        return $this->getJson("/api/v1/platform/products/$productId/reservation-options", $headers);
    }

    /**
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    protected function apiValidateReservationFieldsRequest(array $data, array $headers): TestResponse
    {
        return $this->postJson('/api/v1/platform/product-reservations/validate-fields', $data, $headers);
    }

    /**
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    protected function apiValidateReservationAddressRequest(array $data, array $headers): TestResponse
    {
        return $this->postJson('/api/v1/platform/product-reservations/validate-address', $data, $headers);
    }

    /**
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    protected function apiStoreProductReservationRequest(array $data, array $headers): TestResponse
    {
        return $this->postJson('/api/v1/platform/product-reservations', $data, $headers);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetWebshopReservationsRequest(array $headers): TestResponse
    {
        return $this->getJson('/api/v1/platform/product-reservations', $headers);
    }

    /**
     * @param ProductReservation $reservation
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetWebshopReservationRequest(ProductReservation $reservation, array $headers): TestResponse
    {
        return $this->getJson("/api/v1/platform/product-reservations/$reservation->id", $headers);
    }

    /**
     * @param ProductReservation $reservation
     * @param array $headers
     * @return TestResponse
     */
    protected function apiCancelWebshopReservationRequest(ProductReservation $reservation, array $headers): TestResponse
    {
        return $this->postJson("/api/v1/platform/product-reservations/$reservation->id/cancel", [], $headers);
    }

    /**
     * @param ProductReservation $reservation
     * @param array $headers
     * @return TestResponse
     */
    protected function apiResumeWebshopReservationPayment(ProductReservation $reservation, array $headers): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/product-reservations/$reservation->id/extra-payment/checkout",
            [],
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetWebshopPassReservationsRequest(VoucherPass $pass, array $headers): TestResponse
    {
        return $this->getJson("/api/v1/platform/voucher-passes/$pass->id/reservations", $headers);
    }

    /**
     * @param Identity|IdentityProxy|false $actor
     * @return array
     */
    protected function makeProviderDashboardHeaders(Identity|IdentityProxy|false $actor = false): array
    {
        return $this->makeApiHeaders($actor, [
            'Client-Type' => Implementation::FRONTEND_PROVIDER_DASHBOARD,
            'Client-Key' => Implementation::KEY_GENERAL,
        ]);
    }

    /**
     * @param array $headers
     * @param Organization|null $organization
     * @return TestResponse
     */
    protected function apiGetDashboardOrganizations(array $headers, ?Organization $organization = null): TestResponse
    {
        $url = '/api/v1/platform/organizations';

        return $this->getJson($organization ? "$url/$organization->id" : $url, $headers);
    }

    /**
     * @param string $code
     * @param array $headers
     * @param array $query
     * @param string $path
     * @return TestResponse
     */
    protected function apiGetDashboardPass(
        string $code,
        array $headers,
        array $query = [],
        string $path = '',
    ): TestResponse {
        $url = "/api/v1/platform/provider/voucher-passes/$code$path";

        return $this->getJson($url . '?' . http_build_query($query), $headers);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiStoreDashboardPassPayment(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->postJson("/api/v1/platform/provider/voucher-passes/$pass->code/transactions", $data, $headers);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetDashboardPaymentMethods(array $headers): TestResponse
    {
        return $this->getJson('/api/v1/platform/provider/payment-methods', $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetPlatformProductCategories(array $headers, array $query): TestResponse
    {
        return $this->getJson('/api/v1/platform/product-categories?' . http_build_query($query), $headers);
    }

    /**
     * @param Identity|IdentityProxy|false $actor
     * @param string $clientType
     * @return array
     */
    protected function makeProviderAppHeaders(
        Identity|IdentityProxy|false $actor = false,
        string $clientType = Implementation::ME_APP_PROVIDER_ANDROID,
    ): array {
        return $this->makeApiHeaders($actor, [
            'Client-Type' => $clientType,
            'Client-Key' => Implementation::KEY_GENERAL,
            'Client-Version' => '1',
        ]);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetProviderOrganizations(array $headers): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.organizations.index'), $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetProviderTransactions(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.transactions.index', $query), $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetProviderProductCategories(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.product-categories.index', $query), $headers);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetProviderPaymentMethods(array $headers): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.payment-methods.index'), $headers);
    }

    /**
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiStartProviderEmailLogin(array $headers, array $data): TestResponse
    {
        return $this->postJson(route('mobile.provider.v1.identity.store'), $data, $headers);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetProviderIdentity(array $headers): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.identity.show'), $headers);
    }

    /**
     * @param array $headers
     * @return TestResponse
     */
    protected function apiLogoutProvider(array $headers): TestResponse
    {
        return $this->deleteJson(route('mobile.provider.v1.identity.proxy.destroy'), [], $headers);
    }

    /**
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiRegisterProviderPushToken(array $headers, array $data): TestResponse
    {
        return $this->postJson(route('mobile.provider.v1.devices.register-push'), $data, $headers);
    }

    /**
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiDeleteProviderPushToken(array $headers, array $data): TestResponse
    {
        return $this->deleteJson(route('mobile.provider.v1.devices.delete-push'), $data, $headers);
    }

    /**
     * @return TestResponse
     */
    protected function apiGetProviderStatus(): TestResponse
    {
        return $this->getJson(route('mobile.provider.v1.status'));
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderVoucherScan(string $credential, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.vouchers.show', ['voucher_address_or_physical_code' => $credential, ...$data]),
            $headers,
        );
    }

    /**
     * @param string $credential
     * @param int $reservationId
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiQuoteProviderVoucherReservation(
        string $credential,
        int $reservationId,
        array $headers,
        array $data,
    ): TestResponse {
        return $this->getJson(route('mobile.provider.v1.vouchers.reservations.quote', [
            'voucher_address_or_physical_code' => $credential,
            'reservation_id' => $reservationId,
            ...$data,
        ]), $headers);
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderVoucherReservations(string $credential, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.vouchers.reservations.index', [
                'voucher_address_or_physical_code' => $credential,
                ...$data,
            ]),
            $headers,
        );
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderVoucherProducts(string $credential, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.vouchers.products.index', [
                'voucher_address_or_physical_code' => $credential,
                ...$data,
            ]),
            $headers,
        );
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @param Product $product
     * @return TestResponse
     */
    protected function apiGetProviderVoucherProductQuote(
        string $credential,
        array $headers,
        array $data,
        Product $product,
    ): TestResponse {
        return $this->getJson(
            route('mobile.provider.v1.vouchers.products.quote', [
                'voucher_address_or_physical_code' => $credential,
                'product_id' => $product->id,
                ...$data,
            ]),
            $headers,
        );
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiStoreProviderVoucherPayment(string $credential, array $headers, array $data): TestResponse
    {
        return $this->postJson(
            route('mobile.provider.v1.vouchers.transactions.store', [
                'voucher_address_or_physical_code' => $credential,
            ]),
            $data,
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderPassScan(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.voucher-passes.show', ['pass_code' => $pass->code, ...$data]),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderPassBudgetVouchers(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.voucher-passes.budget-vouchers.index', ['pass_code' => $pass->code, ...$data]),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param int $reservationId
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiQuoteProviderPassReservation(
        VoucherPass $pass,
        int $reservationId,
        array $headers,
        array $data,
    ): TestResponse {
        return $this->getJson(route('mobile.provider.v1.voucher-passes.reservations.quote', [
            'pass_code' => $pass->code,
            'reservation_id' => $reservationId,
            ...$data,
        ]), $headers);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderPassReservations(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.voucher-passes.reservations.index', ['pass_code' => $pass->code, ...$data]),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiGetProviderPassProducts(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->getJson(
            route('mobile.provider.v1.voucher-passes.products.index', ['pass_code' => $pass->code, ...$data]),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @param Product $product
     * @return TestResponse
     */
    protected function apiGetProviderPassProductVoucherChoices(
        VoucherPass $pass,
        array $headers,
        array $data,
        Product $product,
    ): TestResponse {
        return $this->getJson(
            route('mobile.provider.v1.voucher-passes.products.vouchers.index', [
                'pass_code' => $pass->code,
                'product_id' => $product->id,
                ...$data,
            ]),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiStoreProviderPassPayment(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        return $this->postJson(
            route('mobile.provider.v1.voucher-passes.transactions.store', ['pass_code' => $pass->code]),
            $data,
            $headers,
        );
    }

    /**
     * @param array $headers
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetWebshopPassesRequest(array $headers, array $filters = []): TestResponse
    {
        return $this->getJson('/api/v1/platform/voucher-passes?' . http_build_query($filters), $headers);
    }

    /**
     * @param Identity $identity
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetRequesterAppPassesRequest(Identity $identity, array $filters = []): TestResponse
    {
        return $this->getJson(
            route('mobile.requester.v1.voucher-passes.index', $filters),
            $this->makeRequesterAppHeaders($identity),
        );
    }

    /**
     * @param VoucherPass $pass
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiGetRequesterAppPassRequest(VoucherPass $pass, Identity $identity): TestResponse
    {
        return $this->getJson(
            route('mobile.requester.v1.voucher-passes.show', $pass),
            $this->makeRequesterAppHeaders($identity),
        );
    }

    /**
     * @param VoucherPass $pass
     * @param Identity $identity
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetRequesterAppPassVouchersRequest(
        VoucherPass $pass,
        Identity $identity,
        array $filters = [],
    ): TestResponse {
        return $this->getJson(
            route('mobile.requester.v1.voucher-passes.vouchers', ['voucherPass' => $pass, ...$filters]),
            $this->makeRequesterAppHeaders($identity),
        );
    }

    /**
     * @param VoucherPass $pass
     * @param Identity $identity
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetRequesterAppPassTransactionsRequest(
        VoucherPass $pass,
        Identity $identity,
        array $filters = [],
    ): TestResponse {
        return $this->getJson(
            route('mobile.requester.v1.voucher-passes.transactions', ['voucherPass' => $pass, ...$filters]),
            $this->makeRequesterAppHeaders($identity),
        );
    }

    /**
     * @param Voucher $voucher
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiGetRequesterAppVoucherRequest(Voucher $voucher, Identity $identity): TestResponse
    {
        return $this->getJson(
            route('mobile.requester.v1.vouchers.show', $voucher->number),
            $this->makeRequesterAppHeaders($identity),
        );
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetRequesterAppVouchers(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.vouchers.index', $query), $headers);
    }

    /**
     * @param Voucher $voucher
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetRequesterAppVoucherHistory(Voucher $voucher, array $headers): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.vouchers.transactions', $voucher->number), $headers);
    }

    /**
     * @param Voucher $voucher
     * @param array $headers
     * @return TestResponse
     */
    protected function apiEmailRequesterAppVoucher(Voucher $voucher, array $headers): TestResponse
    {
        return $this->postJson(route('mobile.requester.v1.vouchers.send-email', $voucher->number), [], $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetRequesterAppProducts(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.products.index', $query), $headers);
    }

    /**
     * @param Product $product
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetRequesterAppProduct(Product $product, array $headers): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.products.show', $product->id), $headers);
    }

    /**
     * @param Product $product
     * @param array $headers
     * @return TestResponse
     */
    protected function apiBookmarkRequesterAppProduct(Product $product, array $headers): TestResponse
    {
        return $this->postJson(route('mobile.requester.v1.products.bookmark', $product->id), [], $headers);
    }

    /**
     * @param Product $product
     * @param array $headers
     * @return TestResponse
     */
    protected function apiRemoveRequesterAppBookmark(Product $product, array $headers): TestResponse
    {
        return $this->deleteJson(route('mobile.requester.v1.products.remove-bookmark', $product->id), [], $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetRequesterAppFunds(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.funds.index', $query), $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetRequesterAppProviders(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.providers.index', $query), $headers);
    }

    /**
     * @param array $headers
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetRequesterAppCategories(array $headers, array $query): TestResponse
    {
        return $this->getJson(route('mobile.requester.v1.product-categories.index', $query), $headers);
    }

    /**
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function apiStartRequesterEmailLogin(array $headers, array $data): TestResponse
    {
        return $this->postJson(route('mobile.requester.v1.identity.store'), $data, $headers);
    }

    /**
     * @param string $app
     * @param array $headers
     * @param string|null $comment
     * @return TestResponse
     */
    protected function apiStoreMobileIdentityDeletionRequest(string $app, array $headers, ?string $comment): TestResponse
    {
        $url = match ($app) {
            'requester' => route('mobile.requester.v1.identity.deletion-requests.store'),
            'provider' => route('mobile.provider.v1.identity.deletion-requests.store'),
        };

        return $comment === null
            ? $this->post($url, [], $headers)
            : $this->postJson($url, ['comment' => $comment], $headers);
    }

    /**
     * @param Identity|false $identity
     * @return array
     */
    protected function makeRequesterAppHeaders(Identity|false $identity = false): array
    {
        return $this->makeApiHeaders($identity, [
            'Client-Type' => Implementation::ME_APP_REQUESTER_ANDROID,
            'Client-Key' => Implementation::KEY_GENERAL,
            'Client-Version' => '1',
        ]);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetWebshopPassRequest(VoucherPass $pass, array $headers): TestResponse
    {
        return $this->getJson("/api/v1/platform/voucher-passes/$pass->id", $headers);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param bool $deactivated
     * @return TestResponse
     */
    protected function apiUpdateWebshopPassDeactivation(
        VoucherPass $pass,
        array $headers,
        bool $deactivated,
    ): TestResponse {
        return $this->patchJson("/api/v1/platform/voucher-passes/$pass->id/owner-deactivation", [
            'deactivated_by_owner' => $deactivated,
        ], $headers);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetWebshopPassVouchersRequest(
        VoucherPass $pass,
        array $headers,
        array $filters = [],
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/voucher-passes/$pass->id/vouchers?" . http_build_query($filters),
            $headers,
        );
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetWebshopPassTransactionsRequest(
        VoucherPass $pass,
        array $headers,
        array $filters = [],
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/voucher-passes/$pass->id/transactions?" . http_build_query($filters),
            $headers,
        );
    }

    /**
     * @param array $headers
     * @param array $filters
     * @return TestResponse
     */
    protected function apiGetWebshopVouchersRequest(array $headers, array $filters = []): TestResponse
    {
        return $this->getJson('/api/v1/platform/vouchers?' . http_build_query($filters), $headers);
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    protected function apiUpdateFundRequest(
        Organization $organization,
        Fund $fund,
        Identity $identity,
        array $data = [],
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/funds/$fund->id",
            $data,
            $this->makeApiHeaders($identity),
        );
    }

    /**
     * @param int $organizationId
     * @param int $identityId
     * @param Identity $authIdentity
     * @return TestResponse
     */
    protected function apiViewIdentityRequest(int $organizationId, int $identityId, Identity $authIdentity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organizationId/sponsor/identities/$identityId",
            $this->makeApiHeaders($authIdentity),
        );
    }

    /**
     * @param int $organizationId
     * @param Identity $authIdentity
     * @param array $query
     * @return TestResponse
     */
    protected function apiListIdentitiesRequest(int $organizationId, Identity $authIdentity, array $query = []): TestResponse
    {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organizationId/sponsor/identities$queryString",
            $this->makeApiHeaders($authIdentity),
        );
    }

    /**
     * @param int $organizationId
     * @param Identity $authIdentity
     * @param array $query
     * @return TestResponse
     */
    protected function apiExportIdentitiesRequest(int $organizationId, Identity $authIdentity, array $query = []): TestResponse
    {
        $queryString = http_build_query(['data_format' => 'csv', ...$query]);

        return $this->get(
            "/api/v1/platform/organizations/$organizationId/sponsor/identities/export?$queryString",
            $this->makeApiHeaders($authIdentity),
        );
    }

    /**
     * @param int $organizationId
     * @param Identity $authIdentity
     * @return TestResponse
     */
    protected function apiGetIdentitiesExportFieldsRequest(int $organizationId, Identity $authIdentity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$organizationId/sponsor/identities/export-fields",
            $this->makeApiHeaders($authIdentity),
        );
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @return array
     */
    protected function makeWebshopHeaders(Identity $identity, Fund $fund): array
    {
        return $this->makeApiHeaders($identity, [
            'Client-Type' => 'webshop',
            'Client-Key' => $fund->getImplementation()->key,
        ]);
    }

    /**
     * @param string $transport
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    protected function apiCompleteDigIdRequest(string $transport, array $data, array $headers = []): TestResponse
    {
        return $this->postJson("/api/v1/platform/$transport/complete", $data, $headers);
    }

    /**
     * @param DigIdSession $session
     * @param array $data
     * @param array $headers
     * @return TestResponse
     */
    protected function apiResolveDigIdRequest(
        DigIdSession $session,
        array $data = [],
        array $headers = [],
    ): TestResponse {
        $url = $session->isConnectionTypeTvs()
            ? '/api/v1/platform/tvs/resolve'
            : "/api/v1/platform/digid/$session->session_uid/resolve";

        return $this->getJson($url . ($data ? '?' . http_build_query($data) : ''), $headers);
    }

    /**
     * @param ProductReservation $reservation
     * @return string
     */
    protected function apiProductReservationProviderUrl(ProductReservation $reservation): string
    {
        return sprintf(
            '/api/v1/platform/organizations/%d/product-reservations/%d',
            $reservation->product->organization_id,
            $reservation->id,
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return Employee|null
     */
    protected function apiMakeEmployee(Organization $organization, array $data, Identity $identity): ?Employee
    {
        $response = $this
            ->apiMakeEmployeeRequest($organization, $data, $identity)
            ->assertSuccessful();

        return $organization->employees()->findOrFail($response->json('data.id'));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiMakeEmployeeRequest(Organization $organization, array $data, Identity $identity): TestResponse
    {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/employees",
            $data,
            $this->makeApiHeaders($identity)
        );
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param array $data
     * @param bool $validate
     * @param array $headers
     * @return TestResponse
     */
    protected function apiMakeFundRequestRequest(
        Identity $identity,
        Fund $fund,
        array $data,
        bool $validate,
        array $headers = []
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/funds/$fund->id/requests" . ($validate ? '/validate' : ''),
            $data,
            $this->makeApiHeaders($this->makeIdentityProxy($identity), $headers),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiGetWebshopFundRequestDetail(FundRequest $fundRequest, Identity $identity): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/funds/$fundRequest->fund_id/requests/$fundRequest->id",
            $this->makeWebshopHeaders($identity, $fundRequest->fund),
        );
    }

    /**
     * @param FundRequestRecord $record
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiGetWebshopFundRequestRecord(FundRequestRecord $record, Identity $identity): TestResponse
    {
        $fund = $record->fund_request->fund;

        return $this->getJson(
            "/api/v1/platform/funds/$fund->id/requests/$record->fund_request_id/records/$record->id",
            $this->makeWebshopHeaders($identity, $fund),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestFormulaRequest(FundRequest $fundRequest, Employee $employee): TestResponse
    {
        $organization = $fundRequest->fund->organization;

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/formula",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestApproveRequest(
        FundRequest $fundRequest,
        Employee $employee,
        array $data = [],
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/approve",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestHouseholdPreviewRequest(
        FundRequest $fundRequest,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/household-preview",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestHouseholdApproveRequest(
        FundRequest $fundRequest,
        Employee $employee,
        array $data,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/household-approve",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestProfileCopyPreviewRequest(
        FundRequest $fundRequest,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/profile-copy-preview",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param array $data
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestDisregardRequest(
        FundRequest $fundRequest,
        array $data,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/disregard",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestDisregardUndoRequest(
        FundRequest $fundRequest,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/disregard-undo",
            [],
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetFundRequestsRequest(
        Organization $organization,
        Employee $employee,
        array $query,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests?" . http_build_query($query),
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param FundRequest $fundRequest
     * @return TestResponse
     */
    protected function apiGetFundRequestRequest(
        Organization $organization,
        Employee $employee,
        FundRequest $fundRequest,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param FundRequest $fundRequest
     * @return TestResponse
     */
    protected function apiGetFundRequestNotesRequest(
        Organization $organization,
        Employee $employee,
        FundRequest $fundRequest,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/notes",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param FundRequest $fundRequest
     * @param array $data
     * @return TestResponse
     */
    protected function apiMakeFundRequestNoteRequest(
        Organization $organization,
        Employee $employee,
        FundRequest $fundRequest,
        array $data,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/notes",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param FundRequest $fundRequest
     * @param Note $note
     * @return TestResponse
     */
    protected function apiDeleteFundRequestNoteRequest(
        Organization $organization,
        Employee $employee,
        FundRequest $fundRequest,
        Note $note,
    ): TestResponse {
        return $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/notes/$note->id",
            [],
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param FundRequest $fundRequest
     * @param Note $note
     * @return TestResponse
     */
    protected function apiGetFundRequestNoteRequest(
        Organization $organization,
        Employee $employee,
        FundRequest $fundRequest,
        Note $note,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/note/$note->id",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param array $data
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestDeclineRequest(
        FundRequest $fundRequest,
        array $data,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/decline",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestAssignRequest(
        FundRequest $fundRequest,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/assign",
            [],
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiFundRequestResignRequest(
        FundRequest $fundRequest,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/resign",
            [],
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestAssignEmployeeRequest(
        FundRequest $fundRequest,
        Employee $employee,
        array $data = [],
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/assign-employee",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestResignEmployeeRequest(
        FundRequest $fundRequest,
        Employee $employee,
        array $data,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/resign-employee",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiMakeFundRequestClarificationRequest(
        FundRequest $fundRequest,
        Employee $employee,
        array $data,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/clarifications",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequestClarification $clarification
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    protected function apiRespondFundRequestClarificationRequest(
        FundRequestClarification $clarification,
        Identity $identity,
        array $data = []
    ): TestResponse {
        $fundRequestRecord = $clarification->fund_request_record;

        return $this->patchJson(
            "/api/v1/platform/fund-requests/$fundRequestRecord->fund_request_id/clarifications/$clarification->id",
            $data,
            $this->makeApiHeaders($identity)
        );
    }

    /**
     * @param FundRequestClarification $clarification
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestClarificationCloseRequest(
        FundRequestClarification $clarification,
        Employee $employee,
        array $data,
    ): TestResponse {
        $fundRequest = $clarification->fund_request_record->fund_request;
        $organization = $fundRequest->fund->organization;

        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/clarifications/$clarification->id/close",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequestClarification $clarification
     * @param Employee $employee
     * @param array $data
     * @return TestResponse
     */
    protected function apiFundRequestClarificationUpdateRequest(
        FundRequestClarification $clarification,
        Employee $employee,
        array $data,
    ): TestResponse {
        $fundRequest = $clarification->fund_request_record->fund_request;
        $organization = $fundRequest->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/clarifications/$clarification->id",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $fundRequest
     * @param array $data
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiMakeFundRequestRecordRequest(
        FundRequest $fundRequest,
        array $data,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequest->fund->organization;

        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequest->id/records",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequest $request
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiGetFundRequestRecordsRequest(FundRequest $request, Employee $employee): TestResponse
    {
        return $this->getJson(
            "/api/v1/platform/organizations/$employee->organization_id/fund-requests/$request->id/records?per_page=100",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequestRecord $record
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiGetFundRequestRecordRequest(FundRequestRecord $record, Employee $employee): TestResponse
    {
        $organizationId = $employee->organization_id;
        $requestId = $record->fund_request_id;

        return $this->getJson(
            "/api/v1/platform/organizations/$organizationId/fund-requests/$requestId/records/$record->id",
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param FundRequestRecord $fundRequestRecord
     * @param array $data
     * @param Employee $employee
     * @return TestResponse
     */
    protected function apiUpdateFundRequestRecordRequest(
        FundRequestRecord $fundRequestRecord,
        array $data,
        Employee $employee,
    ): TestResponse {
        $organization = $fundRequestRecord->fund_request->fund->organization;

        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/fund-requests/$fundRequestRecord->fund_request_id/records/$fundRequestRecord->id",
            $data,
            $this->makeApiHeaders($employee->identity),
        );
    }

    /**
     * @param Identity $identity
     * @param File $file
     * @return TestResponse
     */
    protected function apiGetFileRequest(Identity $identity, File $file): TestResponse
    {
        return $this->getJson("/api/v1/files/$file->uid", $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param File $file
     * @return TestResponse
     */
    protected function apiDownloadFileRequest(Identity $identity, File $file): TestResponse
    {
        return $this->getJson("/api/v1/files/$file->uid/download", $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param File $file
     * @return TestResponse
     */
    protected function apiDownloadFileArchiveRequest(Identity $identity, File $file): TestResponse
    {
        return $this->getJson("/api/v1/files/$file->uid/download-archive", $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param File $file
     * @return TestResponse
     */
    protected function apiDownloadFilePreviewArchiveRequest(Identity $identity, File $file): TestResponse
    {
        return $this->getJson("/api/v1/files/$file->uid/download-preview-archive", $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    protected function apiUploadFileRequest(
        Identity $identity,
        array $data,
    ): TestResponse {
        return $this->postJson('/api/v1/files', $data, $this->makeApiHeaders($identity));
    }

    /**
     * @param Identity $identity
     * @param array $data
     * @return TestResponse
     */
    protected function apiUploadProductReservationCustomFieldFileRequest(
        Identity $identity,
        array $data = [],
    ): TestResponse {
        return $this->apiUploadFileRequest($identity, [
            'file' => UploadedFile::fake()->image('reservation-custom-field-file.png'),
            'type' => 'product_reservation_custom_field',
            ...$data,
        ]);
    }

    /**
     * @param Identity $identity
     * @param array $data
     * @return File
     */
    protected function apiUploadProductReservationCustomFieldFile(
        Identity $identity,
        array $data = [],
    ): File {
        $response = $this
            ->apiUploadProductReservationCustomFieldFileRequest($identity, $data)
            ->assertSuccessful();

        return File::where('uid', $response->json('data.uid'))->firstOrFail();
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @param array $headers
     * @return TestResponse
     */
    protected function apiGetOrganizationEmailLogsRequest(
        Organization $organization,
        array $query,
        array $headers = [],
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/email-logs?" . http_build_query($query),
            $this->makeApiHeaders($organization->identity, $headers),
        );
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param array $records
     * @param array $extraData
     * @return TestResponse
     */
    protected function apiMakeStorePrevalidationRequest(
        Organization $organization,
        Fund $fund,
        array $records,
        array $extraData = [],
    ): TestResponse {
        $proxy = $this->makeIdentityProxy($organization->identity);
        $criteria = $fund->criteria()->pluck('record_type_key', 'id')->toArray();

        return $this->postJson("/api/v1/platform/organizations/$organization->id/prevalidations", [
            'fund_id' => $fund->id,
            'data' => [
                ...array_reduce($records, fn ($list, $record) => [
                    ...$list,
                    $criteria[$record['fund_criterion_id']] => $record['value'],
                ], []),
                ...$extraData,
            ],
        ], $this->makeApiHeaders($proxy));
    }

    /**
     * @param Organization $organization
     * @param Fund $fund
     * @param array $data
     * @param array $overwrite
     * @param bool $appendFileData
     * @param array $topUp
     * @return TestResponse
     */
    protected function makeStorePrevalidationBatchRequest(
        Organization $organization,
        Fund $fund,
        array $data,
        array $overwrite = [],
        bool $appendFileData = false,
        array $topUp = [],
    ): TestResponse {
        return $this->postJson("/api/v1/platform/organizations/$organization->id/prevalidations/collection", [
            'fund_id' => $fund->id,
            'data' => $data,
            'overwrite' => $overwrite,
            'top_up' => $topUp,
            ...$appendFileData ? $this->appendFileDataToBatchRequest($data) : [],
        ], $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param Identity|null $identity
     * @param bool $appendFileData
     * @return TestResponse
     */
    protected function apiMakePrevalidationRequestCollectionRequest(
        Organization $organization,
        array $data,
        ?Identity $identity = null,
        bool $appendFileData = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/collection",
            [
                ...$data,
                ...$appendFileData ? $this->appendFileDataToBatchRequest(Arr::get($data, 'data')) : [],
            ],
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param bool $appendFileData
     * @return TestResponse
     */
    protected function apiMakeReservationRequestBatchRequest(
        Organization $organization,
        array $data,
        bool $appendFileData = false,
    ): TestResponse {
        return $this->postJson("/api/v1/platform/organizations/$organization->id/product-reservations/batch", [
            'reservations' => $data,
            ...$appendFileData ? $this->appendFileDataToBatchRequest($data) : [],
        ], $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param bool $appendFileData
     * @param bool $validate
     * @return TestResponse
     */
    protected function apiMakeVoucherRequestBatchRequest(
        Organization $organization,
        array $data,
        bool $appendFileData = false,
        bool $validate = false,
    ): TestResponse {
        $apiUrl = "/api/v1/platform/organizations/$organization->id/sponsor/vouchers/batch";

        return $this->postJson($apiUrl . ($validate ? '/validate' : ''), [
            ...$data,
            ...$appendFileData ? $this->appendFileDataToBatchRequest(Arr::get($data, 'vouchers')) : [],
        ], $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)));
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @param bool $appendFileData
     * @return TestResponse
     */
    protected function apiMakeVoucherTransactionRequestBatchRequest(
        Organization $organization,
        array $data,
        bool $appendFileData = false,
    ): TestResponse {
        $apiUrl = "/api/v1/platform/organizations/$organization->id/sponsor/transactions/batch";

        return $this->postJson($apiUrl, [
            ...$data,
            ...$appendFileData ? $this->appendFileDataToBatchRequest(Arr::get($data, 'transactions')) : [],
        ], $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)));
    }

    /**
     * @param Organization $organization
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiGetPrevalidationRequestsRequest(
        Organization $organization,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiGetPrevalidationRequestRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiGetPrevalidationRequestPersonRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/person",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiGetPrevalidationRequestNotesRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/notes",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiPrevalidationRequestResubmitRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/resubmit",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiPrevalidationRequestResubmitFailedRequest(
        Organization $organization,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/resubmit-failed",
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiPrevalidationRequestDeleteRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id",
            [],
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiPrevalidationRequestApproveMissedRecordsRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        array $data = [],
        ?Identity $identity = null,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/approve-missed-records",
            $data,
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiPrevalidationRequestFinalizeRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/finalize",
            [],
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiStorePrevalidationRequestNoteRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        array $data,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/notes",
            $data,
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param Note $note
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiDeletePrevalidationRequestNoteRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        Note $note,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/notes/$note->id",
            [],
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param PrevalidationRequest $prevalidationRequest
     * @param PrevalidationRequestRecord $record
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiUpdatePrevalidationRequestRecordRequest(
        Organization $organization,
        PrevalidationRequest $prevalidationRequest,
        PrevalidationRequestRecord $record,
        array $data,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/prevalidation-requests/$prevalidationRequest->id/records/$record->id",
            $data,
            $this->makeApiHeaders($identity ?: $this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param array $data
     * @param Identity $identity
     * @return TestResponse
     */
    protected function apiMakePayoutRequest(array $data, Identity $identity): TestResponse
    {
        return $this->postJson('/api/v1/platform/payouts', $data, $this->makeApiHeaders($identity));
    }

    /**
     * @param array $data
     * @param Identity $identity
     * @return VoucherTransaction
     */
    protected function apiMakePayout(array $data, Identity $identity): VoucherTransaction
    {
        $response = $this->apiMakePayoutRequest($data, $identity)->assertSuccessful();

        return VoucherTransaction::findOrFail($response->json('data.id'));
    }

    /**
     * @param Fund $fund
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiMakeSponsorPayoutRequest(
        Fund $fund,
        array $data,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$fund->organization_id/sponsor/payouts",
            ['fund_id' => $fund->id, ...$data],
            $this->makeApiHeaders($this->makeIdentityProxy($identity ?: $fund->organization->identity)),
        );
    }

    /**
     * @param Fund $fund
     * @param array $data
     * @param Identity|null $identity
     * @param bool $appendFileData
     * @return TestResponse
     */
    protected function apiMakeSponsorPayoutBatchRequest(
        Fund $fund,
        array $data,
        ?Identity $identity = null,
        bool $appendFileData = false,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$fund->organization_id/sponsor/payouts/batch",
            [
                'fund_id' => $fund->id,
                'payouts' => [$data],
                ...$appendFileData ? $this->appendFileDataToBatchRequest([$data]) : [],
            ],
            $this->makeApiHeaders($this->makeIdentityProxy($identity ?: $fund->organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param VoucherTransaction $transaction
     * @param array $data
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiUpdateSponsorPayoutRequest(
        Organization $organization,
        VoucherTransaction $transaction,
        array $data,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/payouts/$transaction->address",
            $data,
            $this->makeApiHeaders($this->makeIdentityProxy($identity ?: $organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param VoucherTransaction $transaction
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiCancelSponsorPayoutRequest(
        Organization $organization,
        VoucherTransaction $transaction,
        ?Identity $identity = null,
    ): TestResponse {
        return $this->postJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/payouts/$transaction->address/cancel",
            [],
            $this->makeApiHeaders($this->makeIdentityProxy($identity ?: $organization->identity)),
        );
    }

    /**
     * @param Identity $identity
     * @param Voucher $voucher
     * @return TestResponse
     */
    protected function apiGetVoucherRequest(Identity $identity, Voucher $voucher): TestResponse
    {
        return $this->getJson("/api/v1/platform/vouchers/$voucher->number", $this->makeApiHeaders($identity));
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function apiGetSponsorPayoutsRequest(
        Organization $organization,
        array $query = [],
        ?Identity $identity = null,
    ): TestResponse {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/payouts$queryString",
            $this->makeApiHeaders($this->makeIdentityProxy($identity ?: $organization->identity)),
        );
    }

    /**
     * @param Organization $organization
     * @param array $query
     * @return TestResponse
     */
    protected function apiGetSponsorPayoutBankAccountsRequest(Organization $organization, array $query = []): TestResponse
    {
        $queryString = $query ? '?' . http_build_query($query) : '';

        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/payouts/bank-accounts$queryString",
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)),
        );
    }

    /**
     * @param Voucher $voucher
     * @param Organization $providerOrganization
     * @param array $data
     * @param Identity $identity
     * @param bool $fallback
     * @return TestResponse
     */
    protected function makeProviderVoucherTransactionRequest(
        Voucher $voucher,
        Organization $providerOrganization,
        array $data,
        Identity $identity,
        bool $fallback = false,
    ): TestResponse {
        $prefix = $fallback ? '/api/v1/platform' : '/api/v1/platform/provider';

        return $this->postJson("$prefix/vouchers/$voucher->address/transactions", [
            'organization_id' => $providerOrganization->id,
            ...$data,
        ], $this->makeApiHeaders($identity));
    }

    /**
     * @param Voucher $voucher
     * @param Organization $providerOrganization
     * @param array $data
     * @param Identity $identity
     * @return VoucherTransaction
     * @noinspection PhpUnused
     */
    protected function makeProviderVoucherTransaction(
        Voucher $voucher,
        Organization $providerOrganization,
        array $data,
        Identity $identity,
    ): VoucherTransaction {
        $response = $this->makeProviderVoucherTransactionRequest($voucher, $providerOrganization, $data, $identity)
            ->assertSuccessful();

        return VoucherTransaction::findOrFail($response->json('data.id'));
    }

    /**
     * @param Organization $organization
     * @param Product $product
     * @param array $params
     * @return TestResponse
     */
    protected function makeProductUpdateRequest(
        Organization $organization,
        Product $product,
        array $params
    ): TestResponse {
        return $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/products/$product->id",
            $params,
            $this->makeApiHeaders($organization->identity),
        );
    }

    /**
     * @param array $data
     * @return string
     */
    protected function makeBatchRequestCsvContent(array $data): string
    {
        $fp = fopen('php://temp', 'r+');

        fputcsv($fp, array_keys($data[0] ?? []));

        foreach ($data as $row) {
            fputcsv($fp, $row);
        }

        rewind($fp);
        $csvContent = stream_get_contents($fp);
        fclose($fp);

        return $csvContent;
    }

    /**
     * @param FundProvider $fundProvider
     * @return string
     */
    private function sponsorFundProviderProductsUrl(FundProvider $fundProvider): string
    {
        $fund = $fundProvider->fund;

        return "/api/v1/platform/organizations/$fund->organization_id/funds/$fund->id" .
            "/providers/$fundProvider->id/products";
    }

    /**
     * @param array $data
     * @return array[]
     */
    private function appendFileDataToBatchRequest(array $data): array
    {
        return [
            'file' => [
                'name' => 'file.csv',
                'content' => $this->makeBatchRequestCsvContent($data),
                'total' => count($data),
                'chunk' => 1,
                'chunks' => 1,
                'chunkSize' => count($data),
            ],
        ];
    }
}
