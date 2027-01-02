<?php

namespace App\Http\Requests\Api\Platform\Organizations\Funds;

use App\Models\Fund;
use App\Models\RecordType;
use Illuminate\Support\Arr;

/**
 * @property null|Fund $fund
 */
class UpdateFundCriteriaRequest extends BaseFundRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            ...$this->criteriaRule($this->fund->criteria()->pluck('id')->toArray()),
        ];
    }

    /**
     * @return void
     */
    protected function prepareForValidation(): void
    {
        $fund = $this->route('fund');
        $criteria = $this->input('criteria');

        if (!$fund instanceof Fund || !is_array($criteria) || !$criteria) {
            return;
        }

        $ids = array_filter(Arr::pluck($criteria, 'id'), 'is_numeric');

        if (!$ids) {
            return;
        }

        $existing = $fund->criteria()
            ->whereKey($ids)
            ->whereRelation('record_type', 'type', RecordType::TYPE_DATE)
            ->get()
            ->keyBy('id');

        foreach ($criteria as $index => $row) {
            $criterion = is_numeric($row['id'] ?? null) ? $existing->get($row['id']) : null;

            if (!$criterion) {
                continue;
            }

            if (!Arr::hasAny($row, [
                'record_type_key', 'operator', 'value', 'min', 'max', 'compare_as_completed_years',
            ])) {
                $row += $criterion->only([
                    'record_type_key', 'operator', 'value',
                ]);
            }

            if (($row['record_type_key'] ?? null) !== $criterion->record_type_key) {
                $criteria[$index] += ['compare_as_completed_years' => false, 'min' => null, 'max' => null];
                continue;
            }

            $row += ['compare_as_completed_years' => $criterion->compare_as_completed_years];

            if ((bool) $row['compare_as_completed_years'] === $criterion->compare_as_completed_years) {
                $row += $criterion->only(['min', 'max']);
            }

            $criteria[$index] = $row;
        }

        $this->merge(compact('criteria'));
    }
}
