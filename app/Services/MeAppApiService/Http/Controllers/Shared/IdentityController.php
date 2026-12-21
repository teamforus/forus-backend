<?php

namespace App\Services\MeAppApiService\Http\Controllers\Shared;

use App\Http\Controllers\Api\IdentityController as LegacyIdentityController;
use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Modules\Identity\Models\IdentityDeletionRequest;
use App\Modules\Identity\Services\IdentityDeletionRequestService;
use App\Modules\MobileReviewAccount\Models\MobileReviewAccount;
use App\Modules\MobileReviewAccount\Services\MobileReviewAccountService;
use App\Services\MeAppApiService\Http\Requests\Shared\Identity\IdentityAuthorizationEmailRedirectRequest;
use App\Services\MeAppApiService\Http\Requests\Shared\Identity\IdentityStoreRequest;
use App\Services\MeAppApiService\Http\Requests\Shared\Identity\ReviewExchangeRequest;
use App\Services\MeAppApiService\Http\Requests\Shared\Identity\StoreIdentityDeletionRequest;
use App\Services\MeAppApiService\Http\Resources\Shared\IdentityResource;
use App\Services\MeAppApiService\MeAppApiService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Throwable;

class IdentityController extends Controller
{
    /**
     * Start email authentication.
     *
     * @param IdentityStoreRequest $request
     * @throws Throwable
     * @return Response
     */
    public function store(IdentityStoreRequest $request): Response
    {
        $request->merge(['target' => null]);

        resolve(LegacyIdentityController::class)->store($request);

        return response()->noContent();
    }

    /**
     * Sign in with a mobile review account.
     *
     * @param ReviewExchangeRequest $request
     * @throws Throwable
     * @return JsonResponse
     */
    public function reviewExchange(ReviewExchangeRequest $request): JsonResponse
    {
        $appType = $request->routeIs('mobile.requester.*')
            ? MobileReviewAccount::APP_TYPE_REQUESTER
            : MobileReviewAccount::APP_TYPE_PROVIDER;

        $token = resolve(MobileReviewAccountService::class)->exchange(
            $appType,
            $request->validated('email'),
            $request->validated('password'),
        );

        if ($token === null) {
            return new JsonResponse(['message' => __('auth.failed')], 401);
        }

        return new JsonResponse(['access_token' => (string) $token]);
    }

    /**
     * Redirect from the email sign-in link.
     *
     * @param IdentityAuthorizationEmailRedirectRequest $request
     * @param string $emailToken
     * @return View
     */
    public function emailTokenRedirect(
        IdentityAuthorizationEmailRedirectRequest $request,
        string $emailToken
    ): View {
        $service = resolve(MeAppApiService::class);

        return $service->emailSignInView(
            $emailToken,
            $request->validated('client_type'),
            $request->validated('implementation_key'),
        );
    }

    /**
     * Redirect from the email confirmation link.
     *
     * @param IdentityAuthorizationEmailRedirectRequest $request
     * @param string $exchangeToken
     * @return View
     */
    public function emailConfirmationRedirect(
        IdentityAuthorizationEmailRedirectRequest $request,
        string $exchangeToken
    ): View {
        $service = resolve(MeAppApiService::class);

        return $service->emailConfirmationView(
            $exchangeToken,
            $request->validated('client_type'),
            $request->validated('implementation_key'),
        );
    }

    /**
     * Get your identity.
     *
     * @param BaseFormRequest $request
     * @return IdentityResource
     */
    public function show(BaseFormRequest $request): IdentityResource
    {
        $response = resolve(LegacyIdentityController::class)->getPublic($request);

        return new IdentityResource($response->resource);
    }

    /**
     * Request account deletion.
     *
     * @param StoreIdentityDeletionRequest $request
     * @throws Throwable
     * @return JsonResponse
     */
    public function requestDeletion(StoreIdentityDeletionRequest $request): JsonResponse
    {
        $identity = $request->identity();
        $retryAfter = resolve(IdentityDeletionRequestService::class)->submit($identity, $request->validated('comment'));

        if ($retryAfter !== null) {
            return new JsonResponse(
                ['message' => __('identity.deletion_requests.limit_reached')],
                429,
                ['Retry-After' => (string) $retryAfter],
            );
        }

        return new JsonResponse([
            'status' => IdentityDeletionRequest::STATUS_PENDING,
        ], 202);
    }
}
