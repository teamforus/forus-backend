<?php

namespace App\Models;

use App\Models\Traits\HasFormulaConditions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\FundFormula.
 *
 * @property int $id
 * @property int $fund_id
 * @property string $type
 * @property string $amount
 * @property string|null $record_type_key
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Fund $fund
 * @property-read string|null $amount_locale
 * @property-read string|null $type_locale
 * @property-read \App\Models\RecordType|null $record_type
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereFundId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereRecordTypeKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormula whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class FundFormula extends Model
{
    use HasFormulaConditions;

    public const string TYPE_FIXED = 'fixed';
    public const string TYPE_MULTIPLY = 'multiply';
    public const string TYPE_MULTIPLY_VOUCHERS = 'multiply_vouchers';

    public const int MULTIPLY_VOUCHERS_MAX = 100;

    protected $fillable = [
        'id', 'fund_id', 'type', 'amount', 'record_type_key',
    ];

    protected $with = [
        'conditions.record_type.translations',
    ];

    /**
     * @return HasMany
     */
    public function conditions(): HasMany
    {
        return $this->hasMany(FundFormulaCondition::class)->orderBy('id');
    }

    /**
     * @param array<string, mixed> $values
     * @return float
     */
    public function calculateAmount(array $values): float
    {
        $value = $values[$this->record_type_key] ?? null;

        return match ($this->type) {
            self::TYPE_FIXED => (float) $this->amount,
            self::TYPE_MULTIPLY => is_numeric($value) ? $this->amount * $value : 0,
            default => 0,
        };
    }

    /**
     * @param array<string, mixed> $values
     * @return int
     */
    public function multipleVoucherCount(array $values): int
    {
        $value = $values[$this->record_type_key] ?? null;

        return is_numeric($value) ? min(max((int) $value, 0), self::MULTIPLY_VOUCHERS_MAX) : 0;
    }

    /**
     * @return string|null
     * @noinspection PhpUnused
     */
    public function getAmountLocaleAttribute(): ?string
    {
        return currency_format_locale($this->amount);
    }

    /**
     * @return string|null
     * @noinspection PhpUnused
     */
    public function getTypeLocaleAttribute(): ?string
    {
        return match ($this->type) {
            self::TYPE_FIXED => trans('fund.fund_formulas.fixed'),
            self::TYPE_MULTIPLY => trans('fund.fund_formulas.multiply'),
            self::TYPE_MULTIPLY_VOUCHERS => trans('fund.fund_formulas.multiply_vouchers'),
            default => $this->type,
        };
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     * @noinspection PhpUnused
     */
    public function record_type(): BelongsTo
    {
        return $this->belongsTo(RecordType::class, 'record_type_key', 'key');
    }
}
