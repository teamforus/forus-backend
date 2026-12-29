<?php

namespace Tests\Feature;

use App\Models\Identity;
use App\Models\IdentityProxy;
use App\Models\Organization;
use App\Models\Permission;
use App\Modules\MobileReviewAccount\Models\MobileReviewAccount;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesTestIdentityProviders;
use Tests\Traits\MakesTestOrganizations;

class MobileReviewExchangeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestIdentityProviders;
    use MakesTestOrganizations;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('me-app-api.review_enabled', true);
    }

    /**
     * @param string $app
     * @return void
     */
    #[DataProvider('apps')]
    public function testReviewerGetsIndependentSessionsForTheSelectedAccount(string $app): void
    {
        $first = $this->makeIdentity($this->makeUniqueEmail());
        $second = $this->makeIdentity($this->makeUniqueEmail());

        $this->makeReviewAccount($first, $app, 'first-password');
        $account = $this->makeReviewAccount($second, $app, 'second-password');

        $url = route("mobile.$app.v1.identity.proxy.review-exchange");
        $headers = $app === 'provider' ? $this->makeProviderAppHeaders() : $this->makeRequesterAppHeaders();
        $input = ['email' => ' ' . strtoupper($account->email) . ' ', 'password' => 'second-password'];

        $this->postJson($url, [...$input, 'password' => 'first-password'], $headers)->assertUnauthorized();

        $response = $this->postJson($url, $input, $headers)->assertOk();
        $token = $response->json('access_token');
        $response->assertExactJson(['access_token' => $token]);

        $other = $this->postJson($url, $input, $headers)->assertOk()->json('access_token');

        $this->assertNotSame($token, $other);
        $this->assertFalse($first->proxies()->where('state', IdentityProxy::STATE_ACTIVE)->exists());

        $identityUrl = route("mobile.$app.v1.identity.show");
        $session = [...$headers, 'Authorization' => "Bearer $token"];

        $this->getJson($identityUrl, $session)->assertOk()->assertJsonPath('data.address', $second->address);
        $this->deleteJson(route("mobile.$app.v1.identity.proxy.destroy"), [], $session)->assertOk();

        $this->getJson($identityUrl, $session)->assertUnauthorized();
        $this->getJson($identityUrl, [...$headers, 'Authorization' => "Bearer $other"])->assertOk();
    }

    /**
     * @return list<array{string}>
     */
    public static function apps(): array
    {
        return [['requester'], ['provider']];
    }

    /**
     * @return void
     */
    public function testDisabledAccountAndCrossAppCredentialsCannotStartSessions(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $requester = $this->makeReviewAccount($identity);
        $provider = $this->makeReviewAccount($identity, MobileReviewAccount::APP_TYPE_PROVIDER, 'provider-password');

        $requesterInput = ['email' => $requester->email, 'password' => 'review-password'];
        $providerInput = ['email' => $provider->email, 'password' => 'provider-password'];

        $requesterUrl = route('mobile.requester.v1.identity.proxy.review-exchange');
        $providerUrl = route('mobile.provider.v1.identity.proxy.review-exchange');

        $requesterHeaders = $this->makeRequesterAppHeaders();
        $providerHeaders = $this->makeProviderAppHeaders();

        $this->postJson($providerUrl, $requesterInput, $providerHeaders)->assertUnauthorized();
        $this->postJson($requesterUrl, $providerInput, $requesterHeaders)->assertUnauthorized();

        $requester->update(['enabled' => false]);
        $this->postJson($requesterUrl, $requesterInput, $requesterHeaders)->assertUnauthorized();
        $this->assertFalse($identity->proxies()->exists());

        $this->postJson($providerUrl, $providerInput, $providerHeaders)->assertOk();

        $requester->update(['enabled' => true]);
        $this->postJson($requesterUrl, $requesterInput, $requesterHeaders)->assertOk();
    }

    /**
     * @return void
     */
    public function testReviewLoginIsUnavailableWhenDisabled(): void
    {
        $url = route('mobile.requester.v1.identity.proxy.review-exchange');
        $headers = $this->makeRequesterAppHeaders();

        Config::set('me-app-api.review_enabled', false);

        $this->postJson($url, [], $headers)->assertNotFound();
    }

    /**
     * @return void
     */
    public function testReviewLoginIsThrottledAcrossApps(): void
    {
        Config::set('me-app-api.throttles.auth_review.attempts', 1);

        $requesterUrl = route('mobile.requester.v1.identity.proxy.review-exchange');
        $providerUrl = route('mobile.provider.v1.identity.proxy.review-exchange');

        $this
            ->postJson($requesterUrl, ['email' => 'invalid'], $this->makeRequesterAppHeaders())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this
            ->postJson($providerUrl, [], $this->makeProviderAppHeaders())
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    /**
     * @return void
     */
    public function testReviewLoginWorksWithoutAnIdentityEmail(): void
    {
        $identity = $this->makeIdentity();
        $account = $this->makeReviewAccount($identity);

        $response = $this->postJson(route('mobile.requester.v1.identity.proxy.review-exchange'), [
            'email' => $account->email,
            'password' => 'review-password',
        ], $this->makeRequesterAppHeaders())->assertOk();

        $proxy = IdentityProxy::findByAccessToken($response->json('access_token'));

        $this->assertSame($identity->address, $proxy->identity_address);
        $this->assertNull($identity->refresh()->email);
    }

    /**
     * @return void
     */
    public function testReviewCredentialsCannotBypassManagedLoginOrRequiredTwoFactorAuthentication(): void
    {
        $organization = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'auth_2fa_policy' => Organization::AUTH_2FA_POLICY_REQUIRED,
        ]);

        $managed = $this->makeIdentityProviderRequester($this->makeEntraConnection($organization))->identity;
        $provider = $this->makeIdentity($this->makeUniqueEmail());
        $this->makeTestEmployeeWithPermissions($organization, [Permission::SCAN_VOUCHERS], $provider);

        $managedAccount = $this->makeReviewAccount($managed);
        $providerAccount = $this->makeReviewAccount($provider, MobileReviewAccount::APP_TYPE_PROVIDER);

        $this->postJson(route('mobile.requester.v1.identity.proxy.review-exchange'), [
            'email' => $managedAccount->email,
            'password' => 'review-password',
        ], $this->makeRequesterAppHeaders())->assertUnauthorized();

        $this->postJson(route('mobile.provider.v1.identity.proxy.review-exchange'), [
            'email' => $providerAccount->email,
            'password' => 'review-password',
        ], $this->makeProviderAppHeaders())->assertUnauthorized();

        $this->assertFalse($managed->proxies()->exists());
        $this->assertFalse($provider->proxies()->where('state', IdentityProxy::STATE_ACTIVE)->exists());
    }

    /**
     * @param Identity $identity
     * @param string $appType
     * @param string $password
     * @return MobileReviewAccount
     */
    private function makeReviewAccount(
        Identity $identity,
        string $appType = MobileReviewAccount::APP_TYPE_REQUESTER,
        string $password = 'review-password',
    ): MobileReviewAccount {
        return MobileReviewAccount::create([
            'identity_id' => $identity->id,
            'app_type' => $appType,
            'email' => MobileReviewAccount::normalizeEmail($this->makeUniqueEmail()),
            'password_hash' => Hash::make($password),
        ]);
    }
}
