<?php

namespace App\Modules\Voucher\Exceptions;

use App\Models\FundProvider;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

final class CheckoutUnavailableException extends RuntimeException implements ShouldntReport
{
    /**
     * @param string $error
     * @param string $message
     * @param int $status
     */
    private function __construct(private readonly string $error, string $message, int $status = 404)
    {
        parent::__construct($message, $status);
    }

    /**
     * @return self
     */
    public static function product(): self
    {
        return new self('product_unavailable', __('vouchers.checkout.product_unavailable'));
    }

    /**
     * @return self
     */
    public static function reservation(): self
    {
        return new self('reservation_unavailable', __('vouchers.checkout.reservation_unavailable'));
    }

    /**
     * @param string|null $fundProviderState
     * @return self
     */
    public static function noAvailableActions(?string $fundProviderState): self
    {
        $error = match ($fundProviderState) {
            null => 'provider_not_applied',
            FundProvider::STATE_PENDING => 'provider_pending',
            FundProvider::STATE_REJECTED => 'provider_declined',
            FundProvider::STATE_UNSUBSCRIBED => 'provider_unsubscribed',
            default => 'no_available_actions',
        };

        return new self($error, __("validation.voucher.$error"), 403);
    }

    /**
     * @return JsonResponse
     */
    public function render(): JsonResponse
    {
        return new JsonResponse([
            'error' => $this->error,
            'message' => $this->getMessage(),
        ], $this->getCode());
    }
}
