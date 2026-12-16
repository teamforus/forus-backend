<?php

namespace App\Models\Data;

use App\Models\FundProviderProduct;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

readonly class PreparedProductApproval
{
    /**
     * @param Product $product
     * @param FundProviderProduct|null $latestApproval
     * @param int[] $activeApprovalIds
     * @param array $attributes
     */
    private function __construct(
        public Product $product,
        public ?FundProviderProduct $latestApproval,
        public array $activeApprovalIds,
        public array $attributes,
    ) {
    }

    /**
     * @param Product $product
     * @param array $input
     * @param Collection<int, FundProviderProduct> $history Newest first, including withdrawn approvals.
     * @return self
     */
    public static function fromInput(Product $product, array $input, Collection $history): self
    {
        $latest = $history->first();

        return new self(
            product: $product,
            latestApproval: $latest,
            activeApprovalIds: $history->reject(fn (FundProviderProduct $row) => $row->trashed())->modelKeys(),
            attributes: self::prepareAttributes($product, $input, $latest),
        );
    }

    /**
     * @param Product $product
     * @param array $input
     * @param FundProviderProduct|null $latest
     * @return array{
     *     product_id: int,
     *     price: string,
     *     amount: string|null,
     *     payment_source: string,
     *     payment_type: string,
     *     allow_scanning?: bool|0|1|'0'|'1',
     *     expire_at?: Carbon|string|null,
     *     limit_total?: int|float|numeric-string|null,
     *     limit_total_unlimited?: bool,
     *     limit_per_identity?: int|float|numeric-string|null,
     *     limit_per_identity_unlimited?: bool,
     * }
     */
    private static function prepareAttributes(Product $product, array $input, ?FundProviderProduct $latest): array
    {
        $fields = [
            'payment_type', 'allow_scanning', 'expire_at', 'limit_total', 'limit_total_unlimited',
            'limit_per_identity', 'limit_per_identity_unlimited',
        ];

        foreach (['limit_total', 'limit_per_identity'] as $limit) {
            $unlimited = $limit . '_unlimited';

            if (array_key_exists($unlimited, $input)) {
                $input[$unlimited] = (bool) $input[$unlimited];
            }

            if ($input[$unlimited] ?? false) {
                $input[$limit] = null;
            }
        }

        if (array_key_exists('allow_scanning', $input)) {
            $input['allow_scanning'] ??= true;
        }

        if (!array_key_exists('expire_at', $input) && $latest?->isExpired()) {
            $input['expire_at'] = null;
        }

        return [
            ...($latest?->only($fields) ?? []),
            ...Arr::only($input, $fields),
            'product_id' => $product->id,
            'price' => $product->price,
            'amount' => isset($input['amount']) ? currency_format($input['amount']) : null,
            'payment_source' => $input['payment_source'] ?? $product->paymentSourceFor($latest)->value,
        ];
    }
}
