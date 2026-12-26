<?php

namespace App\Models;

use App\Helpers\RecordDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $fund_formula_id
 * @property int|null $fund_formula_product_id
 * @property int $record_type_id
 * @property string $operator
 * @property bool $compare_as_completed_years
 * @property string $value
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FundFormula|null $fund_formula
 * @property-read FundFormulaProduct|null $fund_formula_product
 * @property-read RecordType $record_type
 */
class FundFormulaCondition extends Model
{
    protected $fillable = [
        'fund_formula_id', 'fund_formula_product_id', 'record_type_id',
        'operator', 'compare_as_completed_years', 'value',
    ];

    protected $casts = [
        'compare_as_completed_years' => 'boolean',
    ];

    /**
     * @return BelongsTo
     */
    public function fund_formula(): BelongsTo
    {
        return $this->belongsTo(FundFormula::class);
    }

    /**
     * @return BelongsTo
     */
    public function fund_formula_product(): BelongsTo
    {
        return $this->belongsTo(FundFormulaProduct::class);
    }

    /**
     * @return BelongsTo
     */
    public function record_type(): BelongsTo
    {
        return $this->belongsTo(RecordType::class);
    }

    /**
     * @param mixed $value
     * @param CarbonImmutable $referenceDate
     * @return bool
     */
    public function matchesValue(mixed $value, CarbonImmutable $referenceDate): bool
    {
        if ($this->compare_as_completed_years) {
            if (!$this->record_type->isTypeDate() || !ctype_digit($this->value)) {
                return false;
            }

            $value = RecordDate::completedYearsAt($value, $referenceDate);
            $conditionValue = (int) $this->value;
        } elseif ($this->record_type->isTypeDate()) {
            $value = RecordDate::parse($value);
            $conditionValue = RecordDate::parse($this->value);
        } elseif (in_array($this->record_type->type, [RecordType::TYPE_NUMBER, RecordType::TYPE_SELECT_NUMBER])) {
            if (!is_numeric($value) || !is_numeric($this->value)) {
                return false;
            }

            $conditionValue = $this->value;
        } else {
            return false;
        }

        if ($value === null || $conditionValue === null) {
            return false;
        }

        return match ($this->operator) {
            '=' => $value == $conditionValue,
            '<' => $value < $conditionValue,
            '<=' => $value <= $conditionValue,
            '>' => $value > $conditionValue,
            '>=' => $value >= $conditionValue,
            default => false,
        };
    }
}
