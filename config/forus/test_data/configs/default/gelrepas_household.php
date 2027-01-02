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
        'bsn' => ['name' => 'Burgerservicenummer', 'validation_key' => RecordValidationKey::BSN],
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
        'has_different_address' => [
            'name' => 'Ander woonadres',
            'type' => RecordType::TYPE_BOOL,
            'control_type' => RecordType::CONTROL_TYPE_CHECKBOX,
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
