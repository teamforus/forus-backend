<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\ProductReservations\IndexProductReservationsRequest;
use App\Http\Requests\Api\Platform\ProductReservations\StoreProductReservationRequest;
use App\Http\Requests\Api\Platform\ProductReservations\ValidateProductReservationAddressRequest;
use App\Http\Requests\Api\Platform\ProductReservations\ValidateProductReservationFieldsRequest;
use App\Http\Resources\ProductReservationResource;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Searches\ProductReservationsSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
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
        $this->authorize('create', ProductReservation::class);

        try {
            $reservation = Voucher::withReservationBookingLock(
                $request->validated('voucher_id'),
                $request->validated('product_id'),
                fn (Voucher $voucher, Product $product) => $this->book($request, $voucher, $product),
            );

            if (!$reservation->requiresExtraPayment()) {
                return ProductReservationResource::create($reservation);
            }

            // release the funding voucher and product before contacting Mollie
            $payment = $reservation->createExtraPayment($request->implementation());

            if (!$payment) {
                return new JsonResponse([
                    'message' => 'Could prepare the extra payment.',
                ], 503);
            }

            return new JsonResponse([
                'id' => $reservation->id,
                'checkout_url' => $payment->getCheckoutUrl(),
            ]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error($exception);
        }

        return new JsonResponse([
            'message' => 'Something went wrong, please try again later.',
        ], 503);
    }

    /**
     * Validate product reservation request.
     * @param ValidateProductReservationFieldsRequest $request
     */
    public function storeValidateFields(ValidateProductReservationFieldsRequest $request): void
    {
    }

    /**
     * Validate product reservation request.
     * @param ValidateProductReservationAddressRequest $request
     */
    public function storeValidateAddress(ValidateProductReservationAddressRequest $request): void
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
        $this->authorize('view', $productReservation);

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

        abort_unless($reservation->cancelByClient(), 403);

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

        $payment = $reservation->extra_payment?->getPayment();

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

    /**
     * @param StoreProductReservationRequest $request
     * @param Voucher $voucher
     * @param Product $product
     * @throws Throwable
     * @return ProductReservation
     */
    private function book(
        StoreProductReservationRequest $request,
        Voucher $voucher,
        Product $product,
    ): ProductReservation {
        Validator::make($request->all(), $request->rules(), $request->messages(), $request->attributes())->validate();

        $postCode = $request->input('postal_code') ?: '';
        $approval = $product->getFundProviderProduct($voucher->fund);
        $extraPaymentRequired = $voucher->needsOnlineExtraPayment($product, $approval);

        if ($extraPaymentRequired) {
            $this->authorize('createExtraPayment', [ProductReservation::class, $product, $voucher]);
        }

        $reservationFields = [
            ...($product->isReservationPhoneFieldRequested() ? $request->only([
                'phone',
            ]) : []),
            ...($product->isReservationBirthDateFieldRequested() ? $request->only([
                'birth_date',
            ]) : []),
            ...($product->reservation_fields_enabled ? $request->only([
                'custom_fields',
            ]) : []),
            ...($product->isReservationAddressFieldRequested() ? [
                ...$request->only([
                    'street', 'house_nr', 'house_nr_addition', 'city',
                ]),
                ...Arr::whereNotNull([
                    'postal_code' => strtoupper(preg_replace("/\s+/", '', $postCode)),
                ]),
            ] : []),
        ];

        $reservation = $voucher->reserveProduct(
            product: $product,
            extraData: [
                ...$request->only('first_name', 'last_name', 'user_note'),
                ...$reservationFields,
            ],
            hasExtraPayment: $extraPaymentRequired,
            allowExternalPayment: $request->isWebshop(),
        );

        if (!$extraPaymentRequired && $reservation->canAutoAccept()) {
            $reservation->acceptProvider();
        }

        return $reservation;
    }
}
