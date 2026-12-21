<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider;

use App\Http\Resources\BaseJsonResource;
use App\Models\Enums\VoucherTransactionState;
use App\Models\Enums\VoucherTransactionTarget;
use App\Models\VoucherTransaction;
use Illuminate\Http\Request;

/**
 * @property-read VoucherTransaction $resource
 */
class VoucherTransactionResource extends BaseJsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $transaction = $this->resource;

        return [
            ...$transaction->only([
                'id', 'organization_id', 'product_id',
            ]),
            'state' => VoucherTransactionState::forTransaction($transaction),
            'state_locale' => $transaction->state_locale,
            'target' => VoucherTransactionTarget::forTransaction($transaction),
            'amount' => currency_format($transaction->amount),
            'amount_locale' => currency_format_locale($transaction->amount),
            'amount_extra' => currency_format($transaction->amount_extra_cash),
            'amount_extra_locale' => currency_format_locale($transaction->amount_extra_cash),
            'amount_extra_payment_method' => $transaction->amount_extra_payment_method?->value,
            'payment_source' => $transaction->payment_source,
            'amount_external' => $transaction->amount_external,
            'amount_external_locale' => $transaction->amount_external === null
                ? null
                : currency_format_locale($transaction->amount_external),
            'amount_external_payment_method' => $transaction->amount_external_payment_method?->value,
            ...$this->makeTimestamps($transaction->only([
                'created_at',
            ])),
        ];
    }
}
