<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * App\Models\DemoTransaction.
 *
 * @property int $id
 * @property int|null $organization_id
 * @property string $token
 * @property string $state
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Organization|null $organization
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereOrganizationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereState($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DemoTransaction whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class DemoTransaction extends Model
{
    public const string STATE_PENDING = 'pending';
    public const string STATE_ACCEPTED = 'accepted';
    public const string STATE_REJECTED = 'rejected';

    public const array STATES = [
        self::STATE_PENDING,
        self::STATE_ACCEPTED,
        self::STATE_REJECTED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'token', 'state', 'organization_id',
    ];

    /**
     * @return BelongsTo
     * @noinspection PhpUnused
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
