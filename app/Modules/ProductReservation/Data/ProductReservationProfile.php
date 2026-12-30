<?php

namespace App\Modules\ProductReservation\Data;

use App\Enums\RecordValidationKey;
use App\Models\Product;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Queries\VoucherPassQuery;
use App\Validation\RecordValidationRules;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;

final readonly class ProductReservationProfile
{
    public const array NAME_RULES = [
        'first_name' => 'required|string|max:20',
        'last_name' => 'required|string|max:20',
    ];

    public const array BIRTH_DATE_RULES = [
        'date_format:Y-m-d',
        'before_or_equal:today',
    ];

    private const array ADDRESS_KEYS = [
        'street', 'house_number', 'house_letter', 'house_number_addition', 'postal_code', 'city',
        'mailing_street', 'mailing_house_number', 'mailing_house_letter', 'mailing_house_number_addition',
        'mailing_postal_code', 'mailing_city',
    ];

    public array $holder;
    public array $names;
    public ?string $birthDate;
    public bool $incomplete;
    public array $addresses;

    /**
     * @param VoucherPass $pass
     * @param Product $product
     */
    public function __construct(VoucherPass $pass, Product $product)
    {
        $values = $pass->holderProfileValues();
        $this->holder = VoucherPass::holderDataFromValues($values);
        $this->names = array_intersect_key($this->holder, self::NAME_RULES);
        $this->birthDate = self::validatedBirthDate($this->holder);

        $addresses = [];

        if ($product->isReservationAddressFieldRequested()) {
            $addresses = array_filter([
                'registered' => self::address($values, ''),
                'postal' => self::address($values, 'mailing_'),
            ]);
        }

        $this->addresses = $addresses;

        $this->incomplete = blank($values['family_name'] ?? null) ||
            Validator::make($this->names, self::NAME_RULES)->fails() ||
            ($product->reservation_birth_date_is_required && !$this->birthDate) ||
            ($product->reservation_address_is_required && !$this->addresses);
    }

    /**
     * @param array $holder
     * @return string|null
     */
    public static function validatedBirthDate(array $holder): ?string
    {
        return Validator::make($holder, ['birth_date' => ['required', ...self::BIRTH_DATE_RULES]])->passes()
            ? $holder['birth_date']
            : null;
    }

    /**
     * @param bool $withAddresses
     * @return array
     */
    public static function relations(bool $withAddresses): array
    {
        return [
            'owner_identity.profiles.profile_records' => static function (HasMany $query) use ($withAddresses) {
                VoucherPassQuery::loadOwnerProfileRecords($query, $withAddresses ? self::ADDRESS_KEYS : []);
            },
        ];
    }

    /**
     * @param array $values
     * @param string $prefix
     * @return array|null
     */
    private static function address(array $values, string $prefix): ?array
    {
        $address = [
            'street' => $values[$prefix . 'street'] ?? null,
            'house_number' => $values[$prefix . 'house_number'] ?? null,
            'house_letter' => $values[$prefix . 'house_letter'] ?? null,
            'house_number_addition' => $values[$prefix . 'house_number_addition'] ?? null,
            'postal_code' => $values[$prefix . 'postal_code'] ?? null,
            'city' => $values[$prefix . 'city'] ?? null,
        ];

        $validator = Validator::make($address, [
            'street' => 'required|string|max:100',
            'house_number' => 'required|house_number',
            'house_letter' => ['nullable', ...RecordValidationRules::rules(RecordValidationKey::HOUSE_LETTER)],
            'house_number_addition' => 'nullable|house_addition',
            'postal_code' => 'required|postcode',
            'city' => 'required|string|max:50',
        ]);

        if ($validator->fails()) {
            return null;
        }

        $addition = trim($address['house_letter'] . ' ' . $address['house_number_addition']);
        $address['house_number_addition'] = $addition !== '' ? $addition : null;
        $address['postal_code'] = strtoupper(str_replace(' ', '', $address['postal_code']));

        unset($address['house_letter']);

        return $address;
    }
}
