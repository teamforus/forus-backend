<?php

namespace App\Modules\VoucherPass\Models;

use App\Models\Fund;
use App\Models\Organization;
use App\Support\MarkdownParser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use League\CommonMark\Exception\CommonMarkException;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property string|null $background_color
 * @property string|null $text_color
 * @property string|null $label_background_color
 * @property string|null $label_text_color
 * @property string|null $how_it_works
 * @property-read string|null $how_it_works_html
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Collection<int, Fund> $funds
 * @property-read Collection<int, VoucherPass> $voucher_passes
 * @property-read int|null $funds_count
 * @property-read int|null $voucher_passes_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereBackgroundColor($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereHowItWorks($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereLabelBackgroundColor($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereLabelTextColor($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereOrganizationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereTextColor($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VoucherPassType whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class VoucherPassType extends Model
{
    protected $fillable = [
        'organization_id', 'name', 'background_color', 'text_color', 'label_background_color', 'label_text_color',
        'how_it_works',
    ];

    /**
     * @throws CommonMarkException
     * @return string|null
     */
    public function getHowItWorksHtmlAttribute(): ?string
    {
        return filled($this->how_it_works) ? resolve(MarkdownParser::class)->toHtml($this->how_it_works) : null;
    }

    /**
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsToMany
     */
    public function funds(): BelongsToMany
    {
        return $this->belongsToMany(Fund::class, 'voucher_pass_type_funds', 'voucher_pass_type_id', 'fund_id');
    }

    /**
     * @return HasMany
     */
    public function voucher_passes(): HasMany
    {
        return $this->hasMany(VoucherPass::class, 'voucher_pass_type_id');
    }

    /**
     * @param string $value
     * @return void
     */
    public function setNameAttribute(string $value): void
    {
        $this->attributes['name'] = trim($value);
    }
}
