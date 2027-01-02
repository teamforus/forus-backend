<?php

namespace App\Services\FundRequest;

use App\Models\FundRequest;
use App\Models\Identity;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use JsonException;

class HouseholdReviewVersion
{
    /**
     * Generate a version from the application, approval settings and expected results to detect changes after preview.
     *
     * @param FundRequest $request
     * @param array{records: array<int, array>, delivery: array<string, string>} $answers
     * @param array<string, Identity|null> $identitiesBySlot
     * @param Collection<string, Profile> $profiles
     * @param array $profileFields
     * @param string $awardsVersion
     * @param array $passes
     * @throws JsonException
     * @return string
     */
    public static function forRequest(
        FundRequest $request,
        array $answers,
        array $identitiesBySlot,
        Collection $profiles,
        array $profileFields,
        string $awardsVersion,
        array $passes,
    ): string {
        $members = [];

        foreach ($identitiesBySlot as $slot => $identity) {
            $fields = array_map(function ($field) {
                return [$field['type']->id, $field['current'], $field['value'], $field['changed']];
            }, $profileFields[$slot]);

            $members[$slot] = [$identity?->id, $profiles->get($slot)?->id, $fields];
        }

        return self::digest([
            'household-review',
            $request->only([
                'id', 'fund_id', 'identity_id', 'employee_id', 'state', 'missing_records_approved', 'expire_at',
            ]),
            $request->employee->identity_address,
            $request->fund->organization->only([
                'id', 'bsn_enabled', 'allow_profiles', 'allow_voucher_passes', 'backoffice_available',
            ]),
            $request->members->pluck('subject_ref', 'slot')->sortKeys(),
            $answers, $members, $awardsVersion, $passes,
        ]);
    }

    /**
     * Hash the review data so it can be compared with the recalculated values.
     *
     * @param array $inputs
     * @throws JsonException
     * @return string
     */
    public static function digest(array $inputs): string
    {
        return hash_hmac('sha256', json_encode($inputs, JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    /**
     * Reject approval if the reviewed details have changed.
     *
     * @param string $currentVersion
     * @param string $reviewedVersion
     * @throws ValidationException
     * @return void
     */
    public static function verify(string $currentVersion, string $reviewedVersion): void
    {
        if (!hash_equals($currentVersion, $reviewedVersion)) {
            throw ValidationException::withMessages([
                'preview_version' => trans('validation.fund_request.stale_review'),
            ]);
        }
    }
}
