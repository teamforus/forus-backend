<?php

namespace Tests\Feature;

use App\Models\Implementation;
use App\Services\DigIdService\Models\DigIdSession;
use App\Services\DigIdService\TvsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestDigIdSessions;
use Tests\Traits\MakesTestFunds;
use Throwable;

class TvsApplicationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestDigIdSessions;
    use MakesTestFunds;

    /**
     * @throws Throwable
     * @return void
     */
    public function testWebshopLoginStoresTheSelectedApplicationFundInTheTvsSession(): void
    {
        $implementation = $this->makeTestTvsImplementation();
        $organization = $implementation->organization;

        $this->makeTestFund($organization, implementation: $implementation);
        $fund = $this->makeTestFund($organization, implementation: $implementation);

        $this->partialMock(TvsService::class)
            ->shouldReceive('makeSamlConfig')
            ->once()
            ->andReturn($this->makeTestTvsSamlConfig());

        $response = $this->apiStartTvsRequest([
            'request' => DigIdSession::SESSION_REQUEST_AUTH,
            'organization_id' => $organization->id,
            'application_fund_id' => $fund->id,
            'browser_challenge' => hash('sha256', random_bytes(32)),
        ], ['Client-Key' => $implementation->key]);

        $response->assertOk()->assertJsonPath('type', 'post');

        $session = DigIdSession::whereSessionUid($response->json('session_uid'))->sole();
        $this->assertTrue($session->isSessionRequestAuth());
        $this->assertSame($implementation->id, $session->implementation_id);
        $this->assertSame($organization->id, $session->organization_id);
        $this->assertSame($fund->id, $session->meta['fund_id']);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testApplicationFundMustAcceptDirectRequestsForTheSelectedWebshopAndOrganization(): void
    {
        $implementation = $this->makeTestTvsImplementation();
        $organization = $implementation->organization;
        $otherImplementation = $this->makeTestTvsImplementation($organization);

        $fund = $this->makeTestFund($organization, implementation: $implementation);
        $otherSponsorFund = $this->makeTestFund($this->makeTestTvsOrganization(), implementation: $implementation);
        $otherWebshopFund = $this->makeTestFund($organization, implementation: $otherImplementation);

        $headers = ['Client-Key' => $implementation->key];

        $data = [
            'request' => DigIdSession::SESSION_REQUEST_AUTH,
            'organization_id' => $organization->id,
            'browser_challenge' => hash('sha256', random_bytes(32)),
            'application_fund_id' => $fund->id,
        ];

        foreach ([$otherSponsorFund, $otherWebshopFund] as $otherFund) {
            $response = $this->apiStartTvsRequest([...$data, 'application_fund_id' => $otherFund->id], $headers);
            $response->assertUnprocessable()->assertOnlyInvalid('application_fund_id');
        }

        $response = $this->apiStartTvsRequest($data, [
            ...$headers,
            'Client-Type' => Implementation::FRONTEND_SPONSOR_DASHBOARD,
        ]);

        $response->assertUnprocessable()->assertOnlyInvalid('application_fund_id');

        $response = $this->apiStartTvsRequest([
            ...$data,
            'request' => DigIdSession::SESSION_REQUEST_FUND_REQUEST,
            'fund_id' => $fund->id,
        ], $this->makeWebshopHeaders($this->makeIdentity(), $fund));

        $response->assertUnprocessable()->assertOnlyInvalid('application_fund_id');

        $fund->fund_config->forceFill(['allow_direct_requests' => false])->save();

        $response = $this->apiStartTvsRequest($data, $headers);
        $response->assertUnprocessable()->assertOnlyInvalid('application_fund_id');
    }
}
