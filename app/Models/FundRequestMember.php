<?php

namespace App\Models;

use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $id
 * @property int $fund_request_id
 * @property string $slot
 * @property string $subject_ref
 * @property int|null $profile_id
 * @property array|null $outcomes
 * @property-read FundRequest $fund_request
 * @property-read Profile|null $profile
 * @property-read Collection<int, Voucher> $vouchers
 * @property-read Collection<int, VoucherPass> $voucher_passes
 */
class FundRequestMember extends Model
{
    public const string STATUS_ELIGIBLE = 'eligible';
    public const string STATUS_CREATED = 'created';
    public const string STATUS_SKIPPED = 'skipped';

    public const string REASON_EXISTING_VOUCHER = 'existing_voucher';
    public const string REASON_CANNOT_RECEIVE = 'cannot_receive';
    public const string REASON_UNMET_CRITERIA = 'unmet_criteria';
    public const string REASON_NO_MATCHING_FORMULA = 'no_matching_formula';
    public const string REASON_NO_UNITS = 'no_units';

    protected $hidden = [
        'id', 'fund_request_id', 'slot', 'subject_ref', 'profile_id', 'outcomes',
        'created_at', 'updated_at', 'fund_request', 'profile', 'vouchers', 'voucher_passes',
    ];

    protected $casts = [
        'outcomes' => 'array',
    ];

    /**
     * @return BelongsTo
     */
    public function fund_request(): BelongsTo
    {
        return $this->belongsTo(FundRequest::class);
    }

    /**
     * @return BelongsTo
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    /**
     * @return HasMany
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * @return HasMany
     */
    public function voucher_passes(): HasMany
    {
        return $this->hasMany(VoucherPass::class);
    }

    /**
     * @param list<array> $funds
     * @param array<int, array> $passes
     * @param int $recipientId
     * @param bool $printRequested
     * @throws LogicException
     * @return void
     */
    public function saveOutcomes(
        array $funds,
        array $passes,
        int $recipientId,
        bool $printRequested,
    ): void {
        $this->outcomes = [
            'funds' => $funds,
            'passes' => array_map(static fn (array $type) => $type['name'], $passes),
            'recipient_identity_id' => $recipientId,
            'print_requested' => $printRequested,
        ];

        if (!$this->save()) {
            throw new LogicException('Could not save the household award outcomes.');
        }
    }
}
