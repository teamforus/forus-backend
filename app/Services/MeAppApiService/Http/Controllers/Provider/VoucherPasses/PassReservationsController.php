<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\VoucherPasses;

use App\Http\Controllers\Controller;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesVoucherPassCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\VoucherPasses\IndexPassCheckoutRequest;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\QuoteReservationRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\CheckoutReservationResource;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\ReservationQuoteResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

#[Group('VoucherPasses')]
class PassReservationsController extends Controller
{
    use ResolvesVoucherPassCheckout;

    /**
     * List reservations available for redemption.
     *
     * @param IndexPassCheckoutRequest $request
     * @param string $pass_code
     * @return AnonymousResourceCollection
     */
    public function index(IndexPassCheckoutRequest $request, string $pass_code): AnonymousResourceCollection
    {
        $checkout = $this->resolvePassCheckout($request, $pass_code);

        return CheckoutReservationResource::queryCollection($checkout->redeemableReservations()->orderBy('id'), $request);
    }

    /**
     * Quote the voucher debit and any amount to collect for a reservation priced at checkout.
     *
     * @param QuoteReservationRequest $request
     * @param string $pass_code
     * @param string $reservation_id
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return ReservationQuoteResource
     */
    public function quote(
        QuoteReservationRequest $request,
        string $pass_code,
        string $reservation_id,
    ): ReservationQuoteResource {
        $checkout = $this->resolvePassCheckout($request, $pass_code);

        return new ReservationQuoteResource($checkout->quoteReservation(
            $reservation_id,
            $request->validated('checkout_price'),
        ));
    }
}
