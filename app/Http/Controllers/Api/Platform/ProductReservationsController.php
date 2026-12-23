<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\ProductReservations\IndexProductReservationsRequest;
use App\Http\Requests\Api\Platform\ProductReservations\StoreProductReservationRequest;
use App\Http\Requests\Api\Platform\ProductReservations\ValidateProductReservationAddressRequest;
use App\Http\Requests\Api\Platform\ProductReservations\ValidateProductReservationFieldsRequest;
use App\Http\Resources\ProductReservationResource;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Searches\ProductReservationsSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Throwable;

class ProductReservationsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param IndexProductReservationsRequest $request
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(IndexProductReservationsRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ProductReservation::class);

        $builder = ProductReservation::whereHas('voucher', function (Builder $builder) use ($request) {
            $builder->where('identity_id', $request->auth_id());
        });

        $search = new ProductReservationsSearch(array_merge($request->only([
            'q', 'state', 'from', 'to', 'organization_id', 'product_id', 'fund_id', 'archived',
        ]), [
            'is_webshop' => true,
        ]), $builder);

        return ProductReservationResource::queryCollection(
            $search->query()->orderByDesc('created_at'),
            $request
        );
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param StoreProductReservationRequest $request
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws Throwable
     * @return ProductReservationResource|JsonResponse
     */
    public function store(StoreProductReservationRequest $request): ProductReservationResource|JsonResponse
    {
        $reservation = Voucher::withReservationCreationLock(
            $request->validated('voucher_id'),
            $request->validated('product_id'),
            function () use ($request): ProductReservation {
                $selection = $request->resolveEligibleSelection();

                $selection->product->validateStockForVoucher($selection->voucher);
                $request->validateConfirmedQuote($selection->quote);

                $fields = $request->validateFields($selection);
                $extraPaymentRequired = $selection->quote->requiresExtraPayment();

                if ($extraPaymentRequired) {
                    $this->authorize('createExtraPayment', [
                        ProductReservation::class, $selection->product, $selection->voucher,
                    ]);
                }

                $reservation = Voucher::createReservationFromSelection(
                    $selection,
                    $fields,
                    creator: $request->identity(),
                );

                if (!$extraPaymentRequired && $reservation->canAutoAccept()) {
                    $reservation->acceptProvider();
                }

                return $reservation;
            },
            requester: $request->identity(),
            passId: $request->validated('pass_id'),
        );

        if (!$reservation->requiresExtraPayment()) {
            return ProductReservationResource::create($reservation);
        }

        $payment = $reservation->createExtraPayment($request->implementation());

        if (!$payment) {
            return new JsonResponse([
                'message' => trans('extra-payments.payment.setup_failed'),
            ], 503);
        }

        return new JsonResponse([
            'id' => $reservation->id,
            'checkout_url' => $payment->getCheckoutUrl(),
        ]);
    }

    /**
     * Validate reservation fields before booking.
     *
     * @param ValidateProductReservationFieldsRequest $request
     * @throws Throwable
     * @return void
     */
    public function validateFields(ValidateProductReservationFieldsRequest $request): void
    {
        $selection = $request->resolveEligibleSelection();

        $selection->product->validateStockForVoucher($selection->voucher);
        $request->validateFields($selection);
    }

    /**
     * Validate product reservation request.
     * @param ValidateProductReservationAddressRequest $request
     */
    public function validateAddress(ValidateProductReservationAddressRequest $request): void
    {
    }

    /**
     * Display the specified resource.
     *
     * @param \App\Models\ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ProductReservationResource
     */
    public function show(ProductReservation $productReservation): ProductReservationResource
    {
        $this->authorize('viewAsRequester', $productReservation);

        return ProductReservationResource::create($productReservation);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param ProductReservation $reservation
     * @throws Throwable
     * @return ProductReservationResource
     */
    public function cancel(
        ProductReservation $reservation,
    ): ProductReservationResource {
        $this->authorize('cancelAsRequester', $reservation);

        $canceled = $reservation->cancelByClient(
            fn (ProductReservation $locked) => $this->authorize('viewAsRequester', $locked),
        );

        abort_unless($canceled, 403);

        return ProductReservationResource::create($reservation);
    }

    /**
     * @param ProductReservation $reservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws Throwable
     * @return JsonResponse
     */
    public function checkoutExtraPayment(
        ProductReservation $reservation,
    ): JsonResponse {
        $this->authorize('checkoutExtraPayment', $reservation);

        $extraPayment = $reservation->extra_payment;
        $payment = $extraPayment->getPayment();

        $reservation = ProductReservation::query()->useWritePdo()->findOrFail($reservation->id);
        $this->authorize('checkoutExtraPayment', $reservation);
        abort_unless($reservation->extra_payment->payment_id === $extraPayment->payment_id, 403);

        if (!$payment) {
            abort(503, 'Extra payment not found!');
        }

        if ($payment->isPaid()) {
            abort(503, 'Extra payment already paid!');
        }

        if (!$payment->isOpen()) {
            abort(503, 'Extra payment not open for payment!');
        }

        return new JsonResponse([
            'url' => $payment->getCheckoutUrl(),
        ]);
    }
}
