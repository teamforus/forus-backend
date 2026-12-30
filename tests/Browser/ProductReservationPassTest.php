<?php

namespace Tests\Browser;

use App\Models\Enums\PassReservationProfileMode;
use App\Models\Enums\WebshopWalletMode;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasProductReservationActions;
use Tests\DuskTestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\UsesPdfFixtures;
use Throwable;

class ProductReservationPassTest extends DuskTestCase
{
    use UsesPdfFixtures;
    use HasFrontendActions;
    use MakesTestVoucherPasses;
    use MakesProductReservations;
    use HasProductReservationActions;

    private const array HOLDER = [
        'given_name' => 'Ada',
        'family_name_prefix' => 'van',
        'family_name' => 'Dijk',
        'birth_date' => '1990-05-12',
    ];

    private const array REGISTERED = [
        'street' => 'Parkstraat',
        'house_number' => '12',
        'house_number_addition' => 'A',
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

    /**
     * @throws Throwable
     * @return void
     */
    public function testOwnerReservesWithLockedPassProfile(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothPassesPrimary,
            WebshopWalletMode::PassesOnly,
            PassReservationProfileMode::Locked,
        );

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        $sponsor->findOrMakeProfile($actor)->updateRecords([...self::HOLDER, ...self::REGISTERED]);
        $pass = $this->makePassForActor($sponsor, $actor, $actor, $fund);
        $voucher = $this->makeTestVoucher($fund, $actor);
        $uncovered = $this->makeUncoveredVoucher($implementation, $product, $actor);

        $this->browse(function (Browser $browser) use ($implementation, $actor, $product, $pass, $voucher, $uncovered) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $this->openReservationModal($browser);

            $browser
                ->waitFor('@reservationStepPass')
                ->assertVisible('@userVoucherPasses')
                ->assertMissing('@reservationTabs')
                ->assertVisible("@reservationPassGroup_owned @reservationPass$pass->id")
                ->assertMissing('@reservationPassGroup_shared');

            $this->selectReservationPass($browser, $pass);
            $browser->assertMissing('@reservationTabs')->assertMissing("@reservationVoucher$uncovered->id");
            $this->selectReservationVoucher($browser, $voucher);
            $this->continueReservationTo($browser, 'Details');
            $this->assertLockedHolder($browser);
            $browser->assertMissing('@reservationSkipBirthDate');

            $this->continueReservationTo($browser, 'Address');

            $browser
                ->assertMissing('@reservationAddressType')
                ->assertMissing('@productReserveAddressForm')
                ->assertSeeIn('@reservationAddressPreview_registered', 'Parkstraat 12 A, 6811AB Arnhem');

            $this->continueReservationTo($browser, 'Confirm');

            $this->assertReservationSummary($browser, [
                'first_name' => 'Ada',
                'last_name' => 'van Dijk',
                'birth_date' => '12-05-1990',
                'address' => 'Parkstraat 12 A, 6811AB, Arnhem',
            ]);

            $reservation = $this->bookWithPass($browser, $product, $actor, $voucher, $pass);
            $this->assertSame('Ada', $reservation->first_name);
            $this->assertSame('van Dijk', $reservation->last_name);
            $this->assertSame('1990-05-12', $reservation->birth_date->toDateString());
            $this->assertSame('Parkstraat 12, A, 6811AB, Arnhem', $reservation->address);
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedPassReservationUsesPostalAddressAndOmitsBirthDate(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothPassesPrimary,
            WebshopWalletMode::PassesOnly,
            PassReservationProfileMode::Locked,
        );

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_OPTIONAL,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_phone' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $sponsor->findOrMakeProfile($owner)->updateRecords([...self::HOLDER, ...self::REGISTERED, ...self::POSTAL]);

        $sponsor->findOrMakeProfile($actor)->updateRecords([
            'given_name' => 'Jan',
            'family_name' => 'Visser',
            'birth_date' => '1985-03-10',
            ...self::REGISTERED,
            'street' => 'Markt',
        ]);

        $pass = $this->makePassForActor($sponsor, $owner, $actor, $fund);
        $voucher = $this->makeTestVoucher($fund, $owner);
        $ownerRecords = $this->profileRecords($sponsor, $owner);
        $actorRecords = $this->profileRecords($sponsor, $actor);

        $this->browse(function (Browser $browser) use ($implementation, $actor, $product, $pass, $voucher) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $this->openReservationModal($browser);

            $browser
                ->waitFor('@reservationStepPass')
                ->assertMissing('@reservationTabs')
                ->assertMissing('@reservationPassGroup_owned')
                ->assertVisible("@reservationPassGroup_shared @reservationPass$pass->id");

            $this->selectReservationPass($browser, $pass);
            $this->selectReservationVoucher($browser, $voucher);
            $this->continueReservationTo($browser, 'Details');
            $this->assertLockedHolder($browser);

            $date = '@productReserveFormBirthDate input';
            $browser->click('@reservationSkipBirthDate')->assertInputValue($date, '')->assertDisabled($date);
            $this->assertNotEmpty($browser->attribute($date, 'placeholder'));

            $browser
                ->click('@reservationSkipBirthDate')
                ->assertInputValue($date, '12-05-1990')
                ->click('@reservationSkipBirthDate')
                ->type('@productReserveFormPhone', '0612345678');

            $this->continueReservationTo($browser, 'Address');

            $browser
                ->assertMissing('@productReserveAddressForm')
                ->assertSeeIn('@reservationAddressPreview_registered', 'Parkstraat 12 A')
                ->click('@reservationAddressType')
                ->waitFor('@reservationAddressOption_postal')
                ->click('@reservationAddressOption_postal')
                ->waitFor('@reservationAddressPreview_postal')
                ->assertSeeIn('@reservationAddressPreview_postal', 'Kerkstraat 34 B 2, 6511CD Nijmegen');

            $this->continueReservationTo($browser, 'Confirm');

            $this->assertReservationSummary($browser, [
                'first_name' => 'Ada',
                'last_name' => 'van Dijk',
                'phone' => '0612345678',
                'birth_date' => null,
                'address' => 'Kerkstraat 34 B 2, 6511CD, Nijmegen',
            ]);

            $reservation = $this->bookWithPass($browser, $product, $actor, $voucher, $pass);
            $this->assertNull($reservation->birth_date);
            $this->assertSame('0612345678', $reservation->phone);
            $this->assertSame('Kerkstraat 34, B 2, 6511CD, Nijmegen', $reservation->address);

            $browser
                ->visit($implementation->urlWebshop("voucher-passes/$pass->id"))
                ->waitFor("@passReservation$reservation->id")
                ->assertSeeIn("@passReservation$reservation->id", $reservation->code)
                ->click("@passReservation$reservation->id")
                ->waitFor('@reservationOverview')
                ->assertSeeIn('@reservationOverviewCode', $reservation->code)
                ->click('@reservationOverview @btnCancelReservation')
                ->waitFor('@modalProductReserveCancel @btnSubmit')
                ->click('@modalProductReserveCancel @btnSubmit');

            $this->assertAndCloseSuccessNotification($browser);
            $this->assertTrue($reservation->refresh()->isCanceledByClient());
            $this->logout($browser);
        });

        $this->assertSame($ownerRecords, $this->profileRecords($sponsor, $owner));
        $this->assertSame($actorRecords, $this->profileRecords($sponsor, $actor));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIncompletePassProfileAllowsChangingPass(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothPassesPrimary,
            WebshopWalletMode::PassesOnly,
            PassReservationProfileMode::Locked,
        );

        $product->update(['reservation_address' => Product::RESERVATION_FIELD_REQUIRED]);

        $sponsor->findOrMakeProfile($actor)->updateRecords([
            'given_name' => 'Eva',
            'family_name' => 'Post',
            'street' => 'Markt',
        ]);

        $incomplete = $this->makePassForActor($sponsor, $actor, $actor, $fund);
        $ownVoucher = $this->makeTestVoucher($fund, $actor);
        $inactive = $this->makePassForActor($sponsor, $actor, $actor, $fund);
        $inactive->update(['state' => VoucherPass::STATE_DEACTIVATED]);

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $sponsor->findOrMakeProfile($owner)->updateRecords([...self::HOLDER, ...self::REGISTERED]);
        $shared = $this->makePassForActor($sponsor, $owner, $actor, $fund);
        $sharedVoucher = $this->makeTestVoucher($fund, $owner);

        $this->browse(function (Browser $browser) use (
            $implementation,
            $sponsor,
            $actor,
            $product,
            $incomplete,
            $inactive,
            $ownVoucher,
            $shared,
            $sharedVoucher,
        ) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $this->openReservationModal($browser);
            $browser->waitFor('@reservationStepPass')->assertMissing("@reservationPass$inactive->id");

            $this->selectReservationPass($browser, $incomplete);

            $browser
                ->click("@reservationVoucher$ownVoucher->id")
                ->waitFor('@reservationProfileIncomplete')
                ->assertSeeIn('@reservationProfileIncomplete', $sponsor->name)
                ->assertMissing('@modalProductReserve @btnSubmit')
                ->click('@modalProductReserve @btnBack')
                ->waitFor("@reservationSelectedPass$incomplete->id")
                ->click('@reservationChangePass');

            $this->selectReservationPass($browser, $shared);
            $browser->assertMissing("@reservationVoucher$ownVoucher->id");
            $this->selectReservationVoucher($browser, $sharedVoucher);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->assertInputValue('@productReserveFormFirstName', 'Ada')
                ->assertInputValue('@productReserveFormLastName', 'van Dijk');

            $this->continueReservationTo($browser, 'Address');

            $browser
                ->assertSeeIn('@reservationAddressPreview_registered', 'Parkstraat 12 A')
                ->click('@modalProductReserve @closeModalButton')
                ->waitUntilMissing('@modalProductReserve');

            $this->logout($browser);
        });

        $this->assertFalse($product->product_reservations()->withTrashed()->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testMixedReservationKeepsOnlyTheCurrentSelectionDraft(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothPassesPrimary,
            WebshopWalletMode::BothVouchersPrimary,
            PassReservationProfileMode::Prefill,
        );

        $product->update(['reservation_phone' => Product::RESERVATION_FIELD_OPTIONAL]);
        $sponsor->findOrMakeProfile($actor)->updateRecords(self::HOLDER);
        $first = $this->makePassForActor($sponsor, $actor, $actor, $fund);
        $second = $this->makePassForActor($sponsor, $actor, $actor, $fund);
        $covered = $this->makeTestVoucher($fund, $actor);
        $uncovered = $this->makeUncoveredVoucher($implementation, $product, $actor);

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $shared = $this->makePassForActor($sponsor, $owner, $actor, $fund);
        $sharedVoucher = $this->makeTestVoucher($fund, $owner);

        $this->browse(function (Browser $browser) use (
            $implementation,
            $actor,
            $product,
            $first,
            $second,
            $covered,
            $uncovered,
            $shared,
            $sharedVoucher,
        ) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $this->openReservationModal($browser);

            $browser
                ->waitFor('@reservationStepVoucher')
                ->assertAttribute('@reserveViaVoucher', 'aria-pressed', 'true')
                ->assertAttribute('@reserveViaPass', 'aria-pressed', 'false')
                ->assertVisible("@reservationVoucher$covered->id")
                ->assertVisible("@reservationVoucher$uncovered->id")
                ->assertMissing("@reservationVoucher$sharedVoucher->id");

            $this->selectReservationVoucher($browser, $uncovered);
            $this->continueReservationTo($browser, 'Details');
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->returnToVoucherPicker($browser);
            $this->selectReservationVoucher($browser, $uncovered);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->assertInputValue('@productReserveFormFirstName', 'Anne')
                ->assertInputValue('@productReserveFormLastName', 'Jansen');

            $this->returnToVoucherPicker($browser);
            $this->selectReservationVoucher($browser, $covered);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->assertInputValue('@productReserveFormFirstName', '')
                ->assertInputValue('@productReserveFormLastName', '')
                ->type('@productReserveFormPhone', '0611111111');

            $this->returnToVoucherPicker($browser);

            $browser
                ->keys('@reserveViaPass', '{enter}')
                ->waitFor('@reservationStepPass')
                ->assertAttribute('@reserveViaPass', 'aria-pressed', 'true')
                ->assertVisible("@reservationPassGroup_owned @reservationPass$first->id")
                ->assertVisible("@reservationPassGroup_owned @reservationPass$second->id")
                ->assertVisible("@reservationPassGroup_shared @reservationPass$shared->id");

            $this->selectReservationPass($browser, $shared);

            $browser
                ->assertVisible("@reservationVoucher$sharedVoucher->id")
                ->assertMissing("@reservationVoucher$covered->id")
                ->click('@reservationChangePass');

            $this->selectReservationPass($browser, $first);

            $browser
                ->assertMissing("@reservationVoucher$uncovered->id")
                ->assertMissing("@reservationVoucher$sharedVoucher->id");

            $this->selectReservationVoucher($browser, $covered);
            $this->continueReservationTo($browser, 'Details');
            $browser->assertInputValue('@productReserveFormPhone', '')->type('@productReserveFormPhone', '0622222222');
            $this->returnToVoucherPicker($browser);
            $browser->click('@reservationChangePass');

            $this->selectReservationPass($browser, $second);
            $this->selectReservationVoucher($browser, $covered);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->assertInputValue('@productReserveFormPhone', '')
                ->assertInputValue('@productReserveFormFirstName', 'Ada');

            $this->continueReservationTo($browser, 'Confirm');
            $this->bookWithPass($browser, $product, $actor, $covered, $second);
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedPassPrefillKeepsEditsOffTheRequesterProfile(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothVouchersPrimary,
            WebshopWalletMode::BothPassesPrimary,
            PassReservationProfileMode::Prefill,
        );

        $product->update([
            'reservation_birth_date' => Product::RESERVATION_FIELD_REQUIRED,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        $field = $this->makeReservationFileField(
            $product->organization,
            'Proof',
            ReservationField::FILLABLE_BY_REQUESTER,
            true,
        );

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $sponsor->findOrMakeProfile($owner)->updateRecords([...self::HOLDER, ...self::REGISTERED]);

        $sponsor->findOrMakeProfile($actor)->updateRecords([
            'given_name' => 'Jan',
            'family_name' => 'Visser',
            ...self::REGISTERED,
            'street' => 'Markt',
        ]);

        $ownerRecords = $this->profileRecords($sponsor, $owner);
        $actorRecords = $this->profileRecords($sponsor, $actor);
        $pass = $this->makePassForActor($sponsor, $owner, $actor, $fund);
        $voucher = $this->makeTestVoucher($fund, $owner);
        $this->makeTestVoucher($fund, $actor);

        $this->browse(function (Browser $browser) use ($implementation, $actor, $product, $pass, $voucher, $field) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $this->openReservationModal($browser);

            $browser
                ->waitFor('@reservationStepPass')
                ->assertAttribute('@reserveViaPass', 'aria-pressed', 'true')
                ->assertAttribute('@reserveViaVoucher', 'aria-pressed', 'false');

            $this->selectReservationPass($browser, $pass);
            $this->selectReservationVoucher($browser, $voucher);
            $this->continueReservationTo($browser, 'Details');

            $date = '@productReserveFormBirthDate input';

            $browser
                ->assertEnabled('@productReserveFormFirstName')
                ->assertInputValue('@productReserveFormFirstName', 'Ada')
                ->assertEnabled('@productReserveFormLastName')
                ->assertInputValue('@productReserveFormLastName', 'van Dijk')
                ->assertEnabled($date)
                ->assertInputValue($date, '12-05-1990');

            $this->fillReservationNames($browser, 'Anne', 'Jansen');

            $browser
                ->click($date)
                ->keys($date, [PHP_OS_FAMILY === 'Darwin' ? '{command}' : '{control}', 'a'])
                ->keys($date, '10-01-1980', '{tab}')
                ->assertInputValue($date, '10-01-1980');

            $this->attachReservationFile($browser, $field->id, $this->pdfFixturePath());

            $this->continueReservationTo($browser, 'Address');

            $browser
                ->waitFor('@productReserveAddressForm')
                ->assertMissing('@productReserveAddressPreviewText')
                ->assertMissing('@productReserveAddressActions')
                ->assertMissing('@reservationSaveAddress')
                ->assertInputValue('@productReserveFormStreet', '')
                ->assertInputValue('@productReserveFormPostalCode', '');

            $this->fillReservationAddress($browser, [
                'street' => 'Testlaan',
                'house_number' => '8',
                'house_number_addition' => 'A',
                'postal_code' => '1234AB',
                'city' => 'Kraigmouth',
            ]);

            $this->continueReservationTo($browser, 'Confirm');

            $this->assertReservationSummary($browser, [
                'first_name' => 'Anne',
                'last_name' => 'Jansen',
                'birth_date' => '10-01-1980',
                'address' => 'Testlaan 8 A, 1234AB, Kraigmouth',
                "customField$field->id" => 'one-page.pdf',
            ]);

            $reservation = $this->bookWithPass($browser, $product, $actor, $voucher, $pass);
            $this->assertSame('Anne', $reservation->first_name);
            $this->assertSame('Jansen', $reservation->last_name);
            $this->assertSame('1980-01-10', $reservation->birth_date->toDateString());
            $this->assertSame('Testlaan 8, A, 1234AB, Kraigmouth', $reservation->address);

            $answer = $reservation->custom_fields()->where('reservation_field_id', $field->id)->sole();
            $this->assertSame($actor->address, $answer->files()->sole()->identity_address);
            $this->logout($browser);
        });

        $this->assertSame($ownerRecords, $this->profileRecords($sponsor, $owner));
        $this->assertSame($actorRecords, $this->profileRecords($sponsor, $actor));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRevokedSharingReturnsToTheRemainingVoucher(): void
    {
        [$implementation, $sponsor, $actor, $fund, $product] = $this->makePassReservationContext(
            WebshopWalletMode::BothPassesPrimary,
            WebshopWalletMode::BothPassesPrimary,
            PassReservationProfileMode::Prefill,
        );

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $sponsor->findOrMakeProfile($owner)->updateRecords(self::HOLDER);
        $pass = $this->makePassForActor($sponsor, $owner, $actor, $fund);
        $shared = $this->makeTestVoucher($fund, $owner);

        $this->browse(function (Browser $browser) use (
            $implementation,
            $actor,
            $fund,
            $product,
            $pass,
            $shared,
            $owner,
        ) {
            $this->visitProductAsActor($browser, $implementation, $product, $actor);
            $row = "@listFundsRow$fund->id";

            $browser
                ->waitFor("$row @fundActionsReady")
                ->assertVisible("$row @fundRequest")
                ->assertMissing("$row @walletButton");

            $this->openReservationModal($browser);
            $browser->waitFor('@reservationStepPass')->assertMissing('@reservationTabs');

            $this->selectReservationPass($browser, $pass);
            $this->selectReservationVoucher($browser, $shared);
            $this->continueReservationTo($browser, 'Details');

            $pass->update(['target_identity_id' => $owner->id]);
            $browser->click('@modalProductReserve @btnSubmit');
            $this->assertAndCloseDangerNotification($browser);

            $browser
                ->waitUntilMissing('@modalProductReserve')
                ->waitFor('@showApplicableFunds')
                ->assertMissing('@reserveProduct');

            $pass->update(['target_identity_id' => $actor->id]);
            $direct = $this->makeTestVoucher($fund, $actor);
            $browser->refresh();
            $this->openReservationModal($browser);
            $browser->waitFor('@reservationStepPass')->assertVisible('@reserveViaVoucher');

            $this->selectReservationPass($browser, $pass);
            $this->selectReservationVoucher($browser, $shared);
            $this->continueReservationTo($browser, 'Details');
            $browser->assertInputValue('@productReserveFormFirstName', 'Ada');

            $pass->update(['target_identity_id' => $owner->id]);
            $browser->click('@modalProductReserve @btnSubmit');
            $this->assertAndCloseDangerNotification($browser);

            $browser
                ->waitFor('@reservationStepVoucher')
                ->assertMissing('@reservationTabs')
                ->assertMissing("@reservationSelectedPass$pass->id")
                ->assertMissing("@reservationVoucher$shared->id");

            $this->selectReservationVoucher($browser, $direct);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->assertInputValue('@productReserveFormFirstName', '')
                ->assertInputValue('@productReserveFormLastName', '')
                ->click('@modalProductReserve @closeModalButton')
                ->waitUntilMissing('@modalProductReserve');

            $this->logout($browser);
        });

        $this->assertFalse($product->product_reservations()->withTrashed()->exists());
    }

    /**
     * @param WebshopWalletMode $wallet
     * @param WebshopWalletMode $reservations
     * @param PassReservationProfileMode $profile
     * @throws Throwable
     * @return array{Implementation, Organization, Identity, Fund, Product}
     */
    private function makePassReservationContext(
        WebshopWalletMode $wallet,
        WebshopWalletMode $reservations,
        PassReservationProfileMode $profile,
    ): array {
        $implementation = Implementation::byKey('nijmegen');
        $sponsor = $implementation->organization;

        $settings = $implementation->only([
            'webshop_wallet_mode', 'webshop_reservation_mode', 'pass_reservation_profile_mode',
        ]);

        $permissions = $sponsor->only([
            'allow_profiles', 'allow_voucher_passes',
        ]);

        $this->beforeApplicationDestroyed(function () use ($implementation, $settings, $sponsor, $permissions) {
            $implementation->forceFill($settings)->save();
            $sponsor->forceFill($permissions)->save();
        });

        $implementation->forceFill([
            'webshop_wallet_mode' => $wallet,
            'webshop_reservation_mode' => $reservations,
            'pass_reservation_profile_mode' => $profile,
        ])->save();

        $sponsor->forceFill(['allow_profiles' => true, 'allow_voucher_passes' => true])->save();

        $actor = $this->makeIdentity($this->makeUniqueEmail());
        $fund = $this->makeReservationFund($implementation);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'reservation_user_note' => Product::RESERVATION_FIELD_NO,
        ]);

        $product = $this->createProductForReservation($provider, [$fund]);

        $product->update([
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
            'reservation_fields_enabled' => true,
            'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
            'reservation_birth_date' => Product::RESERVATION_FIELD_NO,
            'reservation_address' => Product::RESERVATION_FIELD_NO,
        ]);

        return [$implementation, $sponsor, $actor, $fund, $product];
    }

    /**
     * @param Implementation $implementation
     * @throws Throwable
     * @return Fund
     */
    private function makeReservationFund(Implementation $implementation): Fund
    {
        $sponsor = $implementation->organization;
        $fund = $this->makeTestFund($sponsor, implementation: $implementation);
        $this->beforeApplicationDestroyed(fn () => $fund->archive($sponsor->employees[0]));

        return $fund;
    }

    /**
     * @param Implementation $implementation
     * @param Product $product
     * @param Identity $actor
     * @throws Throwable
     * @return Voucher
     */
    private function makeUncoveredVoucher(Implementation $implementation, Product $product, Identity $actor): Voucher
    {
        $fund = $this->makeReservationFund($implementation);
        $this->addProductToFund($fund, $product, false);

        return $this->makeTestVoucher($fund, $actor);
    }

    /**
     * @param Organization $sponsor
     * @param Identity $holder
     * @param Identity $actor
     * @param Fund $fund
     * @throws Throwable
     * @return VoucherPass
     */
    private function makePassForActor(Organization $sponsor, Identity $holder, Identity $actor, Fund $fund): VoucherPass
    {
        $pass = $this->makeTestVoucherPass($sponsor, $holder, $actor);
        $pass->explicit_funds()->attach($fund);

        return $pass;
    }

    /**
     * @param Browser $browser
     * @param Implementation $implementation
     * @param Product $product
     * @param Identity $actor
     * @throws Throwable
     * @return void
     */
    private function visitProductAsActor(
        Browser $browser,
        Implementation $implementation,
        Product $product,
        Identity $actor,
    ): void {
        $browser->visit($implementation->urlWebshop());
        $this->loginIdentity($browser, $actor);
        $this->assertIdentityAuthenticatedOnWebshop($browser, $actor);
        $this->visitReservationProduct($browser, $implementation, $product);
    }

    /**
     * @param Browser $browser
     * @throws Throwable
     * @return void
     */
    private function assertLockedHolder(Browser $browser): void
    {
        $browser
            ->assertDisabled('@productReserveFormFirstName')
            ->assertInputValue('@productReserveFormFirstName', 'Ada')
            ->assertDisabled('@productReserveFormLastName')
            ->assertInputValue('@productReserveFormLastName', 'van Dijk')
            ->assertDisabled('@productReserveFormBirthDate input')
            ->assertInputValue('@productReserveFormBirthDate input', '12-05-1990');
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Identity $actor
     * @param Voucher $voucher
     * @param VoucherPass $pass
     * @throws Throwable
     * @return ProductReservation
     */
    private function bookWithPass(
        Browser $browser,
        Product $product,
        Identity $actor,
        Voucher $voucher,
        VoucherPass $pass,
    ): ProductReservation {
        $reservation = $this->submitReservation($browser, $product, $voucher);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame($pass->id, $reservation->voucher_pass_id);
        $this->assertSame($actor->id, $reservation->created_by_identity_id);
        $this->assertSame($pass->owner_identity_id, $reservation->product_voucher->identity_id);
        $this->assertSame(ProductReservation::STATE_PENDING, $reservation->state);
        $this->openBookedReservation($browser, $reservation);

        return $reservation;
    }

    /**
     * @param Organization $sponsor
     * @param Identity $identity
     * @throws Throwable
     * @return array
     */
    private function profileRecords(Organization $sponsor, Identity $identity): array
    {
        $profile = $sponsor->profiles()->where('identity_id', $identity->id)->sole();

        return $profile->profile_records()->pluck('value', 'id')->all();
    }

    /**
     * @param Browser $browser
     * @throws Throwable
     * @return void
     */
    private function returnToVoucherPicker(Browser $browser): void
    {
        $browser
            ->click('@modalProductReserve @btnBack')
            ->waitFor('@reservationStepSelection')
            ->click('@modalProductReserve @btnBack')
            ->waitFor('@reservationStepVoucher');
    }
}
