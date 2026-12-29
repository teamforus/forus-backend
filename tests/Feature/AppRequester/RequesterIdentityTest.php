<?php

namespace Tests\Feature\AppRequester;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequesterIdentityTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param bool $existingAccount
     * @param string $linkType
     * @param string $appScreen
     * @return void
     */
    #[DataProvider('requesterEmailScreens')]
    public function testAuthenticationEmailOpensTheMatchingRequesterAppScreen(
        bool $existingAccount,
        string $linkType,
        string $appScreen,
    ): void {
        Config::set('me-app-api.requester.deep_link_url', 'requester-test://');
        Config::set('me-app-api.provider.deep_link_url', 'provider-test://');

        $email = $this->makeUniqueEmail();

        if ($existingAccount) {
            $this->makeIdentity($email);
        }

        $this->apiStartRequesterEmailLogin($this->makeRequesterAppHeaders(), ['email' => $email])->assertNoContent();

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
            'email' => route('mobile.requester.v1.identity.proxy.email.redirect', [$token], false),
            'confirmation' => route('mobile.requester.v1.identity.proxy.confirmation.redirect', [$token], false),
        }, $path);

        $this->flushHeaders();
        $this->get($url)->assertOk()->assertViewHas('redirectUrl', "requester-test://$appScreen?token=$token");
    }

    /**
     * @return array
     */
    public static function requesterEmailScreens(): array
    {
        return [
            'existing requester account' => [true, 'email', 'identity-restore'],
            'new requester account' => [false, 'confirmation', 'identity-confirmation'],
        ];
    }
}
