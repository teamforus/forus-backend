<?php

namespace App\Http\Resources\Requester;

use App\Http\Resources\BaseJsonResource;
use App\Http\Resources\ProductUserPriceResource;
use App\Http\Resources\Small\MediaSmallResource;
use App\Http\Resources\Traits\Products\FormatsProductPrices;
use App\Models\Data\ProductExternalPayment;
use App\Models\Enums\ProductPaymentSource;
use App\Models\Enums\ProductPriceType;
use App\Models\Fund;
use App\Models\FundProviderProduct;
use App\Models\Product;
use Illuminate\Http\Request;

/**
 * @property-read Fund $resource
 */
class ProductFundResource extends BaseJsonResource
{
    use FormatsProductPrices;

    public const array LOAD = [
        'fund_config:fund_id,show_payment_source,allow_reservations',
    ];

    public const array LOAD_NESTED = [
        'logo' => MediaSmallResource::class,
    ];

    /**
     * @param Fund $fund
     * @param Product $product
     * @param FundProviderProduct|null $fundProviderProduct
     * @param array $features
     */
    public function __construct(
        Fund $fund,
        private readonly Product $product,
        private readonly ?FundProviderProduct $fundProviderProduct,
        public readonly array $features,
    ) {
        parent::__construct($fund);
    }

    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $fund = $this->resource;
        $product = $this->product;
        $approval = $this->fundProviderProduct;
        $expires = array_filter([$fund->end_date, $product->expire_at]);

        $paymentSource = $product->paymentSourceFor($approval);
        $external = $paymentSource === ProductPaymentSource::External;
        $paymentEnabled = !$external || $fund->allowsExternalPayments($product);
        $requiresPrice = ProductPriceType::forProduct($product)->requiresCheckoutPrice();

        return [
            ...$fund->only([
                'id',
            ]),
            ...$fund->translateColumns($fund->only([
                'name',
            ])),
            'logo' => $fund->logo ? new MediaSmallResource($fund->logo) : null,
            'limit' => $approval?->limit_per_identity_unlimited ? null : $approval?->limit_per_identity,
            'user_price' => new ProductUserPriceResource(
                $product,
                $this->fundPriceLabel($product, $paymentEnabled ? $approval : null),
            ),
            'payment_source' => $paymentSource,
            'checkout_price_required' => $requiresPrice && !$product->isPayoutInformation(),
            'external_payment_required' => $external && $paymentEnabled && !$requiresPrice &&
                ProductExternalPayment::forPrice($product->price, $approval)->requiresCollection(),
            ...$this->features,
            ...$this->makeTimestamps([
                'end_at' => $fund->end_date,
                'expire_at' => $expires ? min($expires) : null,
            ], dateOnly: true),
        ];
    }
}
