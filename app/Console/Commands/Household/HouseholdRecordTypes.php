<?php

namespace App\Console\Commands\Household;

use App\Enums\RecordValidationKey as Preset;
use App\Models\Fund;
use App\Models\RecordType;
use App\Services\FundRequest\HouseholdFormDefinition as Form;
use App\Validation\RecordValidationRules;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class HouseholdRecordTypes
{
    private const array NAMES = [
        Form::HAS_PARTNER => 'Partner',
        Form::CHILDREN_COUNT => 'Aantal kinderen',
        Form::HAS_DIFFERENT_MAILING_ADDRESS => 'Ander postadres',
        Form::HAS_DIFFERENT_ADDRESS => 'Ander woonadres',
        'bsn' => 'Burgerservicenummer',
        'given_name' => 'Voornaam',
        'initials' => 'Voorletters',
        'family_name_prefix' => 'Tussenvoegsel',
        'family_name' => 'Achternaam',
        'birth_date' => 'Geboortedatum',
        'gender' => 'Geslacht',
        'municipality_code' => 'Gemeente',
        'street' => 'Straatnaam',
        'house_number' => 'Huisnummer',
        'house_letter' => 'Huisletter',
        'house_number_addition' => 'Huisnummertoevoeging',
        'postal_code' => 'Postcode',
        'city' => 'Woonplaats',
    ];

    public readonly ?int $capacity;
    public array $compatible = [];
    public array $incompatible = [];
    public array $unavailable = [];
    public array $additions = [];

    /**
     * @param Fund $fund
     * @param int|null $newCapacity
     */
    public function __construct(
        private readonly Fund $fund,
        private readonly ?int $newCapacity,
    ) {
        $slots = self::memberSlots($fund, $newCapacity);
        $this->capacity = $slots ? count($slots) - 2 : null;

        $code = $fund->organization->municipality_code;
        $questions = Form::expectedQuestions($slots ?? ['applicant', 'partner'], $code);
        $types = RecordType::searchRecordTypes(includeKeys: ['municipality_code', ...array_keys($questions)]);
        $municipality = $types->get('municipality_code');

        if ($code !== null && !Form::validMunicipalityCode($municipality, $code, $fund->organization_id)) {
            if ($municipality) {
                $this->incompatible['municipality_code'] = 'Check the sponsor code and municipality_code settings.';
            } else {
                $this->unavailable['municipality_code'] = 'Create the municipality_code profile field first.';
            }
        }

        foreach ($questions as $key => $question) {
            ['field' => $field, 'slot' => $slot] = $question;

            if ($field === 'gender') {
                continue;
            }

            $type = $types->get($key);
            $base = $types->get($field);
            $expected = Form::expectedType($question, $type, $base);

            $profile = $slot === 'mailing' || in_array($key, Form::MEMBER_FIELDS, true);
            $control = self::controlFor($expected);
            $preset = self::presetFor($field);

            if ($type) {
                $problem = self::typeProblem($type, $expected, $fund->organization_id)
                    ?? self::questionProblem($type, $field, $base)
                    ?? match (true) {
                        $key === Form::CHILDREN_COUNT && !$slots => 'Use consecutive options starting at 0',
                        $profile && !$type->profile_records => 'Enable profile storage',
                        $type->control_type !== $control => "Expected $control control",
                        $type->validation_key !== $preset => 'Expected preset ' . ($preset?->value ?? 'none'),
                        default => null,
                    };

                if ($problem) {
                    $this->incompatible[$key] = "$key - $problem";
                } else {
                    $this->compatible[] = $key;
                }

                continue;
            }

            if ($base?->organization_id && $base->organization_id !== $fund->organization_id) {
                $this->unavailable[$key] = "$key - $field belongs to another sponsor";

                continue;
            }

            $options = [];

            if ($expected === RecordType::TYPE_SELECT) {
                if (!$base || isset($this->incompatible[$field])) {
                    $this->unavailable[$key] = $key === $field
                        ? "$key - Create the base select with its options first"
                        : "$key - Configure $field before copying its options";

                    continue;
                }

                foreach ($base->record_type_options as $option) {
                    $options[] = [$option->value, $option->translations->pluck('name', 'locale')->all()];
                }
            } elseif ($key === Form::CHILDREN_COUNT) {
                if ($this->capacity === null) {
                    $this->unavailable[$key] = "$key - Select action 2 again to set the child capacity";

                    continue;
                }

                foreach (range(0, $this->capacity) as $count) {
                    $options[] = [(string) $count, ['nl' => (string) $count]];
                }
            }

            $this->additions[$key] = [
                'key' => $key,
                'organization_id' => $base?->organization_id,
                'type' => $expected,
                'control_type' => $control,
                'validation_key' => $preset,
                'criteria' => true,
                'profile_records' => $profile,
                'requester_imports' => $profile,
                'system' => false,
                'vouchers' => false,
                'name_nl' => self::nameFor($field, $slot),
                'options' => $options,
            ];
        }
    }

    /**
     * @param Fund $fund
     * @param int|null $newCapacity
     * @return list<string>|null
     */
    public static function memberSlots(Fund $fund, ?int $newCapacity = null): ?array
    {
        $count = RecordType::where('key', Form::CHILDREN_COUNT)->first();

        if (!$count) {
            return $newCapacity === null ? null : Form::slotsForCounts(collect(range(0, $newCapacity)));
        }

        $usable = $count->criteria && (!$count->organization_id || $count->organization_id === $fund->organization_id);

        return $usable && $count->type === RecordType::TYPE_SELECT_NUMBER
            ? Form::slotsForCounts($count->record_type_options->pluck('value'))
            : null;
    }

    /**
     * @param RecordType|null $type
     * @param string|null $expected
     * @param int $organizationId
     * @return string|null
     */
    public static function typeProblem(?RecordType $type, ?string $expected, int $organizationId): ?string
    {
        $raw = $type?->getRawOriginal('validation_key');
        $preset = $raw === null ? null : Preset::tryFrom($raw);
        $select = in_array($expected, [RecordType::TYPE_SELECT, RecordType::TYPE_SELECT_NUMBER], true);

        return match (true) {
            !$type => 'Missing record type',
            !in_array($type->organization_id, [null, $organizationId], true) => 'Owned by another sponsor',
            $type->type !== $expected => "Expected $expected, found $type->type",
            $raw !== null && !$preset => "Unknown preset $raw",
            !RecordValidationRules::supportsType($preset, $expected) => "Invalid preset $raw for $expected",
            $select && $type->record_type_options->isEmpty() => 'Missing select options',
            default => null,
        };
    }

    /**
     * @param RecordType $type
     * @param string|null $field
     * @param RecordType|null $base
     * @return string|null
     */
    public static function questionProblem(RecordType $type, ?string $field, ?RecordType $base): ?string
    {
        if (!$type->criteria) {
            return 'Enable use in criteria';
        }

        if ($field === 'bsn' && $type->validation_key !== Preset::BSN) {
            return 'BSN preset required';
        }

        if (
            $field &&
            $type->type === RecordType::TYPE_BOOL &&
            $type->control_type !== RecordType::CONTROL_TYPE_CHECKBOX
        ) {
            return 'Checkbox required';
        }

        if ($field === 'municipality_code' && $base?->type === RecordType::TYPE_STRING) {
            return null;
        }

        if ($field && $type->type === RecordType::TYPE_SELECT && $type->key !== $field) {
            $allowed = $base?->record_type_options->pluck('value')->all() ?? [];
            $unsupported = array_diff($type->record_type_options->pluck('value')->all(), $allowed);

            if ($unsupported) {
                return "Options missing from $field - " . implode(', ', $unsupported);
            }
        }

        return null;
    }

    /**
     * @param string $type
     * @return string
     */
    public static function controlFor(string $type): string
    {
        return match ($type) {
            RecordType::TYPE_BOOL => RecordType::CONTROL_TYPE_CHECKBOX,
            RecordType::TYPE_SELECT, RecordType::TYPE_SELECT_NUMBER => RecordType::CONTROL_TYPE_SELECT,
            RecordType::TYPE_DATE => RecordType::CONTROL_TYPE_DATE,
            default => RecordType::CONTROL_TYPE_TEXT,
        };
    }

    /**
     * @param string $field
     * @return Preset|null
     */
    public static function presetFor(string $field): ?Preset
    {
        return match ($field) {
            'given_name', 'family_name' => Preset::PERSON_NAME,
            'initials', 'family_name_prefix' => Preset::NAME_PART,
            'birth_date' => Preset::BIRTH_DATE,
            'street' => Preset::STREET_NAME,
            'house_number' => Preset::HOUSE_NUMBER,
            'house_number_addition' => Preset::HOUSE_ADDITION,
            'house_letter' => Preset::HOUSE_LETTER,
            'postal_code' => Preset::POSTCODE,
            'city' => Preset::CITY_NAME,
            'bsn' => Preset::BSN,
            default => null,
        };
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function apply(): void
    {
        DB::transaction(function () {
            $current = new self($this->fund->load('organization'), $this->newCapacity);

            if ($current->additions !== $this->additions) {
                throw new RuntimeException('The record types changed. Review the new plan.');
            }

            foreach ($this->additions as $attributes) {
                $name = $attributes['name_nl'];
                $options = $attributes['options'];
                unset($attributes['name_nl'], $attributes['options']);

                $type = RecordType::create($attributes);
                self::saveDutchName($type, $name);

                foreach ($options as [$value, $names]) {
                    $option = $type->record_type_options()->create(['value' => $value]);

                    foreach ($names as $locale => $name) {
                        $option->translateOrNew($locale)->fill(['name' => $name])->save();
                    }
                }
            }
        });
    }

    /**
     * @param string $field
     * @param string $slot
     * @return string
     */
    public static function nameFor(string $field, string $slot): string
    {
        $name = self::NAMES[$field];

        return match ($slot) {
            'applicant' => $name,
            'partner' => "$name van uw partner",
            'mailing' => "$name postadres",
            default => $name . ' van kind ' . substr($slot, 6),
        };
    }

    /**
     * @param RecordType $type
     * @param string $name
     * @return void
     */
    public static function saveDutchName(RecordType $type, string $name): void
    {
        if (!$type->translateOrNew('nl')->fill(['name' => $name])->save()) {
            throw new RuntimeException("Could not save the Dutch name for $type->key.");
        }
    }
}
