<?php

namespace App\Http\Resources\Provider\App;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\BaseJsonResource;
use App\Http\Resources\MediaCompactResource;
use App\Http\Resources\OrganizationBasicResource;
use App\Models\Fund;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Voucher;
use App\Scopes\Builders\OrganizationQuery;
use App\Scopes\Builders\ProductQuery;
use App\Scopes\Builders\VoucherQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * @property Voucher $resource
 */
class ProviderAppVoucherResource extends BaseJsonResource
{
    public const array LOAD = [
        'fund.organization',
        'fund.fund_config',
        'product_reservation.product_voucher',
        'product_reservation.voucher',
        'product_reservation.product',
        'product_reservation.fund_provider_product_with_trashed.fund_provider',
    ];

    public const array LOAD_NESTED = [
        'fund.logo' => MediaCompactResource::class,
        'product' => ProviderAppProductResource::class,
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
                'identity_id', 'fund_id',
            ]),
            'type' => 'regular',
            'fund' => $this->fundDetails($fund),
            'address' => $voucher->address,
            'allowed_organizations' => $this->getAllowedOrganizations($voucher, $identityAddress),
            'allowed_product_organizations' => $this->getAllowedProductOrganizations($voucher, $identityAddress),
            ...$useAsProvider ? [
                'amount' => currency_format($voucher->amount_available),
                'amount_locale' => currency_format_locale($voucher->amount_available),
                'amount_visible' => $fund->fund_config?->voucher_amount_visible,
            ] : [],
            ...$this->timestamps($voucher, 'created_at'),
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

        $productData = ProviderAppProductResource::create($voucher->product, [
            'voucher' => $voucher,
        ]);

        return [
            ...$voucher->only([
                'identity_id', 'fund_id',
            ]),
            'type' => 'product',
            'address' => $voucher->address,
            'fund' => $this->fundDetails($voucher->fund),
            'allowed_organizations' => $this->getAllowedOrganizations($voucher, $identityAddress),
            'product' => $productData,
            ...$this->timestamps($voucher, 'created_at'),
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
                'id', 'name', 'state', 'type',
            ]),
            'organization' => (new OrganizationBasicResource($fund->organization))->toArray($this->request),
            'logo' => (new MediaCompactResource($fund->logo))->toArray($this->request),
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

            $childVouchers = VoucherQuery::whereProductVouchersScannableByLegacyProvider(
                $voucher->product_vouchers()->getQuery(),
                $identityAddress,
                $voucher->fund_id,
                null,
            );

            $builder->orWhereHas('products', function (Builder $products) use ($childVouchers) {
                $products->whereIn('products.id', $childVouchers->select('vouchers.product_id'));
            });
        });

        return $this->organizationsQueryToList($builder);
    }

    /**
     * @param Builder $builder
     * @return Collection
     */
    protected function organizationsQueryToList(Builder $builder): Collection
    {
        $organizations = $builder->orderBy('name')->get();

        return $organizations->map(fn (Organization $organization) => [
            ...$organization->only([
                'id', 'name',
            ]),
            'logo' => (new MediaCompactResource($organization->logo))->toArray($this->request),
        ]);
    }
}
