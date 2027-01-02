<?php

namespace App\Models;

use App\Models\Traits\HasFormulaConditions;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * App\Models\FundFormulaProduct.
 *
 * @property int $id
 * @property int $fund_id
 * @property int $product_id
 * @property string $price
 * @property string|null $record_type_key_multiplier
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Fund $fund
 * @property-read \App\Models\Product $product
 * @property-read \App\Models\RecordType|null $record_type
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereFundId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct wherePrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereRecordTypeKeyMultiplier($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FundFormulaProduct whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class FundFormulaProduct extends Model
{
    use HasFormulaConditions;

    /**
     * @var array
     */
    protected $fillable = [
        'id', 'fund_id', 'product_id', 'price', 'record_type_key_multiplier',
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
     * @return BelongsTo
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return BelongsTo
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo
     */
    public function record_type(): BelongsTo
    {
        return $this->belongsTo(RecordType::class, 'record_type_key_multiplier', 'key');
    }

    /**
     * @param Identity|null $identity
     * @param array<string, mixed> $values
     * @return int
     */
    public function getIdentityMultiplier(?Identity $identity, array $values): int
    {
        return $identity?->exists() ? $this->quantityForValues($values) : 1;
    }

    /**
     * @param array<string, mixed> $values
     * @return int
     */
    public function quantityForValues(array $values): int
    {
        if ($this->record_type_key_multiplier === null) {
            return 1;
        }

        $value = $values[$this->record_type_key_multiplier] ?? null;

        return is_numeric($value) ? intval($value) : 0;
    }

    /**
     * @param Collection<int, FundFormulaProduct> $formulas Matching product formulas only.
     * @param array<string, mixed> $values
     * @throws ValidationException
     * @return void
     */
    public static function validateQuantities(Collection $formulas, array $values): void
    {
        $rules = [];

        foreach ($formulas as $formula) {
            $key = $formula->record_type_key_multiplier;

            if ($key !== null && filled($values[$key] ?? null)) {
                $rules[$key] = ['bail', 'required', 'numeric', 'integer', 'between:0,100'];
            }
        }

        if ($rules) {
            Validator::make($values, $rules)->validate();
        }
    }

    /**
     * @param Carbon $fundEndDate
     * @param Carbon|null $expireAt
     * @return Carbon
     */
    public function voucherExpireAt(Carbon $fundEndDate, ?Carbon $expireAt): Carbon
    {
        $productEndDate = $this->product->expire_at;
        $endDate = $productEndDate && $productEndDate->lt($fundEndDate) ? $productEndDate : $fundEndDate;

        return $expireAt && $expireAt->lt($endDate) ? $expireAt : $endDate;
    }
}
