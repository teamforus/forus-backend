<?php

namespace App\Services\MeAppApiService\Http\Resources\Requester;

use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Enums\VoucherTransactionState;
use App\Models\Enums\VoucherTransactionTarget;
use App\Models\VoucherTransaction;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use Illuminate\Http\Request;

/**
 * @property-read VoucherTransaction $resource
 */
class VoucherTransactionResource extends MobileBaseJsonResource
{
    /**
     * @var array
     */
    public const array LOAD = [
        'product.organization', 'voucher.fund.fund_config', 'reimbursement',
    ];

    public const array LOAD_NESTED = [
        'provider.logo' => MediaSmallResource::class,
        'product.photos' => MediaSmallResource::class,
    ];

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $transaction = $this->resource;
        $product = $transaction->product;

        $amount = $transaction->voucher->fund->fund_config->hide_voucher_amount ?
            null : $transaction->amount_voucher ?? $transaction->amount;

        return [
            ...$transaction->only([
                'id', 'organization_id', 'product_id', 'address',
            ]),
            'state' => VoucherTransactionState::forTransaction($transaction),
            'state_locale' => $transaction->state_locale,
            'target' => VoucherTransactionTarget::forTransaction($transaction),
            'target_locale' => $transaction->target_locale,
            'direction' => $transaction->isIncoming() ? 'incoming' : 'outgoing',
            'amount' => $amount === null ? null : currency_format($amount),
            'amount_locale' => $amount === null ? null : currency_format_locale($amount),
            'amount_extra_cash' => currency_format($transaction->amount_extra_cash),
            'amount_extra_cash_locale' => currency_format_locale($transaction->amount_extra_cash),
            'organization' => $transaction->provider ? [
                ...$transaction->provider->only([
                    'id', 'name',
                ]),
                'logo' => $transaction->provider->logo ? new MediaSmallResource($transaction->provider->logo) : null,
            ] : null,
            'product' => $product ? [
                ...$product->only([
                    'id', 'name', 'organization_id', 'product_category_id', 'description',
                ]),
                ...$product->translateColumns($product->only([
                    'name',
                ])),
                'price' => $product->price === null ? null : currency_format($product->price),
                'organization' => $product->organization->only([
                    'id', 'name',
                ]),
                'photo' => $product->photos->isNotEmpty() ? new MediaSmallResource($product->photos->first()) : null,
            ] : null,
            'fund' => [
                ...$transaction->voucher->fund->only([
                    'id',
                ]),
                ...$transaction->voucher->fund->translateColumns($transaction->voucher->fund->only([
                    'name',
                ])),
            ],
            ...$this->getOptionalFields($transaction),
            ...$this->makeTimestamps($transaction->only([
                'created_at', 'transfer_at',
            ])),
        ];
    }

    /**
     * @param VoucherTransaction $transaction
     * @return array
     */
    protected function getOptionalFields(VoucherTransaction $transaction): array
    {
        return [
            'reimbursement' => $transaction->reimbursement?->only([
                'id', 'code', 'title',
            ]),
        ];
    }
}
