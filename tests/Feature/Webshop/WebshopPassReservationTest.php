<?php

namespace Tests\Feature\Webshop;

use App\Models\Enums\PassReservationProfileMode;
use App\Models\Enums\WebshopWalletMode;
use App\Models\Identity;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Profile;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesVoucherPassContentFixtures;
use Throwable;

class WebshopPassReservationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesProductReservations;
    use MakesTestVoucherPasses;
    use MakesVoucherPassContentFixtures;

    private const array REGISTERED = [
        'street' => 'Parkstraat',
        'house_number' => '12',
        'house_number_addition' => '0',
        'postal_code' => '6811 ab',
        'city' => 'Arnhem',
    ];

    private const array POSTAL = [
        'mailing_street' => 'Kerkstraat',
        'mailing_house_number' => '34',
        'mailing_house_letter' => 'B',
        'mailing_house_number_addition' => '2',
        'mailing_postal_code' => '6511 cd',
        'mailing_city' => 'Nijmegen',
    ];

    private const array MANUAL_FIELDS = [
        'first_name' => 'Jan',
        'last_name' => 'Visser',
        'birth_date' => '1985-03-10',
        'street' => 'Markt',
        'house_number' => '56',
        'house_number_addition' => 'A',
        'postal_code' => '1234AB',
        'city' => 'Utrecht',
    ];

    /**
     * @return array
     */
    public static function addressPresets(): array
    {
        return [
            'registered only' => [self::REGISTERED, ['registered'], 'registered'],
            'postal only' => [self::POSTAL, ['postal'], 'postal'],
            'choose postal' => [[...self::REGISTERED, ...self::POSTAL], ['registered', 'postal'], 'postal'],
        ];
    }

    /**
     * @param array $records
     * @param array $types
     * @param string $selected
     * @throws Throwable
     * @return void
     */
    #[DataProvider('addressPresets')]
    public function testLockedReservationUsesTheSelectedIssuerProfile(
        array $records,
        array $types,
        string $selected,
    ): void {
        [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $profile->updateRecords($records);

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        [$passOption, $quote] = $this->passOptionAndQuote($selection, $headers);

        $this->assertFalse($passOption['profile_incomplete']);
        $this->assertSame('Ada', $passOption['first_name']);
        $this->assertSame('van Dijk', $passOption['last_name']);
        $this->assertSame('1990-05-12', $passOption['owner_birth_date']);
        $this->assertSame($types, array_column($passOption['addresses'], 'type'));

        $address = array_column($passOption['addresses'], null, 'type')[$selected];

        $expected = $selected === 'postal'
            ? 'Kerkstraat 34, B 2, 6511CD, Nijmegen'
            : 'Parkstraat 12, 0, 6811AB, Arnhem';

        $this->assertSame($selected === 'postal' ? '6511CD' : '6811AB', $address['postal_code']);
        $this->assertSame($selected === 'postal' ? 'B 2' : '0', $address['house_number_addition']);

        $this->apiValidateReservationFieldsRequest($selection, $headers)->assertSuccessful();

        $booking = [...$selection, ...self::MANUAL_FIELDS, 'quote' => $quote];
        $this->assertBookingRejectedOnUnusedVoucher($voucher, $booking, $headers, 'address_type');

        $booking['address_type'] = $selected;

        $this->assertBookingRejectedOnUnusedVoucher(
            $voucher,
            [...$booking, 'skip_birth_date' => true],
            $headers,
            'skip_birth_date',
        );

        $reservation = $this->book($booking, $headers);

        $this->assertSame('Ada', $reservation->first_name);
        $this->assertSame('van Dijk', $reservation->last_name);
        $this->assertSame('1990-05-12', $reservation->birth_date->toDateString());
        $this->assertSame($expected, $reservation->address);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame($pass->id, $reservation->voucher_pass_id);
        $this->assertSame($pass->target_identity_id, $reservation->created_by_identity_id);
        $this->assertSame($pass->owner_identity_id, $reservation->product_voucher->identity_id);

        $this
            ->apiGetWebshopReservationRequest($reservation, $headers)
            ->assertOk()
            ->assertJsonPath('data.address', $expected);
    }

    /**
     * Preserve the full city name and combined house letter and addition from the profile's mailing address.
     *
     * @throws Throwable
     * @return void
     */
    public function testLockedReservationPreservesLongProfileAddressFields(): void
    {
        [
            'product' => $product,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $product->update(['reservation_address' => Product::RESERVATION_FIELD_REQUIRED]);

        $profile->updateRecords([
            ...self::POSTAL,
            'mailing_city' => str_repeat('ë', 100),
            'mailing_house_number_addition' => 'A-12345678',
        ]);

        [$pass, $quote] = $this->passOptionAndQuote($selection, $headers);
        $this->assertFalse($pass['profile_incomplete']);

        $reservation = $this->book([...$selection, 'quote' => $quote, 'address_type' => 'postal'], $headers);

        $this->assertSame(str_repeat('ë', 100), $reservation->city);
        $this->assertSame('B A-12345678', $reservation->house_nr_addition);
    }

    /**
     * @return array
     */
    public static function incompleteProfiles(): array
    {
        return [
            'missing given name' => ['given_name', null],
            'missing surname with prefix' => ['family_name', null],
            'missing birth date' => ['birth_date', null],
            'future birth date' => ['birth_date', '2999-01-01'],
            'missing required address' => ['street', null],
        ];
    }

    /**
     * @param string $key
     * @param string|null $value
     * @throws Throwable
     * @return void
     */
    #[DataProvider('incompleteProfiles')]
    public function testIncompleteProfileStaysSelectableButCannotBeBooked(string $key, ?string $value): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $profile->updateRecords([...self::REGISTERED, $key => $value]);
        $this->requireProviderProfileFields($product);

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_GLOBAL,
            'reservation_address' => Product::RESERVATION_FIELD_GLOBAL,
        ]);

        [$passOption, $quote] = $this->passOptionAndQuote($selection, $headers);
        $this->assertTrue($passOption['profile_incomplete']);

        $this->assertSelectionRejected(
            $voucher,
            [...$selection, ...self::MANUAL_FIELDS],
            $quote,
            $headers,
            'pass_profile',
        );
    }

    /**
     * @return array
     */
    public static function profileFieldChoices(): array
    {
        return [
            'today is valid' => ['optional', 0, false],
            'skip optional birth date' => ['optional', -1, true],
            'future date is unavailable' => ['optional', 1, false],
            'unrequested fields' => ['no', -1, false],
        ];
    }

    /**
     * @param string $mode
     * @param int $days
     * @param bool $skipDate
     * @throws Throwable
     * @return void
     */
    #[DataProvider('profileFieldChoices')]
    public function testLockedReservationSharesOnlyRequestedProfileFields(string $mode, int $days, bool $skipDate): void
    {
        [
            'product' => $product,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $birthDate = today()->addDays($days);
        $date = $birthDate->toDateString();
        $profile->updateRecords([...self::REGISTERED, ...self::POSTAL, 'birth_date' => $date]);
        $this->requireProviderProfileFields($product);

        $product->update(['reservation_birth_date' => $mode, 'reservation_address' => $mode]);

        [$passOption, $quote] = $this->passOptionAndQuote($selection, $headers);

        $this->assertFalse($passOption['profile_incomplete']);
        $this->assertCount($mode === 'no' ? 0 : 2, $passOption['addresses']);
        $this->assertSame($days > 0 ? null : $date, $passOption['owner_birth_date']);

        $this->assertSame(
            $days > 0 ? null : format_date_locale($birthDate, 'short_date_locale'),
            $passOption['owner_birth_date_locale'],
        );

        $fields = [...$selection, ...self::MANUAL_FIELDS];

        if ($skipDate) {
            $fields['skip_birth_date'] = true;
        }

        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $reservation = $this->book([...$fields, 'quote' => $quote], $headers);
        $expectedDate = $skipDate || $mode === 'no' || $days > 0 ? null : $date;

        $this->assertSame($expectedDate, $reservation->birth_date?->toDateString());
        $this->assertSame('', $reservation->address);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testBookingRejectsRemovedPostalAddress(): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $birthDate = today()->subDay();
        $profile->updateRecords([...self::REGISTERED, ...self::POSTAL, 'birth_date' => $birthDate->toDateString()]);
        $this->requireProviderProfileFields($product);

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        [$passOption, $quote] = $this->passOptionAndQuote($selection, $headers);

        $this->assertFalse($passOption['profile_incomplete']);
        $this->assertSame(['registered', 'postal'], array_column($passOption['addresses'], 'type'));
        $this->assertSame($birthDate->toDateString(), $passOption['owner_birth_date']);
        $this->assertSame(format_date_locale($birthDate, 'short_date_locale'), $passOption['owner_birth_date_locale']);

        $fields = [...$selection, ...self::MANUAL_FIELDS, 'address_type' => 'postal'];
        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $profile->updateRecords(['mailing_street' => null]);

        $this->assertBookingRejectedOnUnusedVoucher(
            $voucher,
            [...$fields, 'quote' => $quote],
            $headers,
            'address_type',
        );

        [$updated] = $this->passOptionAndQuote($selection, $headers);
        $this->assertSame(['registered'], array_column($updated['addresses'], 'type'));
    }

    /**
     * @return array
     */
    public static function accessChanges(): array
    {
        return [
            'deactivated by sponsor' => ['sponsor', 'pass_id'],
            'deactivated by owner' => ['owner', 'pass_id'],
            'sharing revoked' => ['revoked', 'pass_id'],
            'new recipient' => ['reassigned', 'pass_id'],
            'fund override replaced' => ['coverage', 'voucher_id'],
        ];
    }

    /**
     * @param string $change
     * @param string $error
     * @throws Throwable
     * @return void
     */
    #[DataProvider('accessChanges')]
    public function testBookingRechecksPassAccessAndCoverage(string $change, string $error): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $pass->explicit_funds()->attach($voucher->fund_id);
        $other = $this->shareWith($pass, $pass->target_identity);
        [, $quote] = $this->passOptionAndQuote($selection, $headers);

        $this->apiValidateReservationFieldsRequest($selection, $headers)->assertSuccessful();

        match ($change) {
            'sponsor' => $pass->update(['state' => VoucherPass::STATE_DEACTIVATED]),
            'owner' => $pass->forceFill(['deactivated_by_owner' => true])->save(),
            'revoked' => $pass->update(['target_identity_id' => $pass->owner_identity_id]),
            'reassigned' => $pass->update(['target_identity_id' => $this->makeIdentity()->id]),
            'coverage' => $pass->explicit_funds()->sync([$this->makeTestFund($pass->organization)->id]),
        };

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.passes')
            ->assertJsonPath('data.passes.0.id', $other->id)
            ->assertJsonPath('data.passes.0.voucher_ids', [$voucher->id]);

        $this->assertSelectionRejected($voucher, $selection, $quote, $headers, $error);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedReservationAccessFollowsCurrentVoucherCoverage(): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $owner = $pass->owner_identity;
        $fund = $voucher->fund;
        $ownerHeaders = $this->makeWebshopHeaders($owner, $fund);
        $unrelated = $this->makeWebshopHeaders($this->makeIdentity(), $fund);

        [, $quote] = $this->passOptionAndQuote($selection, $headers);
        $history = $this->makePassReservationHistoryFixture($pass, $fund, $owner);
        $accepted = $history['parentVoucher']->product_reservations()->sole();

        $direct = [
            'product_id' => $product->id,
            'first_name' => 'Ada',
            'last_name' => 'van Dijk',
        ];

        $response = $this->apiStoreProductReservationRequest([
            ...$direct,
            'voucher_id' => $history['otherCoveredVoucher']->id,
        ], $ownerHeaders);

        $earlier = ProductReservation::findOrFail($response->assertSuccessful()->json('data.id'));
        $this->assertSame($owner->id, $earlier->created_by_identity_id);
        $this->assertNull($earlier->voucher_pass_id);

        $personal = $this->book([...$direct, 'voucher_id' => $history['recipientVoucher']->id], $headers);
        $shared = $this->book([...$selection, 'quote' => $quote], $headers);
        $this->assertSame($pass->target_identity_id, $shared->created_by_identity_id);

        $other = $this->shareWith($pass, $pass->target_identity);

        $rows = $this->apiGetWebshopPassReservationsRequest($pass, $headers)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$accepted->id, $earlier->id, $shared->id], array_column($rows, 'id'));

        $this
            ->apiGetWebshopReservationsRequest($headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $personal->id);

        $this->apiGetWebshopReservationsRequest($ownerHeaders)->assertOk()->assertJsonCount(3, 'data');

        foreach ([$earlier, $shared] as $reservation) {
            $this
                ->apiGetWebshopReservationRequest($reservation, $headers)
                ->assertOk()
                ->assertJsonPath('data.id', $reservation->id);
        }

        $this->apiGetWebshopReservationRequest($shared, $unrelated)->assertForbidden();
        $this->apiCancelWebshopReservationRequest($shared, $unrelated)->assertForbidden();

        $pass->update(['target_identity_id' => $owner->id]);
        $this->apiGetWebshopPassReservationsRequest($pass, $headers)->assertForbidden();
        $this->apiGetWebshopReservationRequest($shared, $headers)->assertOk();
        $this->apiCancelWebshopReservationRequest($earlier, $headers)->assertSuccessful();
        $this->assertTrue($earlier->refresh()->isCanceledByClient());

        $other->update(['target_identity_id' => $owner->id]);
        $this->apiGetWebshopReservationRequest($shared, $headers)->assertForbidden();
        $this->apiCancelWebshopReservationRequest($shared, $headers)->assertForbidden();
        $this->assertTrue($shared->refresh()->isPending());

        $this->apiGetWebshopReservationRequest($shared, $ownerHeaders)->assertOk();
        $this->apiCancelWebshopReservationRequest($shared, $ownerHeaders)->assertSuccessful();
        $this->assertTrue($shared->refresh()->isCanceledByClient());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRequiredReservationFilesMustBeLiveAndUniqueAcrossFields(): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        Storage::fake('local');
        Storage::fake('public');

        $provider = $product->organization;
        $actor = $pass->target_identity;

        $proof = $this->makeReservationFileField($provider, 'Proof', ReservationField::FILLABLE_BY_REQUESTER, true);
        $consent = $this->makeReservationFileField($provider, 'Consent', ReservationField::FILLABLE_BY_REQUESTER, true);
        $consent->update(['order' => 2]);

        $proofFile = $this->apiUploadProductReservationCustomFieldFile($actor);
        $deletedFile = $this->apiUploadProductReservationCustomFieldFile($actor);
        $deletedFile->delete();
        $this->assertSoftDeleted($deletedFile);

        [, $quote] = $this->passOptionAndQuote($selection, $headers);
        $fields = [...$selection, 'custom_fields' => [$proof->id => [$proofFile->uid]]];

        foreach ([$deletedFile, $proofFile] as $invalidFile) {
            $fields['custom_fields'][$consent->id] = [$invalidFile->uid];

            $this->assertSelectionRejected(
                $voucher,
                $fields,
                $quote,
                $headers,
                "custom_fields.$consent->id.0",
            );

            $this->assertNull($proofFile->refresh()->fileable_id);
            $this->assertNull($proofFile->fileable_type);
            $this->assertFalse($proofFile->trashed());
        }

        $this->assertNull($deletedFile->refresh()->fileable_id);
        $this->assertNull($deletedFile->fileable_type);

        $consentFile = $this->apiUploadProductReservationCustomFieldFile($actor);
        $fields['custom_fields'][$consent->id] = [$consentFile->uid];
        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $reservation = $this->book([...$fields, 'quote' => $quote], $headers);
        $values = $reservation->custom_fields->keyBy('reservation_field_id');

        $this->assertSame([$proofFile->uid], $values[$proof->id]->files->pluck('uid')->all());
        $this->assertSame([$consentFile->uid], $values[$consent->id]->files->pluck('uid')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPrefillKeepsEditableFieldsAndRequiresTheActorsUpload(): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        Storage::fake('local');
        Storage::fake('public');

        $actor = $pass->target_identity;
        $provider = $product->organization;

        $profile->updateRecords(self::REGISTERED);
        $original = $pass->fresh()->holderProfileValues();

        $voucher->fund->getImplementation()->forceFill([
            'pass_reservation_profile_mode' => PassReservationProfileMode::Prefill,
        ])->save();

        $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_REQUIRED]);

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_phone' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        $file = $this->makeReservationFileField($provider, 'Proof', ReservationField::FILLABLE_BY_REQUESTER, true);

        $text = $provider->reservation_fields()->create([
            'label' => 'Size',
            'type' => ReservationField::TYPE_TEXT,
            'required' => true,
            'fillable_by' => ReservationField::FILLABLE_BY_REQUESTER,
            'order' => 2,
        ]);

        [$passOption, $quote] = $this->passOptionAndQuote($selection, $headers);

        $this->assertSame([], $passOption['addresses']);
        $this->assertFalse($passOption['profile_incomplete']);

        $upload = $this->apiUploadProductReservationCustomFieldFile($actor);
        $foreign = $this->apiUploadProductReservationCustomFieldFile($pass->owner_identity);

        $fields = [
            ...$selection,
            ...self::MANUAL_FIELDS,
            'birth_date' => today()->toDateString(),
            'phone' => '0612345678',
            'custom_fields' => [$file->id => [$upload->uid], $text->id => 'Medium'],
        ];

        $deferred = [...$fields, 'user_note_skip' => true];
        $this->apiValidateReservationFieldsRequest($deferred, $headers)->assertSuccessful();

        $this->assertBookingRejectedOnUnusedVoucher(
            $voucher,
            [...$deferred, 'quote' => $quote],
            $headers,
            'user_note',
        );

        $fields['user_note'] = 'Please call first';

        $this->assertSelectionRejected(
            $voucher,
            [...$fields, 'birth_date' => today()->addDay()->toDateString()],
            $quote,
            $headers,
            'birth_date',
        );

        $forged = $fields;
        $forged['custom_fields'][$file->id] = [$foreign->uid];
        $this->assertSelectionRejected($voucher, $forged, $quote, $headers, "custom_fields.$file->id.0");

        foreach ([$upload, $foreign] as $attachment) {
            $this->assertNull($attachment->refresh()->fileable_id);
            $this->assertNull($attachment->fileable_type);
            $this->assertFalse($attachment->trashed());
        }

        $reservation = $this->book([...$fields, 'quote' => $quote], $headers);

        $this->assertDatabaseHas('product_reservations', [
            'id' => $reservation->id,
            'first_name' => $fields['first_name'],
            'last_name' => $fields['last_name'],
            'street' => $fields['street'],
            'house_nr' => $fields['house_number'],
            'house_nr_addition' => $fields['house_number_addition'],
            'postal_code' => $fields['postal_code'],
            'city' => $fields['city'],
            'birth_date' => $fields['birth_date'],
            'phone' => $fields['phone'],
            'user_note' => $fields['user_note'],
        ]);

        $values = $reservation->custom_fields->keyBy('reservation_field_id');
        $this->assertSame('Medium', $values[$text->id]->value);
        $this->assertSame([$upload->uid], $values[$file->id]->files->pluck('uid')->all());
        $this->assertSame($original, $pass->fresh()->holderProfileValues());

        $otherRecipient = $this->makeIdentity();
        $this->shareWith($pass, $otherRecipient);
        $otherHeaders = $this->makeWebshopHeaders($otherRecipient, $voucher->fund);

        $this->apiGetWebshopReservationRequest($reservation, $otherHeaders)->assertOk();
        $this->apiDownloadFileRequest($actor, $upload)->assertSuccessful();
        $this->apiDownloadFileRequest($otherRecipient, $upload)->assertForbidden();
    }

    /**
     * @return array
     */
    public static function approvalChanges(): array
    {
        return [
            'smaller subsidy' => [false],
            'only approval withdrawn' => [true],
        ];
    }

    /**
     * @param bool $withdraw
     * @throws Throwable
     * @return void
     */
    #[DataProvider('approvalChanges')]
    public function testBookingRequiresTheCurrentPassQuote(bool $withdraw): void
    {
        [
            'product' => $product,
            'voucher' => $voucher,
            'selection' => $selection,
            'headers' => $headers,
        ] = $this->makePassReservationFixture();

        $approval = $product->getFundProviderProduct($voucher->fund);
        $product->fund_provider_products()->whereKeyNot($approval->id)->delete();
        $approval->fund_provider->update(['allow_products' => false]);
        $approval->update(['payment_type' => 'subsidy', 'amount' => 6, 'limit_per_identity' => 2]);

        [, $quote] = $this->passOptionAndQuote($selection, $headers);
        $this->assertSame('4.00', $quote['amount_voucher']);
        $this->assertNull($quote['price_discount']);
        $this->apiValidateReservationFieldsRequest($selection, $headers)->assertSuccessful();

        $booking = [...$selection, 'quote' => $quote];

        if ($withdraw) {
            $approval->delete();

            $this
                ->apiGetReservationOptionsRequest($product->id, $headers)
                ->assertOk()
                ->assertJsonPath('data.passes', [])
                ->assertJsonPath('data.vouchers', []);

            $this->assertBookingRejectedOnUnusedVoucher($voucher, $booking, $headers, 'product_id');

            return;
        }

        $this->assertBookingRejectedOnUnusedVoucher($voucher, $selection, $headers, 'quote');

        $incomplete = $quote;
        unset($incomplete['price_discount']);

        foreach ([$incomplete, [...$quote, 'payment_source' => 'external']] as $invalid) {
            $this->assertBookingRejectedOnUnusedVoucher(
                $voucher,
                [...$selection, 'quote' => $invalid],
                $headers,
                'quote',
            );
        }

        $replacement = $approval->replicate();
        $replacement->fill(['amount' => 2])->save();
        $this->assertBookingRejectedOnUnusedVoucher($voucher, $booking, $headers, 'quote');

        $ownerHeaders = $this->makeWebshopHeaders($voucher->identity, $voucher->fund);

        $direct = [
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'Ada',
            'last_name' => 'van Dijk',
        ];

        $this->assertBookingRejectedOnUnusedVoucher(
            $voucher,
            [...$direct, 'quote' => $quote],
            $ownerHeaders,
            'quote',
        );

        [, $current] = $this->passOptionAndQuote($selection, $headers);
        $this->assertSame('8.00', $current['price_user']);
        $this->assertSame('8.00', $current['amount_voucher']);

        $reservation = $this->book([...$selection, 'quote' => $current], $headers);

        $this->assertSame($replacement->id, $reservation->fund_provider_product_id);
        $this->assertSame('10.00', currency_format($reservation->amount));
        $this->assertSame('8.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);

        $this->apiStoreProductReservationRequest($direct, $ownerHeaders)->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return array{
     *     product: Product,
     *     voucher: Voucher,
     *     pass: VoucherPass,
     *     profile: Profile,
     *     selection: array,
     *     headers: array,
     * }
     */
    private function makePassReservationFixture(): array
    {
        [
            'sharedPass' => $pass,
            'organization' => $sponsor,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makePassOwnerProfileFixture();

        $fund->getImplementation()->forceFill([
            'webshop_reservation_mode' => WebshopWalletMode::BothPassesPrimary,
            'pass_reservation_profile_mode' => PassReservationProfileMode::Locked,
        ])->save();

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund]);

        $product->update([
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
            'reservation_fields_enabled' => true,
            'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
            'reservation_birth_date' => Product::RESERVATION_FIELD_NO,
            'reservation_address' => Product::RESERVATION_FIELD_NO,
        ]);

        $profile = $sponsor->findOrMakeProfile($owner);
        $voucher = $this->makeTestVoucher($fund, $owner);
        $headers = $this->makeWebshopHeaders($recipient, $fund);

        $selection = [
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'pass_id' => $pass->id,
        ];

        return [
            'product' => $product,
            'voucher' => $voucher,
            'pass' => $pass,
            'profile' => $profile,
            'selection' => $selection,
            'headers' => $headers,
        ];
    }

    /**
     * @param Product $product
     * @return void
     */
    private function requireProviderProfileFields(Product $product): void
    {
        $product->organization->update([
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
        ]);
    }

    /**
     * @param array $selection
     * @param array $headers
     * @return array{array, array}
     */
    private function passOptionAndQuote(array $selection, array $headers): array
    {
        $options = $this
            ->apiGetReservationOptionsRequest($selection['product_id'], $headers)
            ->assertOk()
            ->json('data');

        $pass = array_column($options['passes'], null, 'id')[$selection['pass_id']];
        $this->assertSame([$selection['voucher_id']], $pass['voucher_ids']);

        return [$pass, array_column($options['vouchers'], 'quote', 'id')[$selection['voucher_id']]];
    }

    /**
     * @param array $booking
     * @param array $headers
     * @return ProductReservation
     */
    private function book(array $booking, array $headers): ProductReservation
    {
        $response = $this->apiStoreProductReservationRequest($booking, $headers)->assertSuccessful();

        return ProductReservation::findOrFail($response->json('data.id'));
    }

    /**
     * @param VoucherPass $pass
     * @param Identity $recipient
     * @throws Throwable
     * @return VoucherPass
     */
    private function shareWith(VoucherPass $pass, Identity $recipient): VoucherPass
    {
        return $this->makeTestVoucherPass($pass->organization, $pass->owner_identity, $recipient, [
            'voucher_pass_type_id' => $pass->voucher_pass_type_id,
        ]);
    }
}
