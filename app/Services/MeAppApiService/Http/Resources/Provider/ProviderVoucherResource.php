<?php

namespace App\Services\MeAppApiService\Http\Resources\Provider;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\Small\MediaSmallResource;
use App\Models\Enums\FundState;
use App\Models\Enums\FundType;
use App\Models\Fund;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Voucher;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\ProductQuery;
use App\Services\MeAppApiService\Http\Resources\MobileBaseJsonResource;
use App\Services\MeAppApiService\Http\Resources\Shared\OrganizationResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * @property-read Voucher $resource
 */
class ProviderVoucherResource extends MobileBaseJsonResource
{
    public const array LOAD = [
        'fund.fund_config',
        'product_vouchers.product_reservation',
        'product_reservation.product',
    ];

    public const array LOAD_NESTED = [
        'fund.logo' => MediaSmallResource::class,
        'fund.organization' => OrganizationResource::class,
        'product' => ProviderProductResource::class,
    ];

    protected BaseFormRequest $request;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array|null
     */
    public function toArray(Request $request): ?array
    {
        $this->request = BaseFormRequest::createFrom($request);

        $voucher = $this->resource;

        $useAsProvider = Gate::allows('useAsProvider', $voucher);
        $identityAddress = $this->request->auth_address();

        if ($voucher->isProductType()) {
            return $useAsProvider ? $this->productVoucher($voucher, $identityAddress) : null;
        }

        return $this->regularVoucher($identityAddress, $voucher, $useAsProvider);
    }

    /**
     * Transform the resource into an array.
     *
     * @param string $identityAddress
     * @param Voucher $voucher
     * @param bool $useAsProvider
     * @return array
     */
    protected function regularVoucher(
        string $identityAddress,
        Voucher $voucher,
        bool $useAsProvider = false
    ): array {
        $fund = $voucher->fund;

        return [
            ...$voucher->only([
                'fund_id',
            ]),
            'type' => 'regular',
            'fund' => $this->fundDetails($fund),
            'address' => $voucher->address,
            'allowed_organizations' => $this->getAllowedOrganizations($voucher, $identityAddress),
            'allowed_product_organizations' => $this->getAllowedProductOrganizations($voucher, $identityAddress),
            'amount' => $useAsProvider ? currency_format($voucher->amount_available) : null,
            'amount_locale' => $useAsProvider ? currency_format_locale($voucher->amount_available) : null,
            'amount_visible' => $useAsProvider ? $fund->fund_config?->voucher_amount_visible : null,
            ...$this->makeTimestamps($voucher->only([
                'created_at',
            ])),
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @param Voucher $voucher
     * @param string $identityAddress
     * @return array
     */
    protected function productVoucher(Voucher $voucher, string $identityAddress): array
    {

        return [
            ...$voucher->only([
                'fund_id',
            ]),
            'type' => 'product',
            'address' => $voucher->address,
            'fund' => $this->fundDetails($voucher->fund),
            'allowed_organizations' => $this->getAllowedOrganizations($voucher, $identityAddress),
            'product' => ProviderProductResource::create($voucher->product, [
                'voucher' => $voucher,
            ]),
            ...$this->makeTimestamps($voucher->only([
                'created_at',
            ])),
        ];
    }

    /**
     * @param Fund $fund
     * @return array
     */
    protected function fundDetails(Fund $fund): array
    {
        return [
            ...$fund->only([
                'id', 'name',
            ]),
            'state' => FundState::forFund($fund),
            'type' => FundType::forFund($fund),
            'organization' => (new OrganizationResource($fund->organization))->toArray($this->request),
            'logo' => (new MediaSmallResource($fund->logo))->toArray($this->request),
        ];
    }

    /**
     * @param Voucher $voucher
     * @param string|null $identityAddress
     * @return Collection
     */
    protected function getAllowedOrganizations(Voucher $voucher, ?string $identityAddress): Collection
    {
        $builder = Organization::where(static function (Builder $builder) use ($voucher, $identityAddress) {
            OrganizationQuery::whereHasPermissionToScanVoucher($builder, $identityAddress, $voucher);

            if ($voucher->product_id) {
                $builder->where('organizations.id', $voucher->product->organization_id);
            }
        });

        return $this->organizationsQueryToList($builder);
    }

    /**
     * @param Voucher $voucher
     * @param string|null $identityAddress
     * @return Collection
     */
    protected function getAllowedProductOrganizations(Voucher $voucher, ?string $identityAddress): Collection
    {
        $builder = Organization::where(static function (Builder $builder) use ($voucher, $identityAddress) {
            // Has products available for purchase
            $builder->where(function (Builder $builder) use ($voucher, $identityAddress) {
                OrganizationQuery::whereHasPermissions($builder, $identityAddress, Permission::SCAN_VOUCHERS);

                // Product approved to be bought by target voucher
                $builder->whereHas('products', function (Builder $builder) use ($voucher) {
                    ProductQuery::whereAvailableForVoucher($builder, $voucher, null, false);
                });
            });

            foreach ($voucher->product_vouchers as $product_voucher) {
                if ($product_voucher->product_reservation?->usesExternalPayment()) {
                    continue;
                }

                // Or where at least one of the product vouchers is available for usage
                $builder->orWhere(function (Builder $builder) use ($identityAddress, $product_voucher) {
                    OrganizationQuery::whereHasPermissionToScanVoucher($builder, $identityAddress, $product_voucher);
                });
            }
        });

        return $this->organizationsQueryToList($builder);
    }

    /**
     * @param Builder $builder
     * @return Collection
     */
    protected function organizationsQueryToList(Builder $builder): Collection
    {
        $organizations = $builder->with(['logo', ...MediaSmallResource::load('logo')])->orderBy('name')->get();

        return $organizations->map(fn (Organization $organization) => [
            ...$organization->only([
                'id', 'name',
            ]),
            'logo' => (new MediaSmallResource($organization->logo))->toArray($this->request),
        ]);
    }
}
