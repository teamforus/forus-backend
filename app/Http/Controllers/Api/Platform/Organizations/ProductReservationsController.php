<?php

namespace App\Http\Controllers\Api\Platform\Organizations;

use App\Events\Organizations\OrganizationDataExported;
use App\Exports\ProductReservationsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\AcceptProductReservationRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\FetchExtraPaymentProductReservationsRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\IndexProductReservationsRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\RefundExtraPaymentProductReservationRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\RejectProductReservationRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\StoreProductReservationBatchRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\StoreProductReservationNoteRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\StoreProductReservationRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\StoreReservationProviderMessageRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\UpdateProductReservationFieldRequest;
use App\Http\Requests\Api\Platform\Organizations\ProductReservations\UpdateProductReservationRequest;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\BaseIndexFormRequest;
use App\Http\Resources\Arr\ExportFieldArrResource;
use App\Http\Resources\NoteResource;
use App\Http\Resources\Provider\ProviderProductReservationResource;
use App\Http\Resources\ProviderMessageResource;
use App\Models\Note;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ProviderMessage;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Scopes\Builders\ProductReservationQuery;
use App\Scopes\Builders\VoucherQuery;
use App\Searches\ProductReservationsSearch;
use App\Services\MollieService\Exceptions\MollieException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ProductReservationsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param IndexProductReservationsRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return AnonymousResourceCollection
     */
    public function index(
        IndexProductReservationsRequest $request,
        Organization $organization
    ): AnonymousResourceCollection {
        $this->authorize('show', $organization);
        $this->authorize('viewAnyProvider', [ProductReservation::class, $organization]);

        $query = ProductReservation::where(function (Builder $builder) {
            $builder->where('state', '!=', ProductReservation::STATE_PENDING);
            $builder->orWhere(function (Builder $builder) {
                $builder->where('state', ProductReservation::STATE_PENDING);
                $builder->whereHas('voucher', function (Builder $builder) {
                    VoucherQuery::whereActive($builder);
                });
            });
        });

        $search = new ProductReservationsSearch([
            ...$request->only([
                'q', 'state', 'from', 'to', 'organization_id', 'product_id', 'fund_id', 'archived',
                'order_by', 'order_dir',
            ]),
            'q_type' => 'provider',
        ], ProductReservationQuery::whereProviderFilter($query, $organization->id));

        return ProviderProductReservationResource::queryCollection($search->query());
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param StoreProductReservationRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws Throwable
     * @return ProviderProductReservationResource
     */
    public function store(
        StoreProductReservationRequest $request,
        Organization $organization
    ): ProviderProductReservationResource {
        $this->authorize('createProvider', [ProductReservation::class, $organization]);

        $reservation = $this->bookAndAccept($request, $organization, $request->validated());

        return ProviderProductReservationResource::create($reservation);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param StoreProductReservationBatchRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws Throwable
     * @return array
     */
    public function storeBatch(
        StoreProductReservationBatchRequest $request,
        Organization $organization,
    ): array {
        $this->authorize('createProviderBatch', [ProductReservation::class, $organization]);

        $file = $request->post('file');
        $reservations = $request->input('reservations');
        $employee = $organization->findEmployee($request->auth_address());

        $createdItems = [];
        $errorsItems = [];

        $event = $employee?->logCsvUpload($employee::EVENT_UPLOADED_RESERVATIONS, $file, $reservations);

        foreach ($reservations as $index => $item) {
            try {
                $createdItems[] = $this->bookAndAccept($request, $organization, $item, $index)->id;
            } catch (ValidationException $exception) {
                $errorsItems["reservations.$index"] = $exception->validator->errors()->all();
            }
        }

        $reservations = ProductReservation::query()->whereIn('id', $createdItems)->get();
        $reserved = ProviderProductReservationResource::createCollection($reservations);

        $event?->forceFill([
            'data->uploaded_file_meta->state' => 'success',
            'data->uploaded_file_meta->created_ids' => $reservations->pluck('id')->toArray(),
        ])?->update();

        return [
            'reserved' => $reserved,
            'errors' => $errorsItems,
        ];
    }

    /**
     * Display the specified resource.
     *
     * @param Organization $organization
     * @param \App\Models\ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ProviderProductReservationResource
     */
    public function show(
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('viewProvider', [$productReservation, $organization]);

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param AcceptProductReservationRequest $request
     * @param Organization $organization
     * @param \App\Models\ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException|Throwable
     * @return ProviderProductReservationResource
     */
    public function accept(
        AcceptProductReservationRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $employee = $organization->findEmployee($request->auth_address());
        $shareNoteByEmail = $request->filled('note') && $request->boolean('share_note_by_email');

        $productReservation->acceptProvider($employee, $request->post('note'), $shareNoteByEmail);

        if ($shareNoteByEmail) {
            $productReservation->provider_messages()->create([
                'type' => ProviderMessage::TYPE_APPROVE_RESERVATION,
                'message' => $request->get('note'),
                'employee_id' => $employee?->id,
                'identity_id' => $productReservation->voucher->identity_id,
            ]);
        }

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param RejectProductReservationRequest $request
     * @param Organization $organization
     * @param \App\Models\ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws Throwable
     * @return ProviderProductReservationResource
     */
    public function reject(
        RejectProductReservationRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $employee = $organization->findEmployee($request->auth_address());
        $shareNoteByEmail = $request->filled('note') && $request->boolean('share_note_by_email');

        $productReservation = $productReservation->rejectOrCancelProvider(
            $employee,
            $request->post('note'),
            $shareNoteByEmail,
        );

        if ($shareNoteByEmail) {
            $productReservation->provider_messages()->create([
                'type' => $productReservation->isCanceledByProvider()
                    ? ProviderMessage::TYPE_CANCEL_RESERVATION
                    : ProviderMessage::TYPE_REJECT_RESERVATION,
                'message' => $request->get('note'),
                'employee_id' => $employee?->id,
                'identity_id' => $productReservation->voucher->identity_id,
            ]);
        }

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return AnonymousResourceCollection
     * @noinspection PhpUnused
     */
    public function getExportFields(
        Organization $organization
    ): AnonymousResourceCollection {
        $this->authorize('show', $organization);
        $this->authorize('viewAnyProvider', [ProductReservation::class, $organization]);

        return ExportFieldArrResource::collection(ProductReservationsExport::getExportFields($organization));
    }

    /**
     * @param IndexProductReservationsRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws \PhpOffice\PhpSpreadsheet\Exception
     * @throws \PhpOffice\PhpSpreadsheet\Writer\Exception
     * @return BinaryFileResponse
     */
    public function export(
        IndexProductReservationsRequest $request,
        Organization $organization
    ): BinaryFileResponse {
        $this->authorize('show', $organization);
        $this->authorize('viewAnyProvider', [ProductReservation::class, $organization]);

        $search = new ProductReservationsSearch($request->only([
            'q', 'state', 'from', 'to', 'organization_id', 'product_id', 'fund_id', 'archived',
        ]), ProductReservationQuery::whereProviderFilter(ProductReservation::query(), $organization->id));

        $exportType = $request->input('data_format', 'xls');
        $fileName = date('Y-m-d H:i:s') . '.' . $exportType;
        $fields = $request->input('fields', ProductReservationsExport::getExportFieldsRaw($organization));
        $exportData = new ProductReservationsExport($search->query(), $fields, $organization);

        OrganizationDataExported::dispatch(
            $organization,
            Organization::EVENT_RESERVATIONS_EXPORTED,
            $fields,
            $exportType,
            $exportData->collection()->count(),
        );

        return resolve('excel')->download($exportData, $fileName);
    }

    /**
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ProviderProductReservationResource
     */
    public function archive(
        BaseFormRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('archive', [$productReservation, $organization]);

        $productReservation->archive($organization->findEmployee($request->auth_address()));

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ProviderProductReservationResource
     * @noinspection PhpUnused
     */
    public function unArchive(
        BaseFormRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('unarchive', [$productReservation, $organization]);

        $productReservation->unArchive($organization->findEmployee($request->auth_address()));

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * @param FetchExtraPaymentProductReservationsRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @throws Throwable
     * @return ProviderProductReservationResource
     */
    public function fetchExtraPayment(
        FetchExtraPaymentProductReservationsRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('fetchExtraPayment', [$productReservation, $organization]);

        try {
            $productReservation->fetchExtraPayment($request->employee($organization));
        } catch (MollieException $e) {
            abort(503, $e->getMessage());
        }

        return ProviderProductReservationResource::create($productReservation->refresh());
    }

    /**
     * @param RefundExtraPaymentProductReservationRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @throws Throwable
     * @return ProviderProductReservationResource|JsonResponse
     */
    public function refundExtraPayment(
        RefundExtraPaymentProductReservationRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource|JsonResponse {
        $this->authorize('show', $organization);
        $this->authorize('refundExtraPayment', [$productReservation, $organization]);

        try {
            $this->authorize('fetchExtraPayment', [$productReservation, $organization]);
            $productReservation->fetchExtraPayment($request->employee($organization));

            $this->authorize('refundExtraPayment', [$productReservation->refresh(), $organization]);

            $productReservation->refundExtraPayment(
                $request->employee($organization),
                $request->post('note'),
                $request->post('share_note_by_email', false),
            );
        } catch (MollieException $e) {
            abort(503, $e->getMessage());
        }

        return ProviderProductReservationResource::create($productReservation->refresh());
    }

    /**
     * @param UpdateProductReservationRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @return ProviderProductReservationResource
     */
    public function update(
        UpdateProductReservationRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('update', [$productReservation, $organization]);

        $productReservation->update($request->only('invoice_number'));

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * @param UpdateProductReservationFieldRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @param ReservationField $field
     * @return ProviderProductReservationResource
     */
    public function updateCustomField(
        UpdateProductReservationFieldRequest $request,
        Organization $organization,
        ProductReservation $productReservation,
        ReservationField $field
    ): ProviderProductReservationResource {
        $this->authorize('show', $organization);
        $this->authorize('updateCustomField', [$productReservation, $organization, $field]);

        $value = $request->get('value');

        $fieldValue = $productReservation->custom_fields()->updateOrCreate([
            'reservation_field_id' => $field->id,
        ], [
            'value' => $field->type === ReservationField::TYPE_FILE ? null : $value,
        ]);

        if ($field->type === ReservationField::TYPE_FILE) {
            $fieldValue->syncFieldFilesByUid(is_array($value) ? $value : []);
        }

        return ProviderProductReservationResource::create($productReservation);
    }

    /**
     * @param BaseIndexFormRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @return AnonymousResourceCollection
     */
    public function notes(
        BaseIndexFormRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): AnonymousResourceCollection {
        $this->authorize('show', $organization);
        $this->authorize('viewAnyNote', [$productReservation, $organization]);

        return NoteResource::queryCollection($productReservation->notes(), $request);
    }

    /**
     * @param StoreProductReservationNoteRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @return NoteResource
     */
    public function storeNote(
        StoreProductReservationNoteRequest $request,
        Organization $organization,
        ProductReservation $productReservation
    ): NoteResource {
        $this->authorize('show', $organization);
        $this->authorize('storeNote', [$productReservation, $organization]);

        return NoteResource::create($productReservation->addNote(
            $request->input('description'),
            $request->employee($organization),
        ));
    }

    /**
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @param Note $note
     * @return JsonResponse
     */
    public function destroyNote(
        Organization $organization,
        ProductReservation $productReservation,
        Note $note,
    ): JsonResponse {
        $this->authorize('show', $organization);
        $this->authorize('destroyNote', [$productReservation, $organization, $note]);

        $note->delete();

        return new JsonResponse();
    }

    /**
     * Display the specified resource.
     *
     * @param BaseIndexFormRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @return AnonymousResourceCollection
     */
    public function providerMessages(
        BaseIndexFormRequest $request,
        Organization $organization,
        ProductReservation $productReservation,
    ): AnonymousResourceCollection {
        $this->authorize('viewAnyProviderMessage', [$productReservation, $organization]);

        return ProviderMessageResource::queryCollection(
            $productReservation->provider_messages()->orderByDesc('created_at')->orderByDesc('id'),
            $request,
        );
    }

    /**
     * @param StoreReservationProviderMessageRequest $request
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @return ProviderMessageResource
     */
    public function storeProviderMessage(
        StoreReservationProviderMessageRequest $request,
        Organization $organization,
        ProductReservation $productReservation,
    ): ProviderMessageResource {
        return ProviderMessageResource::create($productReservation->addProviderMessage(
            $request->input('message'),
            $request->employee($organization),
        ));
    }

    /**
     * @param Organization $organization
     * @param ProductReservation $productReservation
     * @param ProviderMessage $message
     * @throws Throwable
     * @return Response
     */
    public function exportProviderMessage(
        Organization $organization,
        ProductReservation $productReservation,
        ProviderMessage $message
    ): Response {
        $this->authorize('exportProviderMessage', [$productReservation, $message, $organization]);

        return $message->toPdf()->download('email.pdf');
    }

    /**
     * @param StoreProductReservationRequest|StoreProductReservationBatchRequest $request
     * @param Organization $organization
     * @param array $item
     * @param int|null $index
     * @throws Throwable
     * @return ProductReservation
     */
    private function bookAndAccept(
        StoreProductReservationRequest|StoreProductReservationBatchRequest $request,
        Organization $organization,
        array $item,
        ?int $index = null,
    ): ProductReservation {
        $voucherId = Voucher::findByPhysicalCard($item['number'])?->id;

        if (!$voucherId) {
            throw ValidationException::withMessages(['number' => __('validation.exists', ['attribute' => 'number'])]);
        }

        return Voucher::withReservationCreationLock(
            $voucherId,
            $item['product_id'],
            function (Voucher $voucher, Product $product) use ($request, $organization, $item, $index) {
                $product->validateStockForVoucher($voucher);

                if ($request instanceof StoreProductReservationBatchRequest) {
                    $this->authorize('createProviderBatch', [ProductReservation::class, $organization]);
                    $request->validateRows([$index => $item])->validate();
                } else {
                    $this->authorize('createProvider', [ProductReservation::class, $organization]);
                    Validator::make($item, $request->rules())->validate();
                }

                if (Voucher::findByPhysicalCard($item['number'])?->id !== $voucher->id) {
                    throw ValidationException::withMessages([
                        'number' => __('validation.exists', ['attribute' => 'number']),
                    ]);
                }

                $employee = $organization->findEmployee($request->auth_address());

                $reservation = $voucher->reserveProduct(
                    $product,
                    $employee,
                    extraData: Arr::only($item, [
                        'note',
                    ]),
                    allowExternalPayment: $request->isDashboard(),
                    forImmediateAcceptance: true,
                );

                return $reservation->acceptProvider($employee);
            },
        );
    }
}
