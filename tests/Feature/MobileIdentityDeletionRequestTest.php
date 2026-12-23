<?php

namespace Tests\Feature;

use App\Mail\Forus\IdentityDestroyRequestMail;
use App\Modules\Identity\Models\IdentityDeletionRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MobileIdentityDeletionRequestTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param string $app
     * @param string|null $comment
     * @return void
     */
    #[DataProvider('deletionRequests')]
    public function testSavesAndEmailsAccountDeletionRequests(string $app, ?string $comment): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $mailbox = $this->makeUniqueEmail();

        Config::set('forus.notification_mails.identity_destroy', $mailbox);

        $headers = match ($app) {
            'requester' => $this->makeRequesterAppHeaders($identity),
            'provider' => $this->makeProviderAppHeaders($identity),
        };

        $this
            ->apiStoreMobileIdentityDeletionRequest($app, $headers, $comment)
            ->assertAccepted()
            ->assertExactJson(['status' => 'pending']);

        $deletionRequest = IdentityDeletionRequest::query()->where('identity_id', $identity->id)->sole();

        $this->assertSame(IdentityDeletionRequest::STATUS_PENDING, $deletionRequest->status);
        $this->assertSame($comment, $deletionRequest->comment);

        $email = $this->getEmailOfTypeQuery($mailbox, IdentityDestroyRequestMail::class)->sole();

        $this->assertStringContainsString($identity->email, $email->content);

        if ($comment !== null) {
            $this->assertStringContainsString($comment, $email->content);
        }
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function deletionRequests(): array
    {
        return [
            'requester with a comment' => ['requester', 'I no longer use this account.'],
            'provider without a request body' => ['provider', null],
        ];
    }
}
