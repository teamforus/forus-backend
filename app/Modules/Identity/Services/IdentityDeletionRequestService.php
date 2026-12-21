<?php

namespace App\Modules\Identity\Services;

use App\Mail\Forus\IdentityDestroyRequestMail;
use App\Models\Identity;
use App\Modules\Identity\Models\IdentityDeletionRequest;
use App\Services\Forus\Notification\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class IdentityDeletionRequestService
{
    private const int MAX_REQUESTS = 10;

    /**
     * @param Identity $identity
     * @param string|null $comment
     * @throws Throwable
     * @return int|null Seconds until another request can be accepted, or null after saving the request.
     */
    public function submit(Identity $identity, ?string $comment): ?int
    {
        return DB::transaction(function () use ($identity, $comment): ?int {
            $identity = Identity::query()->lockForUpdate()->findOrFail($identity->id);
            $now = CarbonImmutable::now(Config::get('app.timezone'))->startOfSecond();
            $dayStart = $now->startOfDay();

            $requestCount = IdentityDeletionRequest::query()
                ->where('identity_id', $identity->id)
                ->where('created_at', '>=', $dayStart)
                ->count();

            if ($requestCount >= self::MAX_REQUESTS) {
                return $dayStart->addDay()->timestamp - $now->timestamp;
            }

            $deletionRequest = IdentityDeletionRequest::query()->create([
                'identity_id' => $identity->id,
                'status' => IdentityDeletionRequest::STATUS_PENDING,
                'comment' => $comment,
            ]);

            DB::afterCommit(fn () => $this->sendNotification($deletionRequest, $identity));

            return null;
        });
    }

    /**
     * @param IdentityDeletionRequest $deletionRequest
     * @param Identity $identity
     * @return void
     */
    private function sendNotification(IdentityDeletionRequest $deletionRequest, Identity $identity): void
    {
        $mailbox = Config::get('forus.notification_mails.identity_destroy');

        if (!$mailbox) {
            Log::warning('Account deletion mailbox is not configured.', ['request_id' => $deletionRequest->id]);

            return;
        }

        try {
            resolve(NotificationService::class)->sendSystemMail($mailbox, new IdentityDestroyRequestMail([
                'email' => $identity->email ?: 'Identity has no email!',
                'address' => $identity->address,
                'comment' => $deletionRequest->comment ?? '',
            ]));
        } catch (Throwable $exception) {
            Log::error('Could not dispatch the account deletion email.', [
                'request_id' => $deletionRequest->id,
                'exception' => $exception::class,
            ]);
        }
    }
}
