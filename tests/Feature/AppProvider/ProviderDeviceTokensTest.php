<?php

namespace Tests\Feature\AppProvider;

use App\Models\Implementation;
use App\Services\Forus\Notification\Models\NotificationToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProviderDeviceTokensTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param string $clientType
     * @param string $userAgent
     * @param string $pushType
     * @return void
     */
    #[DataProvider('providerPlatforms')]
    public function testRegistersTheProviderClientPlatformAndRemovesOnlyTheAuthenticatedIdentitiesToken(
        string $clientType,
        string $userAgent,
        string $pushType,
    ): void {
        $identity = $this->makeIdentity();
        $otherIdentity = $this->makeIdentity();
        $token = Str::random();
        $headers = [...$this->makeProviderAppHeaders($identity, $clientType), 'User-Agent' => $userAgent];
        $otherHeaders = [...$this->makeProviderAppHeaders($otherIdentity, $clientType), 'User-Agent' => $userAgent];

        $this->apiRegisterProviderPushToken($headers, ['id' => $token])->assertNoContent();
        $this->apiRegisterProviderPushToken($otherHeaders, ['id' => $token])->assertNoContent();

        $this->assertSame($pushType, $identity->notification_tokens()->whereToken($token)->sole()->type);
        $this->assertSame($pushType, $otherIdentity->notification_tokens()->whereToken($token)->sole()->type);

        $this->apiDeleteProviderPushToken($headers, ['id' => $token])->assertNoContent();
        $this->assertFalse($identity->notification_tokens()->whereToken($token)->exists());
        $this->assertSame($pushType, $otherIdentity->notification_tokens()->whereToken($token)->sole()->type);
    }

    /**
     * @return array
     */
    public static function providerPlatforms(): array
    {
        return [
            'provider iOS with Android user agent' => [
                Implementation::ME_APP_PROVIDER_IOS, 'Android', NotificationToken::TYPE_PUSH_IOS,
            ],
            'provider Android with iOS user agent' => [
                Implementation::ME_APP_PROVIDER_ANDROID, 'iOS', NotificationToken::TYPE_PUSH_ANDROID,
            ],
        ];
    }
}
