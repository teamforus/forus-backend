<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider\Checkout;

use App\Modules\Voucher\Data\ProviderProductQuote;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read ProviderProductQuote $resource
 */
class VoucherProductQuoteResource extends MobileBaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $quote = $this->resource;
        $amountExternal = $quote->externalPayment?->amountExternal;

        return [
            ...$quote->confirmation(),
            'quote' => new PaymentQuoteResource($quote),
            'user_price_locale' => currency_format_locale($quote->requesterPrice),
            'amount_voucher_locale' => currency_format_locale($quote->voucherDebit),
            'amount_extra_locale' => currency_format_locale($quote->extraCash),
            'amount_external_locale' => $amountExternal === null ? null : currency_format_locale($amountExternal),
        ];
    }
}
