<?php

namespace App\Http\Controllers\Api\Platform\Organizations;

use App\Exports\FundRequestsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Funds\Requests\ApproveFundRequestsRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\ApproveHouseholdFundRequestRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\ApproveMissedRecordsRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\AssignEmployeeFundRequestRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\DeclineFundRequestsRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\DisregardFundRequestsRequest;
use App\Http\Requests\Api\Platform\Organizations\FundRequests\IndexFundRequestsRequest;
use App\Http\Requests\Api\Platform\Organizations\FundRequests\StoreFundRequestNoteRequest;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\BaseIndexFormRequest;
use App\Http\Resources\Arr\ExportFieldArrResource;
use App\Http\Resources\NoteResource;
use App\Http\Resources\Validator\ValidatorFundRequestResource;
use App\Http\Resources\Validator\ValidatorHouseholdResource;
use App\Models\FundRequest;
use App\Models\Note;
use App\Models\Organization;
use App\Scopes\Builders\FundRequestQuery;
use App\Searches\FundRequestSearch;
use App\Services\FundRequest\HouseholdApproval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class FundRequestsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param IndexFundRequestsRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(
        IndexFundRequestsRequest $request,
        Organization $organization,
    ): AnonymousResourceCollection {
        $this->authorize('viewAnyAsValidator', [FundRequest::class, $organization]);

        $employee = $request->employee($organization);

        $search = (new FundRequestSearch($request->only([
            'q', 'state', 'employee_id', 'from', 'to', 'order_by', 'order_dir', 'assigned',
            'identity_id', 'fund_id',
        ]), FundRequest::query()))->setEmployee($employee);

        $stateGroup = $request->input('state_group');
        $builder = $search->query();
        $query = $stateGroup ? FundRequestQuery::whereGroupState(clone $builder, $stateGroup) : $builder;

        if ($organization->bsn_enabled) {
            $query->with('identity.record_bsn');
        }

        return ValidatorFundRequestResource::queryCollection($query, $request, [
            'viewer' => $employee,
        ])->additional([
            'meta' => [
                'totals' => [
                    'all' => (clone $builder)->count(),
                    'pending' => FundRequestQuery::whereGroupStatePending(clone $builder)->count(),
                    'assigned' => FundRequestQuery::whereGroupStateAssigned(clone $builder)->count(),
                    'resolved' => FundRequestQuery::whereGroupStateResolved(clone $builder)->count(),
                    'expired' => FundRequestQuery::whereGroupStateExpired(clone $builder)->count(),
                ],
            ],
        ]);
    }

    /**
     * Get fund request.
     *
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return ValidatorFundRequestResource
     */
    public function show(
        Organization $organization,
        FundRequest $fundRequest,
    ): ValidatorFundRequestResource {
        $this->authorize('viewAsValidator', [$fundRequest, $organization]);

        return ValidatorFundRequestResource::create($fundRequest, ['detail' => true]);
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return JsonResponse
     */
    public function householdPreview(
        Organization $organization,
        FundRequest $fundRequest,
    ): JsonResponse {
        $this->authorize('reviewHousehold', [$fundRequest, $organization]);

        $preview = resolve(HouseholdApproval::class)->preview($fundRequest);

        return new JsonResponse(ValidatorHouseholdResource::create($preview)->resolve(), headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param ApproveHouseholdFundRequestRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     */
    public function householdApprove(
        ApproveHouseholdFundRequestRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): ValidatorFundRequestResource {
        $this->authorize('reviewHousehold', [$fundRequest, $organization]);

        $approved = $fundRequest->approveHousehold(
            $request->user(),
            $request->validated('note'),
            $request->validated('preview_version'),
            $request->validated('print_requested'),
        );

        return ValidatorFundRequestResource::create($approved);
    }

    /**
     * Get fund request.
     *
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return JsonResponse
     */
    public function formula(
        Organization $organization,
        FundRequest $fundRequest,
    ): JsonResponse {
        $this->authorize('approveAsValidator', [$fundRequest, $organization]);

        return new JsonResponse($fundRequest->formulaPreview());
    }

    /**
     * Preview profile changes from approval.
     *
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws AuthorizationException
     * @throws ValidationException
     * @return JsonResponse
     */
    public function profileCopyPreview(Organization $organization, FundRequest $fundRequest): JsonResponse
    {
        $this->authorize('copyToProfileAsValidator', [$fundRequest, $organization]);

        return new JsonResponse($fundRequest->profileCopyPreview());
    }

    /**
     * Assign fund request to employee.
     *
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     */
    public function assign(
        BaseFormRequest $request,
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('assignAsValidator', [$locked, $organization]);
            $locked->assignEmployee($request->employee($organization));

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * Resign employee from fund request.
     *
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     * @noinspection PhpUnused
     */
    public function resign(
        BaseFormRequest $request,
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('resignAsValidator', [$locked, $organization]);
            $locked->resignEmployee($request->employee($organization));

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * Update the specified resource in storage.
     *
     * @param ApproveFundRequestsRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     */
    public function approve(
        ApproveFundRequestsRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): ValidatorFundRequestResource {
        $this->authorize('approveAsValidator', [$fundRequest, $organization]);

        $data = $request->input('fund_amount_preset_id') ?
            $request->safe()->only(['fund_amount_preset_id']) :
            $request->safe()->only(['amount']);

        $fundRequest->approve(
            employee: $request->employee($organization),
            attributes: $data,
            note: $request->validated('note'),
            copyToProfile: $request->boolean('copy_to_profile'),
        );

        return ValidatorFundRequestResource::create($fundRequest);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param DeclineFundRequestsRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     */
    public function decline(
        DeclineFundRequestsRequest $request,
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('resolveAsValidator', [$locked, $organization]);
            $locked->decline($request->input('note'));

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * Update the specified resource in storage.
     *
     * @param DisregardFundRequestsRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     * @noinspection PhpUnused
     */
    public function disregard(
        DisregardFundRequestsRequest $request,
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('disregard', [$locked, $organization]);
            $locked->disregard($request->input('note'), $request->input('notify'));

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * Update the specified resource in storage.
     *
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     * @noinspection PhpUnused
     */
    public function disregardUndo(
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        $this->authorize('disregardUndo', [$fundRequest, $organization]);

        return ValidatorFundRequestResource::create($fundRequest->disregardUndo());
    }

    /**
     * @param Organization $organization
     * @return AnonymousResourceCollection
     * @noinspection PhpUnused
     */
    public function getExportFields(Organization $organization): AnonymousResourceCollection
    {
        $this->authorize('exportAnyAsValidator', [FundRequest::class, $organization]);

        return ExportFieldArrResource::collection(FundRequestsExport::getExportFields());
    }

    /**
     * @param IndexFundRequestsRequest $request
     * @param Organization $organization
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @throws \PhpOffice\PhpSpreadsheet\Exception
     * @throws \PhpOffice\PhpSpreadsheet\Writer\Exception
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     * @noinspection PhpUnused
     */
    public function export(
        IndexFundRequestsRequest $request,
        Organization $organization
    ): BinaryFileResponse {
        $this->authorize('exportAnyAsValidator', [FundRequest::class, $organization]);

        $fields = $request->input('fields', FundRequestsExport::getExportFieldsRaw());
        $employee = $request->employee($organization);

        $search = (new FundRequestSearch($request->only([
            'q', 'state', 'employee_id', 'from', 'to', 'order_by', 'order_dir', 'assigned',
        ]), FundRequest::query()))->setEmployee($employee);

        $fileData = new FundRequestsExport($search->query(), $fields, $organization->bsn_enabled ? $employee->id : null);
        $fileName = date('Y-m-d H:i:s') . '.' . $request->input('data_format', 'xls');

        return resolve('excel')->download($fileData, $fileName);
    }

    /**
     * @param AssignEmployeeFundRequestRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     * @noinspection PhpUnused
     */
    public function assignEmployee(
        AssignEmployeeFundRequestRequest $request,
        Organization $organization,
        FundRequest $fundRequest
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('assignEmployeeAsSupervisor', [$locked, $organization]);

            $locked->assignEmployee(
                $organization->employees()->findOrFail($request->input('employee_id')),
                $request->employee($organization),
            );

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return ValidatorFundRequestResource
     * @noinspection PhpUnused
     */
    public function resignEmployee(
        BaseFormRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): ValidatorFundRequestResource {
        return $fundRequest->withRequestLock(function (FundRequest $locked) use ($request, $organization) {
            $this->authorize('resignEmployeeAsSupervisor', [$locked, $organization]);
            $locked->resignEmployee($locked->employee, $request->employee($organization));

            return ValidatorFundRequestResource::create($locked);
        });
    }

    /**
     * Display the specified resource.
     *
     * @param BaseIndexFormRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws AuthorizationException
     * @return AnonymousResourceCollection
     * @noinspection PhpUnused
     */
    public function notes(
        BaseIndexFormRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): AnonymousResourceCollection {
        $this->authorize('viewAnyNoteAsValidator', [$fundRequest, $organization]);

        return NoteResource::queryCollection($fundRequest->notes()->whereRelation('employee', [
            'organization_id' => $organization->id,
        ]), $request);
    }

    /**
     * Display the specified resource.
     *
     * @param StoreFundRequestNoteRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @throws AuthorizationException
     * @return NoteResource
     * @noinspection PhpUnused
     */
    public function storeNote(
        StoreFundRequestNoteRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): NoteResource {
        $this->authorize('storeNoteAsValidator', [$fundRequest, $organization]);

        return NoteResource::create($fundRequest->addNote(
            $request->input('description'),
            $request->employee($organization),
        ));
    }

    /**
     * Display the specified resource.
     *
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @param Note $note
     * @throws AuthorizationException
     * @return JsonResponse
     * @noinspection PhpUnused
     */
    public function destroyNote(
        Organization $organization,
        FundRequest $fundRequest,
        Note $note,
    ): JsonResponse {
        $this->authorize('destroyNoteAsValidator', [$fundRequest, $organization, $note]);

        $note->delete();

        return new JsonResponse();
    }

    /**
     * @param ApproveMissedRecordsRequest $request
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @return ValidatorFundRequestResource
     */
    public function approveMissedRecords(
        ApproveMissedRecordsRequest $request,
        Organization $organization,
        FundRequest $fundRequest,
    ): ValidatorFundRequestResource {
        $this->authorize('approveMissedRecords', [$fundRequest, $organization]);

        $fundRequest->approveMissedRecords($request->employee($organization), $request->input('note'));

        return ValidatorFundRequestResource::create($fundRequest);
    }
}
