<?php

namespace App\Modules\MobileReviewAccount\Services;

use App\Models\Identity;
use App\Modules\MobileReviewAccount\Models\MobileReviewAccount;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class MobileReviewAccountService
{
    /**
     * @return bool
     */
    public static function enabled(): bool
    {
        return Config::get('me-app-api.review_enabled');
    }

    /**
     * @param string $appType
     * @param string $email
     * @param string $password
     * @throws Throwable
     * @return string|null
     */
    public function exchange(string $appType, string $email, #[SensitiveParameter] string $password): ?string
    {
        $email = MobileReviewAccount::normalizeEmail($email);

        $account = MobileReviewAccount::where([
            'app_type' => $appType,
            'email' => $email,
            'enabled' => true,
        ])->first();

        if (!$account) {
            // Avoid faster response times
            Hash::make(Str::random());

            return null;
        }

        try {
            if (!Hash::check($password, $account->password_hash)) {
                return null;
            }
        } catch (RuntimeException) {
            return null;
        }

        if (!$account->identity || $account->identity->isManagedByIdentityProvider() || $account->identity->is2FARequired()) {
            return null;
        }

        return DB::transaction(static function () use ($account) {
            $proxy = Identity::makeAuthorizationShortTokenProxy();
            $account->identity->activateAuthorizationShortTokenProxy($proxy->exchange_token);

            return $proxy->access_token;
        });
    }
}
