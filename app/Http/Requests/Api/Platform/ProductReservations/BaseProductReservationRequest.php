<?php

namespace App\Http\Requests\Api\Platform\ProductReservations;

use App\Models\Implementation;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationField;
use App\Modules\ProductReservation\Data\ProductReservationProfile;
use App\Modules\ProductReservation\Data\ProductReservationSelection;
use App\Modules\ProductReservation\Services\ProductReservationSelectionResolver;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Services\FileService\Models\File;
use Exception;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

abstract class BaseProductReservationRequest extends BaseProductReservationFieldRequest
{
    private ?Implementation $implementation = null;

    /**
     * @return bool
     */
    public function authorize(): bool
    {
        return $this->isAuthenticated() && Gate::allows('create', ProductReservation::class);
    }

    /**
     * @return Implementation
     */
    public function implementation(): Implementation
    {
        return $this->implementation ??= Implementation::query()
            ->where('key', $this->implementation_key())
            ->firstOrFail();
    }

    /**
     * @throws Exception
     * @return ProductReservationSelection
     */
    public function resolveEligibleSelection(): ProductReservationSelection
    {
        $ids = $this->validated();

        return (new ProductReservationSelectionResolver())->resolve(
            $this->identity(),
            $ids['product_id'],
            $ids['voucher_id'],
            $ids['pass_id'] ?? null,
            $this->implementation()->webshop_reservation_mode,
        );
    }

    /**
     * @return array
     */
    protected function idRules(): array
    {
        return ['bail', 'integer', 'min:1'];
    }

    /**
     * @return array
     */
    protected function selectionRules(): array
    {
        return [
            'product_id' => ['required', ...$this->idRules()],
            'voucher_id' => ['required', ...$this->idRules()],
            'pass_id' => ['sometimes', 'required', ...$this->idRules()],
        ];
    }

    /**
     * @param ProductReservationSelection $selection
     * @param bool $forSubmission
     * @throws ValidationException
     * @return array
     */
    protected function validateReservationFields(ProductReservationSelection $selection, bool $forSubmission): array
    {
        $product = $selection->product;
        $isLockedProfileMode = $selection->pass && $this->implementation()->pass_reservation_profile_mode->isLocked();

        $profileFields = [];
        $addressRules = [];

        if ($isLockedProfileMode) {
            $profileFields = $this->lockedProfileFields($selection->pass, $product, $forSubmission);
        } elseif ($forSubmission && $product->isReservationAddressFieldRequested()) {
            $addressRules = $this->addressRules($product);
        }

        $customFields = $this->customFieldValidation($product);

        $rules = [
            ...$this->reservationFieldRules($product, $isLockedProfileMode, $forSubmission),
            ...$addressRules,
            ...$customFields['rules'],
        ];

        $messages = [
            'birth_date.date_format' => trans('validation.date', [
                'attribute' => trans('validation.attributes.birth_date'),
            ]),
        ];

        $fields = Validator::make($this->all(), $rules, $messages, [
            ...$this->attributes(),
            ...$customFields['attributes'],
        ])->validate();

        if (!empty($fields['custom_fields'])) {
            $this->validateRequesterUploads($product, $fields['custom_fields'], $forSubmission);
        }

        if ($addressRules) {
            $fields['postal_code'] = strtoupper(preg_replace('/\s+/', '', $fields['postal_code'] ?? ''));
        }

        return [...$fields, ...$profileFields];
    }

    /**
     * @param Product|null $product
     * @return array
     */
    protected function addressRules(?Product $product): array
    {
        $hasAddress = $this->anyFilled([
            'city', 'street', 'house_number', 'house_number_addition', 'postal_code',
        ]);

        $required = $hasAddress || $product?->reservation_address_is_required;
        $presence = $required ? 'required' : 'nullable';

        return [
            'city' => [$presence, 'city_name'],
            'street' => [$presence, 'street_name'],
            'house_number' => [$presence, 'house_number'],
            'house_number_addition' => ['nullable', 'house_addition'],
            'postal_code' => [$presence, 'postcode'],
        ];
    }

    /**
     * @param VoucherPass $pass
     * @param Product $product
     * @param bool $forSubmission
     * @throws ValidationException
     * @return array
     */
    private function lockedProfileFields(VoucherPass $pass, Product $product, bool $forSubmission): array
    {
        $pass->load(ProductReservationProfile::relations($product->isReservationAddressFieldRequested()));
        $profile = new ProductReservationProfile($pass, $product);

        $addressRequired = $forSubmission && $product->reservation_address_is_required && !$profile->incomplete;
        $skipBirthDate = $this->boolean('skip_birth_date');
        $birthDateOptional = $product->getReservationBirthDateField() === Product::RESERVATION_FIELD_OPTIONAL;

        $validator = Validator::make($this->all(), [
            'skip_birth_date' => [
                'sometimes',
                'boolean',
                Rule::prohibitedIf($skipBirthDate && !$birthDateOptional),
            ],
            'address_type' => [
                'bail',
                ...$addressRequired ? [] : ['sometimes'],
                'required',
                'string',
                Rule::in(array_keys($profile->addresses)),
            ],
        ], [
            'skip_birth_date.*' => __('validation.product_reservation.birth_date_skip_not_allowed'),
            'address_type.*' => __('validation.product_reservation.address_unavailable'),
        ]);

        if ($profile->incomplete) {
            $validator->errors()->add('pass_profile', __('validation.product_reservation.profile_incomplete'));
        }

        $choices = $validator->validated();
        $fields = $profile->names;

        if ($product->isReservationBirthDateFieldRequested() && !$skipBirthDate) {
            $fields['birth_date'] = $profile->birthDate;
        }

        if ($forSubmission && isset($choices['address_type'])) {
            $fields += $profile->addresses[$choices['address_type']];
        }

        return $fields;
    }

    /**
     * @param Product $product
     * @param bool $locked
     * @param bool $forSubmission
     * @return array
     */
    private function reservationFieldRules(Product $product, bool $locked, bool $forSubmission): array
    {
        $rules = $locked ? [] : ProductReservationProfile::NAME_RULES;

        if ($product->organization->reservation_user_note !== Product::RESERVATION_FIELD_NO) {
            $skipNoteValidation = !$forSubmission && $this->boolean('user_note_skip');

            $rules['user_note'] = $skipNoteValidation
                ? 'nullable|string'
                : [$product->reservation_user_note_is_required ? 'required' : 'nullable', 'string', 'max:400'];
        }

        if (!$forSubmission) {
            $rules['user_note_skip'] = 'sometimes|boolean';
        }

        if ($product->isReservationPhoneFieldRequested()) {
            $rules['phone'] = [$product->reservation_phone_is_required ? 'required' : 'nullable', 'string', 'max:50'];
        }

        if (!$locked && $product->isReservationBirthDateFieldRequested()) {
            $rules['birth_date'] = [
                $product->reservation_birth_date_is_required ? 'required' : 'nullable',
                ...ProductReservationProfile::BIRTH_DATE_RULES,
            ];
        }

        return $rules;
    }

    /**
     * @param Product $product
     * @return array{rules: array, attributes: array}
     */
    private function customFieldValidation(Product $product): array
    {
        if (!$product->reservation_fields_enabled) {
            return ['rules' => [], 'attributes' => []];
        }

        $rules = ['custom_fields' => 'nullable|array'];
        $attributes = [];

        foreach ($product->getAvailableReservationFieldsForRequester() as $field) {
            $key = "custom_fields.$field->id";

            $translated = $field->translateColumns($field->only([
                'label',
            ]));

            $attributes[$key] = $translated['label'] ?? $field->label;
            $rules[$key] = $this->getCustomFieldRules($field, byRequester: true);

            if ($field->type === ReservationField::TYPE_FILE) {
                $rules["$key.*"] = ['required', 'string', 'max:255'];
            }
        }

        return ['rules' => $rules, 'attributes' => $attributes];
    }

    /**
     * @param Product $product
     * @param array $values
     * @param bool $forSubmission
     * @throws ValidationException
     * @return void
     */
    private function validateRequesterUploads(Product $product, array $values, bool $forSubmission): void
    {
        $uploads = [];

        foreach ($product->getAvailableReservationFieldsForRequester() as $field) {
            if ($field->type !== ReservationField::TYPE_FILE) {
                continue;
            }

            foreach ($values[$field->id] ?? [] as $index => $uid) {
                $uploads["custom_fields.$field->id.$index"] = $uid;
            }
        }

        if (!$uploads) {
            return;
        }

        $files = File::query()
            ->whereIn('uid', array_values($uploads))
            ->where('identity_address', $this->auth_address())
            ->where('type', 'product_reservation_custom_field')
            ->whereNull('fileable_id')
            ->whereNull('fileable_type');

        if ($forSubmission) {
            $files->orderBy('id')->lockForUpdate();
        }

        $available = $files->pluck('uid')->flip();

        foreach ($uploads as $key => $uid) {
            if (!$available->has($uid)) {
                throw ValidationException::withMessages([
                    $key => __('validation.exists', ['attribute' => __('validation.attributes.file')]),
                ]);
            }

            $available->forget($uid);
        }
    }
}
