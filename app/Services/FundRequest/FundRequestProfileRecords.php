<?php

namespace App\Services\FundRequest;

use App\Helpers\RecordDate;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\Profile;
use App\Models\RecordType;
use App\Rules\ProfileRecordValueRule;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FundRequestProfileRecords
{
    /**
     * Prepare nonempty application answers for copying to the applicant's profile.
     *
     * @param Collection<int, FundRequestRecord> $records
     * @param Collection<string, RecordType> $recordTypes
     * @throws ValidationException
     * @return array<string, array{value: string, record: FundRequestRecord, type: RecordType}>
     */
    public static function forCopy(Collection $records, Collection $recordTypes): array
    {
        $answers = [];

        foreach ($records as $record) {
            $key = $record->record_type_key;

            if ($recordTypes->has($key) && filled($record->value)) {
                $answers[] = ['key' => $key, 'value' => $record->value, 'record' => $record];
            }
        }

        return self::prepare($answers, $recordTypes);
    }

    /**
     * Compare each household member's answers with their existing profile records.
     *
     * @param FundRequest $request
     * @param HouseholdAnswers $answers
     * @param ModelCollection<string, Profile> $profiles
     * @throws ValidationException
     * @return array<string, array<string, array{
     *     value: string, record: FundRequestRecord|FundRequest, type: RecordType, current: ?string, changed: bool
     * }>>
     */
    public static function forHousehold(
        FundRequest $request,
        HouseholdAnswers $answers,
        ModelCollection $profiles,
    ): array {
        $members = $answers->profileAnswers($request);

        $recordTypes = RecordType::searchRecordTypes(
            organizationId: $request->fund->organization_id,
            profileRecords: true,
            includeKeys: collect($members)->collapse()->pluck('key')->unique()->all(),
        );

        $profiles->loadMissing(['active_profile_records' => function (HasMany $query) use ($recordTypes) {
            $query->whereIn('record_type_id', $recordTypes->pluck('id'));
        }]);

        $profileFields = [];

        foreach ($members as $slot => $fields) {
            $current = $profiles->get($slot)?->currentRecordsByType();

            foreach (self::prepare($fields, $recordTypes, $slot) as $key => $field) {
                $previous = $current?->get($field['type']->id);

                $profileFields[$slot][$key] = [
                    ...$field,
                    'current' => $previous?->value,
                    'changed' => Profile::shouldUpdateRecord($previous, $field['value'], null),
                ];
            }
        }

        return $profileFields;
    }

    /**
     * Normalize and validate profile values and reject conflicting answers for the same field.
     *
     * @param list<array{key: string, value: string|bool|int, record: FundRequestRecord|FundRequest}> $answers
     * @param Collection<string, RecordType> $recordTypes
     * @param string|null $slot
     * @throws ValidationException
     * @return array<string, array{value: string, record: FundRequestRecord|FundRequest, type: RecordType}>
     */
    private static function prepare(array $answers, Collection $recordTypes, ?string $slot = null): array
    {
        $profileFields = [];
        $errors = [];

        foreach ($answers as ['key' => $key, 'value' => $value, 'record' => $record]) {
            $type = $recordTypes->get($key);
            $attribute = $slot === null ? "records.$key" : "records.$slot.$key";

            if (!$type) {
                $errors[$attribute][] = trans('validation.fund_request.household_changed');

                continue;
            }

            $value = is_bool($value)
                ? ($value ? RecordType::TYPE_BOOL_OPTION_YES : RecordType::TYPE_BOOL_OPTION_NO)
                : trim($value);

            // Household dates are already in Y-m-d format. Ordinary applications use d-m-Y for profile copies.
            if ($slot === null && $type->isTypeDate()) {
                $date = RecordDate::parse($value);

                if ($date?->format('d-m-Y') !== $value) {
                    $errors[$attribute] = [trans('validation.date_format', [
                        'attribute' => $type->name ?: $key,
                        'format' => 'd-m-Y',
                    ])];

                    continue;
                }

                $value = $date->format('Y-m-d');
            }

            (new ProfileRecordValueRule($type))->validate(
                $key,
                $value,
                function (string $message) use (&$errors, $attribute): void {
                    $errors[$attribute][] = $message;
                },
            );

            if (isset($profileFields[$key])) {
                if ($profileFields[$key]['value'] !== $value) {
                    $errors[$attribute][] = trans('fund_request.profile_record_value_conflict', [
                        'key' => $type->name ?: $key,
                    ]);
                }

                continue;
            }

            $profileFields[$key] = compact('value', 'record', 'type');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $profileFields;
    }
}
