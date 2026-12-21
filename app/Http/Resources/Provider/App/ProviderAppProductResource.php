<?php

namespace App\Http\Resources\Provider\App;

use App\Http\Requests\BaseFormRequest;
use App\Http\Resources\MediaResource;
use App\Http\Resources\OrganizationBasicResource;
use App\Http\Resources\ProductCategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Data\ProductExternalPayment;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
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
        $product = $this->resource;
        $reservation = $this->voucher->product_reservation;

        $fundProviderProduct = $reservation
            ? $reservation->fund_provider_product_with_trashed
            : $product->getFundProviderProduct($this->voucher->fund);

        if ($reservation) {
            $product = clone $product;

            $product->forceFill($reservation->only([
                'price', 'price_type', 'price_discount',
            ]));
        }

        if ($fundProviderProduct) {
            return [
                ...$this->toArrayFundProviderProduct($fundProviderProduct, $product),
                ...$this->reservationPaymentData($fundProviderProduct),
            ];
        }

        $data = $this->baseFields($product);

        return [
            ...$data,
            ...$product->hasDiscountPriceType() ? $product->only([
                'price_type', 'price_discount',
            ]) : [],
            ...$this->resource->only([
                'description', 'product_category_id', ...self::SCANNING_AND_RESERVATION_FIELDS,
            ]),
            'photo' => MediaResource::create($this->resource->photos[0] ?? null),
            'photos' => MediaResource::collection($this->resource->photos),
            'organization' => new OrganizationBasicResource($this->resource->organization),
            'description_html' => $this->resource->description_html,
            'price_user' => currency_format(0),
            'price_user_locale' => $product->hasDiscountPriceType() ? $product->price_locale : 'Gratis',
            'sponsor_subsidy' => Arr::get($data, 'price'),
            'sponsor_subsidy_locale' => $product->hasDiscountPriceType()
                ? currency_format_locale(0)
                : Arr::get($data, 'price_locale'),
            ...$this->reservationPaymentData(null),
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @param FundProviderProduct $fundProviderProduct
     * @param Product $product
     * @return array
     */
    public function toArrayFundProviderProduct(FundProviderProduct $fundProviderProduct, Product $product): array
    {
        $fund = $this->voucher->fund;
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

        $paymentSource = $this->resource->paymentSourceFor($deal);
        $requiresPrice = ProductPriceType::forProduct($this->resource)->requiresCheckoutPrice();

        $payment = $paymentSource === ProductPaymentSource::External && !$requiresPrice
            ? ProductExternalPayment::forPrice($this->resource->price, $deal)
            : null;

        return [
            'payment_source' => $paymentSource,
            'checkout_price_required' => $requiresPrice,
            'acceptable' => $this->resource->reservationPaymentError(
                $this->voucher->fund,
                $deal,
                allowExternalPayment: true,
                forImmediateAcceptance: true,
            ) === null,
            ...$payment ? [
                'price_user' => $payment->amountExternal,
                'price_user_locale' => currency_format_locale($payment->amountExternal),
            ] : [],
        ];
    }
}
