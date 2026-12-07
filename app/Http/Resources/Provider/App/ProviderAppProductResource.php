<?php

namespace App\Http\Resources\Provider\App;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\MediaResource;
use App\Http\Resources\OrganizationBasicResource;
use App\Http\Resources\ProductCategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Enums\ProductPaymentSource;
use App\Models\FundProviderProduct;
use App\Models\Product;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * @property Product|null $resource
 */
class ProviderAppProductResource extends ProductResource
{
    public const array LOAD = [];

    public const array LOAD_NESTED = [
        'photos' => MediaResource::class,
        'organization' => OrganizationBasicResource::class,
        'fund_provider_products.product.photos' => MediaResource::class,
        'fund_provider_products.product.product_category' => ProductCategoryResource::class,
        'fund_provider_products.product.organization' => OrganizationBasicResource::class,
        'fund_provider_products.fund_provider.fund.organization' => OrganizationBasicResource::class,
    ];

    protected ?Voucher $voucher = null;
    protected ?bool $reservable = null;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $data = $this->baseFields($this->resource);
        $fundProviderProduct = $this->resource->getFundProviderProduct($this->voucher->fund);

        if ($fundProviderProduct) {
            return [
                ...$this->toArrayFundProviderProduct($fundProviderProduct),
                ...$this->reservationPaymentData($fundProviderProduct),
            ];
        }

        return [
            ...$data,
            ...$this->resource->only([
                'description', 'product_category_id', ...self::SCANNING_AND_RESERVATION_FIELDS,
            ]),
            'photo' => MediaResource::create($this->resource->photos[0] ?? null),
            'photos' => MediaResource::collection($this->resource->photos),
            'organization' => new OrganizationBasicResource($this->resource->organization),
            'description_html' => $this->resource->description_html,
            'price_user' => currency_format(0),
            'price_user_locale' => 'Gratis',
            'sponsor_subsidy' => Arr::get($data, 'price'),
            'sponsor_subsidy_locale' => Arr::get($data, 'price_locale'),
            ...$this->reservationPaymentData(null),
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @param FundProviderProduct $fundProviderProduct
     * @return array
     */
    public function toArrayFundProviderProduct(FundProviderProduct $fundProviderProduct): array
    {
        $product = $fundProviderProduct->product;
        $fund = $fundProviderProduct->fund_provider->fund;
        $payment_required = $product->price_type === $product::PRICE_TYPE_REGULAR;

        $price = $product->price;
        $price_user = max($product->price - $fundProviderProduct->amount, 0);
        $price_user_local = $payment_required ? 'Prijs: ' . currency_format_locale($price_user) : $product->price_locale;
        $sponsor_subsidy = $fundProviderProduct->amount;

        return [
            ...$product->only([
                'id', 'name', 'sold_out', 'organization_id', 'expired', 'unlimited_stock',
                'price_type', 'price_discount',
            ]),
            'price' => currency_format($price),
            'price_locale' => $product->price_locale,
            'price_user' => currency_format($price_user),
            'price_user_locale' => $price_user_local,
            'sponsor_subsidy' => currency_format($sponsor_subsidy),
            'sponsor_subsidy_locale' => currency_format_locale($sponsor_subsidy),

            'expire_at' => $product->expire_at ? $product->expire_at->format('Y-m-d') : '',
            'expire_at_locale' => format_date_locale($product->expire_at ?? null),

            'photo' => new MediaResource($product->photos[0] ?? null),
            'sponsor' => new OrganizationBasicResource($fund->organization),
            'organization' => new OrganizationBasicResource($product->organization),
            'product_category' => new ProductCategoryResource($product->product_category),
        ];
    }

    /**
     * @param FundProviderProduct|null $deal
     * @return array
     */
    private function reservationPaymentData(?FundProviderProduct $deal): array
    {
        if (!$this->reservable || !BaseFormRequest::createFrom(request())->isDashboard()) {
            return [];
        }

        $payment = $deal?->payment_source === ProductPaymentSource::External
            ? $deal->externalPaymentAmounts($this->resource->price)
            : null;

        return [
            'payment_source' => $deal?->payment_source ?? ProductPaymentSource::Voucher,
            ...$payment ? [
                'price_user' => $payment->amountExternal,
                'price_user_locale' => currency_format_locale($payment->amountExternal),
            ] : [],
        ];
    }
}
