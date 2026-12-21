<?php

namespace Tests\Feature\AppProvider;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProviderIdentityTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param bool $existingAccount
     * @param string $linkType
     * @param string $appScreen
     * @return void
     */
    #[DataProvider('authenticationEmails')]
    public function testAuthenticationEmailOpensTheMatchingProviderAppScreen(
        bool $existingAccount,
        string $linkType,
        string $appScreen,
    ): void {
        Config::set('me-app-api.provider.deep_link_url', 'provider-test://');
        Config::set('me-app-api.requester.deep_link_url', 'requester-test://');

        $email = $this->makeUniqueEmail();

        if ($existingAccount) {
            $this->makeIdentity($email);
        }

        $this
            ->apiStartProviderEmailLogin($this->makeProviderAppHeaders(), ['email' => $email, 'target' => 'newSignup'])
            ->assertNoContent();

        $mail = $existingAccount
            ? $this->findFirstEmailRestoreEmail($email)
            : $this->findFirstEmailConfirmationEmail($email);

        $this->assertNotNull($mail);

        $link = $this->getEmailLink($mail->content, "identity/proxy/$linkType/redirect");

        $this->assertNotNull($link);

        $url = html_entity_decode($link);
        $path = parse_url($url, PHP_URL_PATH);
        $token = basename($path);

        $this->assertSame(match ($linkType) {
            'email' => route("mobile.provider.v1.identity.proxy.email.redirect", [$token], false),
            'confirmation' => route("mobile.provider.v1.identity.proxy.confirmation.redirect", [$token], false),
        }, $path);

        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertNotSame('newSignup', $query['target'] ?? null);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertViewHas('redirectUrl', "provider-test://$appScreen?token=$token");
    }

    /**
     * @return void
     */
    public function testLogoutInvalidatesOnlyTheCurrentProviderSession(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $currentHeaders = $this->makeProviderAppHeaders($this->makeIdentityProxy($identity));
        $otherHeaders = $this->makeProviderAppHeaders($this->makeIdentityProxy($identity));

        $this->apiGetProviderIdentity($currentHeaders)->assertOk()->assertJsonPath('data.address', $identity->address);
        $this->apiLogoutProvider($currentHeaders)->assertOk()->assertJsonPath('success', true);
        $this->apiGetProviderIdentity($currentHeaders)->assertUnauthorized();

        $this
            ->apiGetProviderIdentity($otherHeaders)
            ->assertOk()
            ->assertJsonPath('data.address', $identity->address)
            ->assertJsonPath('data.email', $identity->email);
    }

    /**
     * @return array
     */
    public static function authenticationEmails(): array
    {
        return [
            'existing account sign-in' => [true, 'email', 'identity-restore'],
            'new account confirmation' => [false, 'confirmation', 'identity-confirmation'],
        ];
    }
}
