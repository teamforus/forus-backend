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

        return [
            'user_price' => $quote->requesterPrice,
            'user_price_locale' => currency_format_locale($quote->requesterPrice),
            'payment_source' => $quote->paymentSource(),
            'amount_voucher' => $quote->voucherDebit,
            'amount_voucher_locale' => currency_format_locale($quote->voucherDebit),
            'amount_extra' => $quote->extraCash,
            'amount_extra_locale' => currency_format_locale($quote->extraCash),
            'amount_external' => $quote->amountExternal,
            'amount_external_locale' => $quote->amountExternal === null
                ? null
                : currency_format_locale($quote->amountExternal),
        ];
    }
}
