<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Platform\Funds\CheckFundRequest;
use App\Http\Requests\Api\Platform\Funds\IndexFundsRequest;
use App\Http\Requests\Api\Platform\Funds\RedeemFundsRequest;
use App\Http\Requests\Api\Platform\Funds\ViewFundRequest;
use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\FundResource;
use App\Http\Resources\PrevalidationResource;
use App\Http\Resources\VoucherResource;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Prevalidation;
use App\Models\Voucher;
use App\Scopes\Builders\ImplementationQuery;
use App\Searches\FundSearch;
use App\Services\IConnectApiService\IConnectPrefill;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class FundsController extends Controller
{
    /**
     * Display a listing of all active funds.
     *
     * @param IndexFundsRequest $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(IndexFundsRequest $request): AnonymousResourceCollection
    {
        $query = (new FundSearch($request->only([
            'tag', 'tag_id', 'organization_id', 'fund_id', 'fund_ids', 'q', 'implementation_id',
            'with_external', 'has_products', 'has_providers', 'order_by', 'order_dir',
            'tag_ids', 'organization_ids', 'organization_scope', 'in_wallet',
        ]), ImplementationQuery::queryFundsByState(Fund::STATE_ACTIVE)))->query($request->user()?->id);

        $organizations = Organization::whereIn('id', (clone $query)->select('organization_id'))->get();
        $organizations = $organizations->map(fn (Organization $item) => $item->only('id', 'name'));
        $meta = compact('organizations');

        if ($request->input('per_page', false)) {
            return FundResource::queryCollection($query, $request)->additional(compact('meta'));
        }

        return FundResource::createCollection($query->get());
    }

    /**
     * Display the specified resource.
     *
     * @param ViewFundRequest $request
     * @param Fund $fund
     * @return FundResource|null
     */
    public function show(ViewFundRequest $request, Fund $fund): ?FundResource
    {
        return $request->authorize() ? FundResource::create($fund) : null;
    }

    /**
     * @param RedeemFundsRequest $request
     * @throws Throwable
     * @return \Illuminate\Http\JsonResponse
     * @noinspection PhpUnused
     */
    public function redeem(RedeemFundsRequest $request): JsonResponse
    {
        $vouchers = [];
        $prevalidation = $request->getPrevalidation();
        $vouchersAvailable = $request->getAvailableVouchers();

        if ($prevalidation && Gate::allows('redeem', $prevalidation)) {
            $vouchers = DB::transaction(function () use ($request, $prevalidation): array {
                $prevalidation->assignToIdentity($request->identity());

                return $request->implementation()->makeVouchersInApplicableFunds($request->identity());
            });
        }

        // check permissions of all voucher before assigning
        foreach ($vouchersAvailable as $voucher) {
            if (Gate::allows('redeem', $voucher)) {
                $vouchers[] = $voucher->assignToIdentity($request->identity());
            }
        }

        return new JsonResponse([
            'prevalidation' => $prevalidation ? PrevalidationResource::create($prevalidation) : null,
            'vouchers' => VoucherResource::createCollection($vouchers),
        ]);
    }

    /**
     * Apply fund for identity.
     *
     * @param BaseFormRequest $request
     * @param Fund $fund
     * @throws Throwable
     * @return VoucherResource|null
     */
    public function apply(BaseFormRequest $request, Fund $fund): ?VoucherResource
    {
        $voucher = $request->identity()->transactionWithFundAwardLock(function (
            Identity $identity,
        ) use ($fund): ?Voucher {
            $referenceDate = $fund->load('fund_config')->effectiveReferenceDate();
            Gate::forUser($identity)->authorize('apply', [$fund, 'apply', $referenceDate]);

            if ($error = $fund->getResolvingError()) {
                $fund->logError('[invalid_iban_record_keys]', ['action' => 'fund_apply']);
                throw new Exception(App::hasDebugModeEnabled() ? $error : 'Niet beschikbaar.', 403);
            }

            $voucher = $fund->makeVoucher(identity: $identity, referenceDate: $referenceDate);
            $multipleVouchers = $fund->makeFundFormulaMultipleVouchers($identity, referenceDate: $referenceDate);
            $formulaProductVouchers = $fund->makeFundFormulaProductVouchers($identity, referenceDate: $referenceDate);

            $additionalVouchers = [...$formulaProductVouchers, ...$multipleVouchers];

            return $voucher ?: Arr::first($additionalVouchers) ?: $fund->vouchers()->where([
                'identity_id' => $identity->id,
            ])->first();
        });

        return $voucher ? VoucherResource::create($voucher) : null;
    }

    /**
     * Apply fund for identity.
     *
     * @param CheckFundRequest $request
     * @param Fund $fund
     * @throws Throwable
     * @return JsonResponse
     */
    public function check(CheckFundRequest $request, Fund $fund): JsonResponse
    {
        $this->authorize('check', $fund);

        $vouchers = Voucher::assignAvailableToIdentityByBsn($request->identity());

        [$prevalidations, $issuedVouchers] = DB::transaction(function () use ($request): array {
            $count = Prevalidation::assignAvailableToIdentityByBsn($request->identity());
            $issued = $count > 0 ? $request->implementation()->makeVouchersInApplicableFunds($request->identity()) : [];

            return [$count, $issued];
        });

        $prevalidation_vouchers = $prevalidations > 0 ? VoucherResource::createCollection($issuedVouchers) : [];

        $hasBackoffice = $fund->fund_config && $fund->organization->backoffice_available;

        $backofficeResponse = $fund->checkBackofficeIfAvailable($request->identity());
        $backoffice = $hasBackoffice ? $fund->backofficeResponseToData($backofficeResponse) : null;

        return new JsonResponse(compact(
            'backoffice',
            'vouchers',
            'prevalidations',
            'prevalidation_vouchers'
        ));
    }

    /**
     * @param BaseFormRequest $request
     * @param Fund $fund
     * @throws Throwable
     * @return JsonResponse
     */
    public function getPrefills(BaseFormRequest $request, Fund $fund): JsonResponse
    {
        $this->authorize('viewPersonBsnApiRecords', $fund);

        $response = Arr::only(IConnectPrefill::getBsnApiPrefills($fund, $request->identity()->bsn), [
            'error', 'person', 'partner', 'children', 'children_groups_counts',
        ]);

        return new JsonResponse($response);
    }
}
