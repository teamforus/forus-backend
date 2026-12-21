<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $identity_id
 * @property string $status
 * @property string|null $comment
 * @property string|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereComment($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereIdentityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|IdentityDeletionRequest whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class IdentityDeletionRequest extends Model
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_IN_PROGRESS = 'in_progress';
    public const string STATUS_COMPLETED = 'completed';
    public const string STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'identity_id', 'status', 'comment',
    ];
}
