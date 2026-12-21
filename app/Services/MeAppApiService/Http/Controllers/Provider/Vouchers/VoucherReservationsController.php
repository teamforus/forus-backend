<?php

namespace App\Services\MeAppApiService\Http\Controllers\Provider\Vouchers;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Modules\Voucher\Exceptions\CheckoutUnavailableException;
use App\Services\MeAppApiService\Http\Controllers\Provider\Traits\ResolvesDirectVoucherCheckout;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\IndexVoucherCheckoutRequest;
use App\Services\MeAppApiService\Http\Requests\Provider\Vouchers\QuoteReservationRequest;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\CheckoutReservationResource;
use App\Services\MeAppApiService\Http\Resources\Provider\Checkout\ReservationQuoteResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

#[Group('Vouchers')]
class VoucherReservationsController extends Controller
{
    use ResolvesDirectVoucherCheckout;

    /**
     * List redeemable reservations for this voucher.
     *
     * @param IndexVoucherCheckoutRequest $request
     * @param Voucher $voucher
     * @return AnonymousResourceCollection
     */
    public function index(IndexVoucherCheckoutRequest $request, Voucher $voucher): AnonymousResourceCollection
    {
        $checkout = $this->resolveVoucherCheckout($request, $voucher);
        $checkout->ensureHasAvailableActions();

        $query = $checkout->redeemableReservations()->orderBy('id');

        return CheckoutReservationResource::queryCollection($query, $request);
    }

    /**
     * Quote the voucher debit and any amount to collect for a reservation priced at checkout.
     *
     * @param QuoteReservationRequest $request
     * @param Voucher $voucher_address_or_physical_code
     * @param string $reservation_id
     * @throws CheckoutUnavailableException
     * @throws ValidationException
     * @return ReservationQuoteResource
     */
    public function quote(
        QuoteReservationRequest $request,
        Voucher $voucher_address_or_physical_code,
        string $reservation_id,
    ): ReservationQuoteResource {
        $checkout = $this->resolveVoucherCheckout($request, $voucher_address_or_physical_code);

        return new ReservationQuoteResource($checkout->quoteReservation(
            $reservation_id,
            $request->validated('checkout_price'),
        ));
    }
}
