<?php

use App\Enums\RecordValidationKey;
use App\Models\RecordType;

$members = [['key' => 'partner', 'label' => 'uw partner']];

foreach (range(1, 10) as $number) {
    $members[] = ['key' => "child_$number", 'label' => "kind $number"];
}

return [
    'members' => $members,
    'fields' => [
        'given_name' => ['name' => 'Voornaam', 'validation_key' => RecordValidationKey::PERSON_NAME],
        'initials' => ['name' => 'Voorletters', 'validation_key' => RecordValidationKey::NAME_PART],
        'family_name_prefix' => ['name' => 'Tussenvoegsel', 'validation_key' => RecordValidationKey::NAME_PART],
        'family_name' => ['name' => 'Achternaam', 'validation_key' => RecordValidationKey::PERSON_NAME],
        'birth_date' => [
            'name' => 'Geboortedatum',
            'type' => RecordType::TYPE_DATE,
            'control_type' => RecordType::CONTROL_TYPE_DATE,
            'validation_key' => RecordValidationKey::BIRTH_DATE,
        ],
        'gender' => [
            'name' => 'Geslacht',
            'type' => RecordType::TYPE_SELECT,
            'control_type' => RecordType::CONTROL_TYPE_SELECT,
            'options' => [
                ['onbekend', 'Onbekend'],
                ['mannelijk', 'Mannelijk'],
                ['vrouwelijk', 'Vrouwelijk'],
                ['niet gespecificeerd', 'Niet gespecificeerd'],
            ],
        ],
        'has_different_address' => [
            'name' => 'Ander woonadres',
            'type' => RecordType::TYPE_BOOL,
            'control_type' => RecordType::CONTROL_TYPE_CHECKBOX,
        ],
        'municipality_code' => [
            'name' => 'Gemeente',
            'type' => RecordType::TYPE_SELECT,
            'control_type' => RecordType::CONTROL_TYPE_SELECT,
            'options' => [
                ['2020', 'Arnhem'],
                ['2021', 'Brummen'],
                ['2022', 'Duiven'],
                ['2023', 'Renkum'],
                ['2024', 'Rheden'],
                ['2025', 'Rozendaal'],
                ['2026', 'Westervoort'],
                ['2027', 'Zevenaar'],
            ],
        ],
        'street' => ['name' => 'Straatnaam', 'validation_key' => RecordValidationKey::STREET_NAME],
        'house_number' => ['name' => 'Huisnummer', 'validation_key' => RecordValidationKey::HOUSE_NUMBER],
        'house_letter' => ['name' => 'Huisletter', 'validation_key' => RecordValidationKey::HOUSE_LETTER],
        'house_number_addition' => [
            'name' => 'Huisnummertoevoeging',
            'validation_key' => RecordValidationKey::HOUSE_ADDITION,
        ],
        'postal_code' => ['name' => 'Postcode', 'validation_key' => RecordValidationKey::POSTCODE],
        'city' => ['name' => 'Woonplaats', 'validation_key' => RecordValidationKey::CITY_NAME],
    ],
];
