<?php

namespace App\Http\Resources\Validator;

use App\Helpers\Number;
use App\Http\Resources\BaseJsonResource;
use App\Models\FundRequest;
use App\Models\FundRequestMember;
use App\Models\RecordType;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * @property-read array $resource
 */
class ValidatorHouseholdResource extends BaseJsonResource
{
    /**
     * @param Request $request
     * @return array
     */
    public function toArray(Request $request): array
    {
        $members = [];
        $passCount = 0;

        foreach ($this->resource['fields'] as $slot => $fields) {
            $records = [];

            foreach ($fields as $key => $field) {
                if (RecordType::isBsnKey($key) || (!$field['changed'] && blank($field['value']))) {
                    continue;
                }

                $type = $field['type'];

                $records[] = [
                    'record_type_key' => $key,
                    'record_type_name' => $type->name,
                    'current_value' => $this->displayValue($type, $field['current']),
                    'application_value' => $this->displayValue($type, $field['value']),
                    'action' => match (true) {
                        !$field['changed'] => 'unchanged',
                        $field['value'] === '' => 'clear',
                        blank($field['current']) => 'add',
                        default => 'update',
                    },
                ];
            }

            $name = array_filter([
                $fields['given_name']['value'], $fields['family_name_prefix']['value'] ?? null,
                $fields['family_name']['value'],
            ]);

            $passes = array_column($this->resource['passes'][$slot], 'name');
            $passCount += count($passes);

            $members[] = [
                'slot' => $slot,
                'profile' => [
                    'name' => implode(' ', $name),
                    'is_new' => !$this->resource['profiles']->has($slot),
                    'records' => $records,
                ],
                'outcomes' => self::outcomes($this->resource['outcomes'][$slot]),
                'passes' => $passes,
                'print_requested' => null,
            ];
        }

        $delivery = $this->resource['delivery'];

        return [
            'preview_version' => $this->resource['preview_version'],
            'members' => $members,
            'pass_count' => $passCount,
            'delivery' => $passCount ? [
                'recipient' => $delivery['fullname'],
                'address' => $delivery['address1'],
                'postal_code' => $delivery['zipcode'],
                'city' => $delivery['city'],
            ] : null,
        ];
    }

    /**
     * @param FundRequest $request
     * @return list<array>
     */
    public static function history(FundRequest $request): array
    {
        $members = $request->members->sortBy(static function (FundRequestMember $member) {
            return match ($member->slot) {
                'applicant' => -1,
                'partner' => 0,
                default => (int) substr($member->slot, 6),
            };
        });

        $history = [];

        foreach ($members as $member) {
            $saved = $member->outcomes;

            if ($saved !== null) {
                $history[] = [
                    'slot' => $member->slot,
                    'profile' => null,
                    'outcomes' => self::outcomes($saved['funds']),
                    'passes' => array_values($saved['passes']),
                    'print_requested' => $saved['print_requested'],
                ];
            }
        }

        return $history;
    }

    /**
     * @param array $outcomes
     * @return list<array>
     */
    private static function outcomes(array $outcomes): array
    {
        $rows = [];

        foreach ($outcomes as $outcome) {
            $rows[] = [
                'fund_id' => $outcome['fund_id'],
                'fund_name' => $outcome['fund_name'],
                'status' => $outcome['status'],
                'reason' => $outcome['reason'],
                ...self::makeTimestampsStatic(['reference_date' => Carbon::parse($outcome['reference_date'])], true),
                ...($outcome['status'] === FundRequestMember::STATUS_SKIPPED ? [] : self::vouchers($outcome)),
            ];
        }

        return $rows;
    }

    /**
     * @param array $outcome
     * @return array{vouchers: list<array>, voucher_count: int, total_amount: float, total_amount_locale: string}
     */
    private static function vouchers(array $outcome): array
    {
        $rows = [];

        if ($outcome['amount'] !== null) {
            $rows[] = ['type' => 'main', 'quantity' => 1, 'amount' => $outcome['amount']];
        }

        foreach ($outcome['multiple_vouchers'] as $budget) {
            if ($budget['quantity'] > 0) {
                $rows[] = ['type' => 'separate', 'quantity' => $budget['quantity'], 'amount' => $budget['amount']];
            }
        }

        foreach ($outcome['products'] as $product) {
            if ($product['quantity'] > 0) {
                $rows[] = [
                    'type' => 'product',
                    'product_name' => $product['product_name'],
                    'quantity' => $product['quantity'],
                    'amount' => $product['amount'],
                    'expire_at' => $product['expire_at'],
                ];
            }
        }

        $voucherCount = 0;
        $totalCents = 0;

        foreach ($rows as $index => $row) {
            $amount = (float) $row['amount'];
            $lineCents = Number::toCents($amount) * $row['quantity'];
            $expiry = Carbon::parse($row['expire_at'] ?? $outcome['expire_at']);

            $voucherCount += $row['quantity'];
            $totalCents += $lineCents;

            $rows[$index] = [
                ...$row,
                'amount' => $amount,
                'amount_locale' => currency_format_locale($amount),
                'total_amount' => $lineCents / 100,
                'total_amount_locale' => currency_format_locale($lineCents / 100),
                ...self::makeTimestampsStatic(['expire_at' => $expiry], true),
            ];
        }

        return [
            'vouchers' => $rows,
            'voucher_count' => $voucherCount,
            'total_amount' => $totalCents / 100,
            'total_amount_locale' => currency_format_locale($totalCents / 100),
        ];
    }

    /**
     * @param RecordType $type
     * @param string|null $value
     * @return string|null
     */
    private function displayValue(RecordType $type, ?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        return match ($type->type) {
            RecordType::TYPE_DATE => format_date_locale($value),
            RecordType::TYPE_SELECT, RecordType::TYPE_SELECT_NUMBER => $type->record_type_options
                ->firstWhere('value', $value)?->name ?: $value,
            default => $value,
        };
    }
}
