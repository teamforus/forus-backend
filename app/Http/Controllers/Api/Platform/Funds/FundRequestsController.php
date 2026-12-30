<?php

namespace App\Http\Controllers\Api\Platform\Funds;

use App\Events\FundRequests\FundRequestCreated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Funds\Requests\IndexFundRequestsRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\StoreFundRequestRequest;
use App\Http\Requests\Api\Platform\Funds\Requests\StoreFundRequestValidationRequest;
use App\Http\Resources\FundRequestResource;
use App\Models\Fund;
use App\Models\FundRequest;
use App\Services\FundRequest\HouseholdMembership;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Throwable;

class FundRequestsController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @param IndexFundRequestsRequest $request
     * @param Fund $fund
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(
        IndexFundRequestsRequest $request,
        Fund $fund
    ): AnonymousResourceCollection {
        $this->authorize('viewAnyAsRequester', [FundRequest::class, $fund]);

        return FundRequestResource::queryCollection($fund->fund_requests()->where([
            'identity_id' => $request->auth_id(),
        ]), $request);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param StoreFundRequestRequest $request
     * @param Fund $fund
     * @throws Throwable
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return FundRequestResource
     */
    public function store(
        StoreFundRequestRequest $request,
        Fund $fund,
    ): FundRequestResource {
        if ($fund->usesHouseholdForm()) {
            $fundRequest = resolve(HouseholdMembership::class)->submit(
                $fund,
                $request->identity(),
                $request->householdAnswers(),
                $request->validated('records'),
                $request->validated('contact_information'),
            );

            FundRequestCreated::dispatch($fundRequest);

            return FundRequestResource::create($fundRequest);
        }

        $this->authorize('check', $fund);
        $this->authorize('createAsRequester', [FundRequest::class, $fund]);

        $prefills = $request->getIConnectPrefills($fund);

        $fundRequest = DB::transaction(function () use ($request, $fund, $prefills): FundRequest {
            $fundRequest = $fund->makeFundRequest(
                $request->identity(),
                $request->input('records'),
                $request->input('contact_information'),
                $prefills,
            );

            if ($type = $fund->fund_config->getApplicationPhysicalCardRequestType()) {
                $fundRequest->makePhysicalCardRequest([
                    'address' => $request->input('physical_card_request_address.street'),
                    'house' => $request->input('physical_card_request_address.house_nr'),
                    'house_addition' => $request->input('physical_card_request_address.house_nr_addition'),
                    'postcode' => $request->input('physical_card_request_address.postal_code'),
                    'city' => $request->input('physical_card_request_address.city'),
                    'physical_card_type_id' => $type->id,
                ]);
            }

            return $fundRequest;
        });

        FundRequestCreated::dispatch($fundRequest, $prefills['response'] ?? null);

        return FundRequestResource::create($fundRequest);
    }

    /**
     * @param StoreFundRequestValidationRequest $request
     * @param Fund $fund
     * @noinspection PhpUnused
     */
    public function storeValidate(
        StoreFundRequestValidationRequest $request,
        Fund $fund
    ): void {
    }

    /**
     * Display the specified resource.
     *
     * @param Fund $fund
     * @param FundRequest $fundRequest
     * @throws \Illuminate\Auth\Access\AuthorizationException
     * @return FundRequestResource
     */
    public function show(Fund $fund, FundRequest $fundRequest): FundRequestResource
    {
        $this->authorize('viewAsRequester', [$fundRequest, $fund]);

        return FundRequestResource::create($fundRequest);
    }
}
