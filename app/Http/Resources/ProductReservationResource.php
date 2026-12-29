<?php

namespace App\Http\Resources;

use App\Http\Requests\BaseFormRequest;
use App\Models\Identity;
use App\Models\Permission;
use App\Models\ProductReservation;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @property ProductReservation $resource
 */
class ProductReservationResource extends BaseProductReservationResource
{
    public const array LOAD = [
        'voucher.fund.fund_config',
        'voucher.fund.organization',
        'voucher.identity.primary_email',
        'voucher.physical_cards',
        'voucher.voucher_records',
        'product.organization',
        'product.photos.presets',
        'voucher_transaction',
        'extra_payment.refunds',
        'extra_payment.refunds_active',
        'fund_provider_product_with_trashed',
    ];

    public const array LOAD_NESTED = [
        ...parent::LOAD_NESTED,
        'custom_fields' => ProductReservationFieldValueResource::class,
    ];

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $reservation = $this->resource;
        $voucher = $this->resource->voucher;
        $transaction = $this->resource->voucher_transaction;
        $extraPayment = $this->extraPaymentData($reservation);
        $isWebshop = BaseFormRequest::createFrom($request)->isWebshop();
        $voucherDebit = $reservation->fixedPriceVoucherDebit();

        return [
            ...$reservation->only([
                'id', 'state', 'state_locale', 'code', 'amount_extra',
                'first_name', 'last_name', 'user_note', 'phone', 'address', 'archived',
                'cancellation_note', 'rejection_note',
            ]),
            ...$voucherDebit !== null ? [
                'amount' => $reservation->amount,
                'amount_locale' => currency_format_locale($reservation->amount),
            ] : [],
            ...$isWebshop && $voucherDebit !== null ? [
                'amount_voucher' => currency_format($voucherDebit),
                'amount_voucher_locale' => currency_format_locale($voucherDebit),
            ] : [],
            'expired' => $reservation->isExpired(),
            'canceled' => $reservation->isCanceled(),
            'cancelable' => $reservation->isCancelableByRequester(),
            'product' => $this->productData($reservation),
            'fund' => [
                'id' => $voucher->fund->id,
                ...$voucher->fund->translateColumns($voucher->fund->only('name')),
                'organization' => $voucher->fund->organization->only('id', 'name'),
            ],
            'voucher_transaction' => $transaction?->only('id', 'address'),
            'custom_fields' => ProductReservationFieldValueResource::collection($reservation->custom_fields),
            'records_title' => $voucher->getRecordsTitle(),
            ...$this->getProductPrice($reservation, includeOnlineExtra: $isWebshop),
            ...$this->identityData($reservation, $voucher),
            ...$extraPayment,
            ...$this->externalPaymentData($reservation),
            ...$isWebshop ? [
                'can_pay_extra' => $extraPayment['extra_payment_expires_in'] > 0 &&
                    Gate::allows('checkoutExtraPayment', $reservation),
                'external_price_locale' => $reservation->externalPriceLocale(),
                'checkout_price_required' => $reservation->requiresCheckoutPrice(),
            ] : [],
            ...$this->makeTimestamps($reservation->only([
                'created_at', 'accepted_at', 'rejected_at', 'canceled_at', 'expire_at', 'birth_date',
            ]), true),
        ];
    }

    /**
     * @param ProductReservation $reservation
     * @param Voucher $voucher
     * @return array
     */
    protected function identityData(ProductReservation $reservation, Voucher $voucher): array
    {
        $physicalCard = $voucher->physical_cards[0] ?? null;

        return $reservation->product->organization->identityCan(Identity::auth(), Permission::SCAN_VOUCHERS) ? [
            'identity_email' => $voucher->identity?->email,
            'identity_physical_card' => $physicalCard->code ?? null,
        ] : [];
    }
}
