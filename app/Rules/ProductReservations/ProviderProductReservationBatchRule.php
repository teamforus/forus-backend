<?php

namespace App\Rules\ProductReservations;

use App\Models\Product;
use App\Models\Voucher;
use App\Rules\BaseRule;
use App\Scopes\Builders\ProductSubQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ProviderProductReservationBatchRule extends BaseRule
{
    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value): bool
    {
        $number = $value['number'] ?? null;
        $productId = $value['product_id'] ?? null;

        if (!filled($number) || !filled($productId)) {
            return $this->reject('Er ontbreekt een verplichte kolom of kolommen.');
        }

        if (!is_string($number) && !is_int($number)) {
            return $this->reject(__('validation.string', ['attribute' => 'number']));
        }

        $isNumber = ((is_string($productId) || is_int($productId)) && filter_var($productId, FILTER_VALIDATE_INT) !== false);

        return $isNumber || $this->reject(__('validation.integer', [
            'attribute' => 'product_id',
        ]));
    }

    /**
     * Load request models (optimized by grouping).
     *
     * @param array $reservations
     * @return array
     */
    public function inflateReservationsData(array $reservations = []): array
    {
        $data = collect($reservations)->map(function ($reservation) {
            $voucher = Voucher::findByPhysicalCardQuery($reservation['number']);

            $voucher = $voucher->whereHas('fund', function (Builder $builder) {
                $builder->whereRelation('fund_config', 'allow_reservations', true);
            })->first();

            return array_merge($reservation, [
                'voucher' => $voucher,
                'voucher_id' => $voucher?->id,
            ]);
        });

        $groupedData = $data->filter(function ($row) {
            return !is_null($row['voucher_id'] ?? null);
        })->groupBy('voucher_id');

        $groupedData = $groupedData->map(function ($data, $voucher_id) {
            $productIds = Arr::pluck($data, 'product_id');

            $productsList = ProductSubQuery::appendReservationStats([
                'voucher_id' => $voucher_id,
            ], Product::query()->whereIn('id', $productIds))->get();

            return $productsList->groupBy('id');
        });

        return $data->map(function ($item) use ($groupedData) {
            return array_merge($item, [
                'product' => $groupedData[$item['voucher_id'] ?? null][$item['product_id'] ?? null][0] ?? null,
                'is_valid' => null,
            ]);
        })->toArray();
    }
}
