<?php

namespace App\Modules\MobileReviewAccount\Models;

use App\Models\Identity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $identity_id
 * @property string $app_type
 * @property string $email
 * @property string $password_hash
 * @property bool $enabled
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Identity $identity
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereAppType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereIdentityId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount wherePasswordHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MobileReviewAccount whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class MobileReviewAccount extends Model
{
    public const string APP_TYPE_REQUESTER = 'requester';
    public const string APP_TYPE_PROVIDER = 'provider';

    protected $fillable = [
        'identity_id', 'app_type', 'email', 'password_hash', 'enabled',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'identity_id' => 'integer',
        'enabled' => 'boolean',
    ];

    /**
     * @param string $email
     * @return string
     */
    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * @return BelongsTo
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }
}
