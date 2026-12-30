<?php

namespace Tests\Browser;

use App\Mail\ProductReservations\ProductReservationAcceptedMail;
use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Profile;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Scopes\Builders\FundProviderQuery;
use App\Services\FileService\Models\File;
use App\Services\MailDatabaseLoggerService\Traits\AssertsSentEmails;
use Closure;
use Facebook\WebDriver\Exception\ElementClickInterceptedException;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeOutException;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasProductReservationActions;
use Tests\Browser\Traits\NavigatesFrontendDashboard;
use Tests\Browser\Traits\NavigatesFrontendWebshop;
use Tests\Browser\Traits\RollbackModelsTrait;
use Tests\DuskTestCase;
use Tests\Traits\MakesProductReservationPdfFiles;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFundProviders;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestIdentities;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesTestProducts;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\UsesLocalPoppler;
use Throwable;

class ProductReservationTest extends DuskTestCase
{
    use WithFaker;
    use MakesTestFunds;
    use MakesTestVouchers;
    use AssertsSentEmails;
    use MakesTestProducts;
    use HasFrontendActions;
    use HasProductReservationActions;
    use NavigatesFrontendWebshop;
    use MakesTestIdentities;
    use RollbackModelsTrait;
    use MakesTestOrganizations;
    use MakesTestFundProviders;
    use MakesProductReservationPdfFiles;
    use MakesProductReservations;
    use NavigatesFrontendDashboard;
    use UsesLocalPoppler;

    /**
     * @throws Throwable
     * @return void
     */
    public function testDirectVoucherReservationFromVoucherPage(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $this->goToIdentityVouchers($browser);
            $this->goToVoucherPage($browser, $voucher);
            $this->openProductFromAvailableVoucherProductsBlock($browser, $voucher->fund, $product);

            $browser->assertSeeIn('@productName', $product->name);
            $this->openReservationModal($browser);

            $browser->waitFor('@reservationStepVoucher')->assertMissing('@reservationTabs');
            $this->selectReservationVoucher($browser, $voucher);
            $this->continueReservationTo($browser, 'Details');

            $browser
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor('@first_nameError1')
                ->waitFor('@last_nameError1');

            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Notes');
            $browser->type('@productReserveFormNote', 'Please confirm');
            $this->continueReservationTo($browser, 'Confirm');

            $price = currency_format_locale($product->price);
            $this->assertReservationPrices($browser, '@reservationSelection', ['price' => $price, 'covered' => $price]);

            $this->assertReservationSummary($browser, [
                'first_name' => 'Anne',
                'last_name' => 'Jansen',
                'user_note' => 'Please confirm',
            ]);

            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $this->assertSame('Anne', $reservation->first_name);
            $this->assertSame('Jansen', $reservation->last_name);
            $this->assertSame('Please confirm', $reservation->user_note);
            $this->cancelReservation($browser, $reservation);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationEmailSetupCanBeSkipped(): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $fund = $this->makeTestFund($implementation->organization, fundConfigsData: ['email_required' => false]);

        try {
            $provider = $this->makeTestProviderOrganization($this->makeIdentity());
            $product = $this->makeTestProductForReservation($provider);
            $identity = $this->makeIdentity();
            $voucher = $this->makeTestVoucher($fund, $identity);
            $this->makeTestFundProvider($provider, $fund);

            $this->browse(function (Browser $browser) use ($implementation, $identity, $product, $voucher) {
                $browser->visit($implementation->urlWebshop());
                $this->loginIdentity($browser, $identity);
                $this->assertIdentityAuthenticatedOnWebshop($browser, $identity);
                $this->visitReservationProduct($browser, $implementation, $product);
                $this->openReservationModal($browser);

                $browser
                    ->waitFor('@reservationStepEmail')
                    ->click('@reserveAddEmail')
                    ->waitUntilMissing('@modalProductReserve')
                    ->waitFor('@btnIdentityNewEmail');

                $this->assertStringContainsString('/identity-emails', $browser->driver->getCurrentURL());
                $this->visitReservationProduct($browser, $implementation, $product);
                $this->openReservationModal($browser);

                $browser
                    ->waitFor('@reservationStepEmail')
                    ->click('@reserveSkipEmailStep')
                    ->waitFor('@reservationStepVoucher')
                    ->assertMissing('@reservationTabs')
                    ->assertVisible("@reservationVoucher$voucher->id")
                    ->keys('@closeModalButton', '{escape}')
                    ->waitUntilMissing('@modalProductReserve')
                    ->assertFocused('@reserveProduct')
                    ->assertAttribute('@reserveProduct', 'aria-haspopup', 'dialog');

                $this->logout($browser);
            });
        } finally {
            $fund->archive($fund->organization->employees[0]);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationValidatesAndStoresProviderCustomFields(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
            ]);

            $fields = [];

            $values = [
                ReservationField::TYPE_TEXT => 'some text',
                ReservationField::TYPE_NUMBER => '100',
                ReservationField::TYPE_BOOLEAN => 'Ja',
            ];

            foreach ($values as $type => $value) {
                $required = $this->makeRequesterField($product->organization, $type, true);
                $optional = $this->makeRequesterField($product->organization, $type, false);

                $fields[] = [$required, $value];
                $fields[] = [$optional, null];
            }

            $this->assertReservationCustomFields($browser, $product, $voucher, $fields, []);

            $product->update(['reservation_fields_enabled' => false]);
            $this->assertReservationCustomFields($browser, $product, $voucher, [], array_column($fields, 0));
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationPdfCustomFieldCanBeUploadedPreviewedAndSubmitted(): void
    {
        $this->skipIfLocalPopplerUnavailable();

        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $provider = $product->organization;
            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_NO]);

            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
                'reservation_note' => Product::RESERVATION_FIELD_NO,
            ]);

            $field = $this->makeReservationFileField(
                $provider,
                'requester pdf reservation field',
                ReservationField::FILLABLE_BY_REQUESTER,
                true,
            );

            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');

            $browser
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor("@customField{$field->id}Error1")
                ->assertSeeIn("@customField$field->id", $field->label)
                ->assertSeeIn("@customField$field->id", $field->description);

            $this->attachReservationFile($browser, $field->id, $this->pdfFixturePath());
            $browser->click("@customField$field->id @filePreviewButton");
            $this->assertFilePdfPreviewModal($browser);

            $this->continueReservationTo($browser, 'Confirm');

            $this->assertReservationSummary($browser, [
                'first_name' => 'Anne',
                "customField$field->id" => 'one-page.pdf',
            ]);

            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $answer = $reservation->custom_fields()->where('reservation_field_id', $field->id)->sole();
            $this->assertSame(1, $answer->files()->count());
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderCanPreviewProductReservationPdfCustomFieldFromDashboard(): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $fund = null;

        try {
            $context = $this->makeDashboardPdfReservationContext($implementation, 'dashboard-preview.pdf');
            $fund = $context['fund'];

            $this->browse(function (Browser $browser) use ($implementation, $context) {
                $this->openProviderReservationDashboardPage($browser, $implementation, $context['reservation']);

                $browser
                    ->waitForText($context['field']->label)
                    ->waitForText($context['file']->original_name)
                    ->click('@filePreviewButton');

                $this->assertFilePdfPreviewModal($browser);
                $this->logout($browser);
            });
        } finally {
            $fund?->archive($fund->organization->employees[0]);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderCanDownloadProductReservationPdfArchiveFromDashboard(): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $fund = null;

        try {
            $context = $this->makeDashboardPdfReservationContext($implementation, 'dashboard-archive.pdf');
            $fund = $context['fund'];

            $this->browse(function (Browser $browser) use ($implementation, $context) {
                $this->openProviderReservationDashboardPage($browser, $implementation, $context['reservation']);

                $browser
                    ->waitForText($context['field']->label)
                    ->waitForText($context['file']->original_name)
                    ->click('@fileDownloadButton')
                    ->waitFor('@modalDangerZone')
                    ->click('@dangerZoneConfirmation')
                    ->click('@btnDangerZoneSubmit');

                $this->assertZipWasDownloaded();
                $this->logout($browser);
            });
        } finally {
            $fund?->archive($fund->organization->employees[0]);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationUsesProductOrProviderCustomFields(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $global = $this->makeRequesterField($product->organization, ReservationField::TYPE_TEXT, true);
            $local = $this->makeRequesterField($product, ReservationField::TYPE_TEXT, true);

            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_YES,
            ]);

            $this->assertReservationCustomFields($browser, $product, $voucher, [[$local, 'Local']], [$global]);

            $product->update(['reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL]);
            $this->assertReservationCustomFields($browser, $product, $voucher, [[$global, 'Global']], [$local]);

            $product->update(['reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_NO]);
            $this->assertReservationCustomFields($browser, $product, $voucher, [], [$global, $local]);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationPhoneFieldRespectsProductAndProviderSettings(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $this->assertPersonalFieldSettings($browser, $product, $voucher, 'phone', '1234545678');
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationBirthDateRespectsProductAndProviderSettings(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $this->assertPersonalFieldSettings($browser, $product, $voucher, 'birth_date', '10-01-1980');
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationSupportsOptionalRequiredAndDisabledNotes(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $provider = $product->organization;
            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_OPTIONAL]);
            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Notes');
            $this->continueReservationTo($browser, 'Confirm');
            $this->assertReservationSummary($browser, ['user_note' => null]);
            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $this->assertNull($reservation->user_note);
            $this->cancelReservation($browser, $reservation);

            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_NO]);
            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Confirm');
            $this->assertReservationSummary($browser, ['user_note' => null]);
            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $this->assertNull($reservation->user_note);
            $this->cancelReservation($browser, $reservation);

            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_REQUIRED]);
            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Notes');

            $browser
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor('@userNoteError1')
                ->type('@productReserveFormNote', 'Afhalen op maandag');

            $this->continueReservationTo($browser, 'Confirm');
            $this->assertReservationSummary($browser, ['first_name' => 'Anne', 'user_note' => 'Afhalen op maandag']);
            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $this->assertSame('Afhalen op maandag', $reservation->user_note);
            $this->cancelReservation($browser, $reservation);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testChangedNoteRequirementReloadsReservationForm(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $provider = $product->organization;
            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_NO]);

            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');

            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_REQUIRED]);
            $product->update(['name' => 'Updated offer ' . $product->id]);

            $browser->click('@modalProductReserve @btnSubmit');
            $this->assertAndCloseDangerNotification($browser);
            $browser->waitUntilMissing('@modalProductReserve')->waitForTextIn('@productName', $product->name);
            $this->assertFalse($product->product_reservations()->exists());

            $this->openReservationModal($browser);
            $this->selectReservationVoucher($browser, $voucher);
            $this->continueReservationTo($browser, 'Details');
            $browser->assertInputValue('@productReserveFormFirstName', '');

            $this->fillReservationNames($browser, 'Piet', 'Visser');
            $this->continueReservationTo($browser, 'Notes');

            $browser
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor('@userNoteError1')
                ->assertVisible('@reservationStepNotes')
                ->assertMissing('@dangerNotification')
                ->type('@productReserveFormNote', 'Afhalen op dinsdag');

            $this->continueReservationTo($browser, 'Confirm');

            $this->assertReservationSummary($browser, [
                'first_name' => 'Piet',
                'last_name' => 'Visser',
                'user_note' => 'Afhalen op dinsdag',
            ]);

            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $this->assertSame('Afhalen op dinsdag', $reservation->user_note);
            $this->cancelReservation($browser, $reservation);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationCanSaveUpdateAndSkipProfileAddress(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $address = $this->reservationAddress();
            $profile = $voucher->fund->organization->findOrMakeProfile($voucher->identity);

            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_address' => Product::RESERVATION_FIELD_OPTIONAL,
            ]);

            $this->startAddressStep($browser, $product, $voucher);
            $browser->waitFor('@reservationSaveAddress')->assertMissing('@modalProductReserve @btnSubmit');
            $browser->click('@modalProductReserve @btnSkip')->waitFor('@reservationStepNotes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, null);

            $product->update(['reservation_address' => Product::RESERVATION_FIELD_REQUIRED]);
            $this->startAddressStep($browser, $product, $voucher);
            $browser->waitFor('@reservationSaveAddress')->assertMissing('@modalProductReserve @btnSkip');
            $this->fillReservationAddress($browser, [...$address, 'postal_code' => '---']);

            $browser
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor('@postalCodeError1')
                ->click('@productReserveAddressFormClear')
                ->assertInputValue('@productReserveFormStreet', '')
                ->assertDisabled('@productReserveAddressFormClear');

            $this->fillReservationAddress($browser, [...$address, 'postal_code' => '1234 ab']);
            $browser->click('@reservationSaveAddress');
            $this->continueReservationTo($browser, 'Notes');
            $this->assertProfileAddress($profile, $address);
            $this->confirmAddressAndCancel($browser, $product, $voucher, $address);

            $this->startAddressStep($browser, $product, $voucher);

            $browser
                ->waitForTextIn('@productReserveAddressPreviewText', 'Kraigmouth, Testlaan, 8, A, 1234AB')
                ->click('@productReserveAddressPreviewEdit')
                ->waitFor('@reservationCancelAddressEdit')
                ->type('@productReserveFormStreet', 'Andere straat')
                ->click('@reservationCancelAddressEdit')
                ->waitUntilMissing('@productReserveAddressForm')
                ->assertSeeIn('@productReserveAddressPreviewText', 'Testlaan');

            $this->continueReservationTo($browser, 'Notes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, $address);

            $updated = [...$address, 'street' => 'Sesame'];
            $this->startAddressStep($browser, $product, $voucher);

            $browser
                ->waitFor('@productReserveAddressPreviewEdit')
                ->click('@productReserveAddressPreviewEdit')
                ->waitFor('@reservationSaveAddress')
                ->type('@productReserveFormStreet', $updated['street'])
                ->click('@reservationSaveAddress');

            $this->continueReservationTo($browser, 'Notes');
            $this->assertProfileAddress($profile, $updated);
            $this->confirmAddressAndCancel($browser, $product, $voucher, $updated);

            $product->update(['reservation_address' => Product::RESERVATION_FIELD_OPTIONAL]);
            $this->startAddressStep($browser, $product, $voucher);

            $browser
                ->waitForTextIn('@productReserveAddressPreviewText', $updated['street'])
                ->assertVisible('@modalProductReserve @btnSubmit')
                ->click('@modalProductReserve @btnSkip')
                ->waitFor('@reservationStepNotes');

            $this->confirmAddressAndCancel($browser, $product, $voucher, null);
            $this->assertProfileAddress($profile, $updated);
        }, allowProfiles: true);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationAddressCombinedWithUserNoteField(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $provider = $product->organization;
            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_NO]);

            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_address' => Product::RESERVATION_FIELD_OPTIONAL,
            ]);

            $this->startAddressStep($browser, $product, $voucher);
            $browser->click('@modalProductReserve @btnSkip')->waitFor('@reservationStepConfirm');
            $this->assertReservationSummary($browser, ['address' => null, 'user_note' => null]);
            $this->cancelReservation($browser, $this->submitDirectReservation($browser, $product, $voucher));

            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_OPTIONAL]);
            $this->startAddressStep($browser, $product, $voucher);
            $this->fillReservationAddress($browser, $this->reservationAddress());
            $browser->assertVisible('@modalProductReserve @btnSkip');
            $this->continueReservationTo($browser, 'Notes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, $this->reservationAddress());

            $provider->update(['reservation_user_note' => Product::RESERVATION_FIELD_REQUIRED]);
            $product->update(['reservation_address' => Product::RESERVATION_FIELD_NO]);
            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Notes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, null);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationValidatesManualAddressWithoutProfile(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $address = $this->reservationAddress();

            $product->update([
                'reservation_fields_enabled' => true,
                'reservation_address' => Product::RESERVATION_FIELD_OPTIONAL,
            ]);

            $this->startAddressStep($browser, $product, $voucher);

            $browser
                ->waitFor('@productReserveAddressForm')
                ->assertMissing('@productReserveAddressActions')
                ->click('@modalProductReserve @btnSkip')
                ->waitFor('@reservationStepNotes');

            $this->confirmAddressAndCancel($browser, $product, $voucher, null);

            $this->startAddressStep($browser, $product, $voucher);

            $browser
                ->type('@productReserveFormStreet', $address['street'])
                ->waitFor('@modalProductReserve @btnSubmit')
                ->click('@modalProductReserve @btnSubmit')
                ->waitFor('@cityError1');

            $this->fillReservationAddress($browser, $address);
            $this->continueReservationTo($browser, 'Notes');
            $browser->click('@btnBack')->waitFor('@reservationStepAddress');
            $browser->assertInputValue('@productReserveFormStreet', $address['street']);

            $selectAll = [PHP_OS_FAMILY === 'Darwin' ? '{command}' : '{control}', 'a'];

            foreach (['Street', 'HouseNumber', 'HouseNumberAddition', 'PostalCode', 'City'] as $field) {
                $input = "@productReserveForm$field";
                $browser->keys($input, $selectAll)->keys($input, '{backspace}')->assertInputValue($input, '');
            }

            $browser
                ->waitUntilMissing('@modalProductReserve @btnSubmit')
                ->click('@modalProductReserve @btnSkip')
                ->waitFor('@reservationStepNotes');

            $this->confirmAddressAndCancel($browser, $product, $voucher, null);

            $product->update(['reservation_address' => Product::RESERVATION_FIELD_REQUIRED]);
            $this->startAddressStep($browser, $product, $voucher);
            $browser->assertMissing('@productReserveAddressActions')->assertMissing('@modalProductReserve @btnSkip');
            $this->fillReservationAddress($browser, $address);
            $this->continueReservationTo($browser, 'Notes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, $address);
        }, allowProfiles: false);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationDropsSavedAddressWhenAddressNotRequested(): void
    {
        $this->assertSavedAddressOmitted(Product::RESERVATION_FIELD_NO, Product::RESERVATION_FIELD_REQUIRED);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationDropsSavedAddressWhenAddressIsGlobalAndOrganizationDoesNotRequestIt(): void
    {
        $this->assertSavedAddressOmitted(Product::RESERVATION_FIELD_GLOBAL, Product::RESERVATION_FIELD_NO);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationState(): void
    {
        Cache::clear();

        $implementation = Implementation::general();
        $this->assertNotNull($implementation, 'Implementation not found.');

        $organization = Organization::where('name', 'Nijmegen')->first();

        $reservation = $this->makeBudgetReservationInDb($organization);
        $reservation = ProductReservation::find($reservation->id);

        $this->browse(function (Browser $browser) use ($implementation, $reservation) {
            $provider = $reservation->product->organization;
            $identity = $provider->identity;
            $this->assertNotNull($identity);

            $browser->visit($implementation->urlFrontend('provider'));

            // Authorize identity
            $this->loginIdentity($browser, $identity);
            $this->assertIdentityAuthenticatedOnProviderDashboard($browser, $identity);
            $this->selectDashboardOrganization($browser, $provider);

            $this->goToReservationsPage($browser);
            $this->checkReservationState($browser, $reservation);

            if ($reservation->isPending()) {
                $reservation->acceptProvider();
                $reservation = ProductReservation::find($reservation->id);

                $this->assertSame(ProductReservation::STATE_ACCEPTED, $reservation->state);

                $browser->refresh();
                $this->checkReservationState($browser, $reservation);
            }

            if ($reservation->isAccepted()) {
                $reservation->rejectOrCancelProvider();
                $reservation = ProductReservation::find($reservation->id);

                $this->assertSame(ProductReservation::STATE_CANCELED_BY_PROVIDER, $reservation->state);

                $browser->refresh();
                $this->checkReservationState($browser, $reservation);
            }

            // Logout
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAcceptanceEmailIncludesProviderNote(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $content = $this->reservationAcceptanceEmail($browser, $product, $voucher);
            $this->assertStringContainsString('global-note', $content);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAcceptanceEmailOmitsDisabledProviderNote(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $product->update(['reservation_note' => Product::RESERVATION_FIELD_NO]);

            $content = $this->reservationAcceptanceEmail($browser, $product, $voucher);
            $this->assertStringNotContainsString('global-note', $content);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAcceptanceEmailUsesProductNoteInsteadOfProviderNote(): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) {
            $product->update([
                'reservation_note' => Product::RESERVATION_FIELD_CUSTOM,
                'reservation_note_text' => 'custom-local-note',
            ]);

            $content = $this->reservationAcceptanceEmail($browser, $product, $voucher);
            $this->assertStringContainsString('custom-local-note', $content);
            $this->assertStringNotContainsString('global-note', $content);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderProductReservationUpdate(): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $organization = $implementation->organization;
        $fund = $this->makeTestFund($organization);

        $this->rollbackModels([], function () use ($fund, $implementation, $organization) {
            $this->makeProviderAndProducts($fund, 1);

            $voucher = $this->makeTestVoucher($fund, $organization->identity);
            $product = $this->findProductForReservation($voucher);

            $reservation = $this->makeReservation($voucher, $product);

            $this->browse(function (Browser $browser) use ($implementation, $reservation) {
                $provider = $reservation->product->organization;
                $identity = $provider->identity;

                $browser->visit($implementation->urlProviderDashboard());

                // Authorize identity
                $this->loginIdentity($browser, $identity);
                $this->assertIdentityAuthenticatedOnProviderDashboard($browser, $identity);
                $this->selectDashboardOrganization($browser, $provider);

                $this->goToReservationsPage($browser);

                $browser
                    ->waitFor("@tableReservationRow$reservation->id td:nth-child(2)")
                    ->click("@tableReservationRow$reservation->id td:nth-child(2)");

                $browser
                    ->waitFor('@editInvoiceNumberBtn')
                    ->click('@editInvoiceNumberBtn');

                $browser
                    ->waitFor('@modalReservationInvoiceNumberEdit')
                    ->waitFor('@invoiceNumberInput');

                // assert validation errors
                $this->typeSearchInput($browser, '@invoiceNumberInput', Str::random(50));
                $browser
                    ->click('@submitBtn')
                    ->waitFor('.form-error');

                $this->clearField($browser, '@invoiceNumberInput');

                // assert valid value saved
                $validInvoiceNumber = Str::random(30);

                $this->typeSearchInput($browser, '@invoiceNumberInput', $validInvoiceNumber);
                $browser
                    ->click('@submitBtn')
                    ->waitUntilMissing('@modalReservationInvoiceNumberEdit')
                    ->waitForTextIn('@reservationAdditionalDetails', $validInvoiceNumber);

                // Logout
                $this->logout($browser);
            });

        }, function () use ($fund) {
            $fund && $this->deleteFund($fund);
        });
    }

    /**
     * @param Fund $fund
     * @return void
     */
    protected function assertFundHasApprovedProviders(Fund $fund): void
    {
        // Authorize identity
        $funds = Fund::query()
            ->where('id', $fund->id)
            ->get()
            ->filter(fn (Fund $fund) => FundProviderQuery::whereApprovedForFundsFilter(
                FundProvider::query(),
                $fund->id,
            )->exists());

        // Assert at lease one fund exist
        $this->assertCount(1, $funds, 'Fund should have approved providers.');
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return ProductReservation
     */
    private function submitDirectReservation(Browser $browser, Product $product, Voucher $voucher): ProductReservation
    {
        $reservation = $this->submitReservation($browser, $product, $voucher);
        $this->assertNull($reservation->voucher_pass_id);
        $this->assertSame($voucher->identity_id, $reservation->created_by_identity_id);
        $this->assertSame(ProductReservation::STATE_PENDING, $reservation->state);
        $this->openBookedReservation($browser, $reservation);

        return $reservation;
    }

    /**
     * @param Organization|Product $owner
     * @param string $type
     * @param bool $required
     * @throws Throwable
     * @return ReservationField
     */
    private function makeRequesterField(Organization|Product $owner, string $type, bool $required): ReservationField
    {
        $label = class_basename($owner) . ' ' . $type . ($required ? ' required' : ' optional');

        return $owner->reservation_fields()->create([
            'organization_id' => $owner instanceof Product ? $owner->organization_id : $owner->id,
            'label' => $label,
            'description' => $required ? "Help for $label" : null,
            'type' => $type,
            'required' => $required,
            'fillable_by' => ReservationField::FILLABLE_BY_REQUESTER,
            'order' => $owner->reservation_fields()->count(),
        ]);
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @param array<array{ReservationField, string|null}> $fields
     * @param ReservationField[] $excluded
     * @throws Throwable
     * @return void
     */
    private function assertReservationCustomFields(
        Browser $browser,
        Product $product,
        Voucher $voucher,
        array $fields,
        array $excluded,
    ): void {
        $this->startVoucherReservation($browser, $product, $voucher);
        $this->fillReservationNames($browser, 'Anne', 'Jansen');

        $summary = [];

        foreach ($excluded as $field) {
            $browser->assertMissing("@customField$field->id");
            $summary["customField$field->id"] = null;
        }

        if ($fields) {
            $browser->click('@modalProductReserve @btnSubmit');
        }

        foreach ($fields as [$field, $value]) {
            $control = "@customField$field->id";
            $summary["customField$field->id"] = $value;
            $browser->assertSeeIn('@productReserveForm', $field->label)->assertVisible($control);

            if ($field->required) {
                $browser->waitFor($control . 'Error1');
            } else {
                $browser->assertMissing($control . 'Error1');
            }

            if ($field->description) {
                $browser
                    ->click($control . 'InfoBtn')
                    ->waitFor($control . 'InfoContent')
                    ->assertSeeIn($control . 'InfoContent', $field->description);
            } else {
                $browser->assertMissing($control . 'InfoBtn');
            }

            if ($value !== null) {
                $this->fillReservationCustomField($browser, $field, $value);
            }
        }

        $this->continueReservationTo($browser, 'Notes');
        $this->continueReservationTo($browser, 'Confirm');
        $this->assertReservationSummary($browser, ['first_name' => 'Anne', ...$summary]);

        $reservation = $this->submitDirectReservation($browser, $product, $voucher);
        $answers = $reservation->custom_fields->keyBy('reservation_field_id');

        foreach ($fields as [$field, $value]) {
            $this->assertSame($value, $answers->get($field->id)?->value);
        }

        foreach ($excluded as $field) {
            $this->assertNull($answers->get($field->id)?->value);

            if ($product->reservation_fields_enabled) {
                $this->assertFalse($answers->has($field->id));
            }
        }

        $this->cancelReservation($browser, $reservation);
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @param string $field
     * @param string $value
     * @throws Throwable
     * @return void
     */
    private function assertPersonalFieldSettings(
        Browser $browser,
        Product $product,
        Voucher $voucher,
        string $field,
        string $value,
    ): void {
        $setting = "reservation_$field";
        $birthDate = $field === 'birth_date';
        $input = $birthDate ? '@productReserveFormBirthDate input' : '@productReserveFormPhone';
        $error = $birthDate ? '@birthDateError1' : '@phoneError1';

        $optional = Product::RESERVATION_FIELD_OPTIONAL;
        $required = Product::RESERVATION_FIELD_REQUIRED;
        $global = Product::RESERVATION_FIELD_GLOBAL;

        $cases = [
            [$optional, $required, true, $optional],
            [$required, $optional, true, $required],
            [$global, $optional, true, $optional],
            [$global, $required, true, $required],
            [$required, $required, false, Product::RESERVATION_FIELD_NO],
        ];

        foreach ($cases as [$policy, $providerPolicy, $enabled, $expected]) {
            $product->organization->update([$setting => $providerPolicy]);
            $product->update([$setting => $policy, 'reservation_fields_enabled' => $enabled]);

            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');

            if ($expected === Product::RESERVATION_FIELD_NO) {
                $browser->assertMissing($input);
            } else {
                $browser->assertVisible($input);
            }

            if ($expected === $required) {
                $browser->click('@modalProductReserve @btnSubmit')->waitFor($error);
                $browser->type($input, $value)->keys($input, '{tab}');
            }

            $expectedValue = $expected === $required ? $value : null;
            $this->continueReservationTo($browser, 'Notes');
            $this->continueReservationTo($browser, 'Confirm');
            $this->assertReservationSummary($browser, ['first_name' => 'Anne', $field => $expectedValue]);

            $reservation = $this->submitDirectReservation($browser, $product, $voucher);
            $actual = $birthDate ? $reservation->birth_date?->format('d-m-Y') : $reservation->phone;
            $this->assertSame($expectedValue, $actual);
            $this->cancelReservation($browser, $reservation);
        }
    }

    /**
     * @param string $policy
     * @param string $providerPolicy
     * @throws Throwable
     * @return void
     */
    private function assertSavedAddressOmitted(string $policy, string $providerPolicy): void
    {
        $this->withReservationVoucher(function (Browser $browser, Product $product, Voucher $voucher) use (
            $policy,
            $providerPolicy,
        ) {
            $profile = $voucher->fund->organization->findOrMakeProfile($voucher->identity);
            $profile->updateRecords($this->reservationAddress());

            $product->organization->update(['reservation_address' => $providerPolicy]);
            $product->update(['reservation_fields_enabled' => true, 'reservation_address' => $policy]);

            $this->startVoucherReservation($browser, $product, $voucher);
            $this->fillReservationNames($browser, 'Anne', 'Jansen');
            $this->continueReservationTo($browser, 'Notes');
            $this->confirmAddressAndCancel($browser, $product, $voucher, null);
            $this->assertProfileAddress($profile, $this->reservationAddress());
        }, allowProfiles: true);
    }

    /**
     * @return array
     */
    private function reservationAddress(): array
    {
        return [
            'street' => 'Testlaan',
            'house_number' => '8',
            'house_number_addition' => 'A',
            'postal_code' => '1234AB',
            'city' => 'Kraigmouth',
        ];
    }

    /**
     * @param Profile $profile
     * @param array $expected
     * @throws Throwable
     * @return void
     */
    private function assertProfileAddress(Profile $profile, array $expected): void
    {
        $records = $profile->profile_records()->with('record_type')->get()->unique('record_type_id');

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $records->firstWhere('record_type.key', $key)?->value, $key);
        }
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return void
     */
    private function startAddressStep(Browser $browser, Product $product, Voucher $voucher): void
    {
        $this->startVoucherReservation($browser, $product, $voucher);
        $this->fillReservationNames($browser, 'Anne', 'Jansen');
        $this->continueReservationTo($browser, 'Address');
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @param array|null $address
     * @throws Throwable
     * @return void
     */
    private function confirmAddressAndCancel(
        Browser $browser,
        Product $product,
        Voucher $voucher,
        ?array $address,
    ): void {
        $browser->type('@productReserveFormNote', 'Afhalen op maandag');
        $this->continueReservationTo($browser, 'Confirm');

        $this->assertReservationSummary($browser, [
            'first_name' => 'Anne',
            'user_note' => 'Afhalen op maandag',
            'address' => $address ? $address['street'] . ' 8 A, 1234AB, Kraigmouth' : null,
        ]);

        $reservation = $this->submitDirectReservation($browser, $product, $voucher);
        $this->assertSame('Afhalen op maandag', $reservation->user_note);
        $this->assertSame($address['street'] ?? null, $reservation->street);
        $this->assertSame($address['house_number'] ?? null, $reservation->house_nr);
        $this->assertSame($address['house_number_addition'] ?? null, $reservation->house_nr_addition);
        $this->assertSame($address['city'] ?? null, $reservation->city);

        $emptyPostcode = $product->reservation_address === Product::RESERVATION_FIELD_OPTIONAL ? '' : null;
        $this->assertSame($address['postal_code'] ?? $emptyPostcode, $reservation->postal_code);

        if ($address === null) {
            $this->assertSame('', $reservation->address);
        }

        $this->cancelReservation($browser, $reservation);
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return string
     */
    private function reservationAcceptanceEmail(Browser $browser, Product $product, Voucher $voucher): string
    {
        $product->organization->update(['reservation_note' => true, 'reservation_note_text' => 'global-note']);

        $this->startVoucherReservation($browser, $product, $voucher);
        $this->fillReservationNames($browser, 'Anne', 'Jansen');
        $this->continueReservationTo($browser, 'Notes');
        $browser->type('@productReserveFormNote', 'Afhalen op maandag');
        $this->continueReservationTo($browser, 'Confirm');
        $this->assertReservationSummary($browser, ['first_name' => 'Anne', 'user_note' => 'Afhalen op maandag']);

        $reservation = $this->submitDirectReservation($browser, $product, $voucher);
        $startTime = Carbon::now();
        $reservation->acceptProvider();

        return $this->findEmailLog($voucher->identity, ProductReservationAcceptedMail::class, $startTime)->content;
    }

    /**
     * @param Browser $browser
     * @param ProductReservation $reservation
     * @throws TimeoutException
     * @return void
     */
    private function checkReservationState(Browser $browser, ProductReservation $reservation): void
    {
        $browser
            ->waitFor("@tableReservationRow$reservation->id")
            ->assertSeeIn("@tableReservationRow$reservation->id @reservationState", $reservation->state_locale);
    }

    /**
     * @param Closure(Browser, Product, Voucher): void $scenario
     * @param bool|null $allowProfiles
     * @throws Throwable
     * @return void
     */
    private function withReservationVoucher(Closure $scenario, ?bool $allowProfiles = null): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $sponsor = $implementation->organization;
        $fund = $this->makeTestFund($sponsor, implementation: $implementation);
        $models = $allowProfiles === null ? [] : [[$sponsor, $sponsor->only(['allow_profiles'])]];

        $this->rollbackModels($models, function () use ($implementation, $sponsor, $fund, $allowProfiles, $scenario) {
            if ($allowProfiles !== null) {
                $sponsor->forceFill(['allow_profiles' => $allowProfiles])->save();
            }

            $provider = $this->makeTestProviderOrganization($this->makeIdentity());
            $product = $this->makeTestProductForReservation($provider);
            $identity = $this->makeIdentity($this->makeUniqueEmail());
            $voucher = $this->makeTestVoucher($fund, $identity);
            $this->makeTestFundProvider($provider, $fund);
            $this->assertFundHasApprovedProviders($fund);

            $this->browse(function (Browser $browser) use ($implementation, $identity, $scenario, $product, $voucher) {
                $browser->visit($implementation->urlWebshop());
                $this->loginIdentity($browser, $identity);
                $this->assertIdentityAuthenticatedOnWebshop($browser, $identity);

                $scenario($browser, $product, $voucher);
                $this->logout($browser);
            });
        }, function () use ($fund, $sponsor) {
            $fund->archive($sponsor->employees[0]);
        });
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return void
     */
    private function startVoucherReservation(Browser $browser, Product $product, Voucher $voucher): void
    {
        $this->visitReservationProduct($browser, $voucher->fund->getImplementation(), $product);
        $this->openReservationModal($browser);
        $this->selectReservationVoucher($browser, $voucher);
        $this->continueReservationTo($browser, 'Details');
    }

    /**
     * @param Browser $browser
     * @param Fund $fund
     * @param Product $product
     * @throws TimeoutException
     * @return void
     */
    private function openProductFromAvailableVoucherProductsBlock(Browser $browser, Fund $fund, Product $product): void
    {
        $browser->waitFor("@listProductsRow$product->id")->press("@listProductsRow$product->id");
        $browser->waitFor("@listFundsRow$fund->id");
    }

    /**
     * @param Browser $browser
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    private function assertFilePdfPreviewModal(Browser $browser): void
    {
        $browser->waitFor('@modalFilePdfPreview');

        $browser->within('@modalFilePdfPreview', function (Browser $browser) {
            $browser->waitFor('@pdfPreviewPage');
        });

        $browser
            ->waitFor('@modalFilePdfPreviewClose')
            ->click('@modalFilePdfPreviewClose')
            ->waitUntilMissing('@modalFilePdfPreview');
    }

    /**
     * @param Implementation $implementation
     * @param string $fileName
     * @throws Throwable
     * @return array{
     *     field: ReservationField,
     *     file: File,
     *     fund: Fund,
     *     provider: Organization,
     *     reservation: ProductReservation,
     * }
     */
    private function makeDashboardPdfReservationContext(Implementation $implementation, string $fileName): array
    {
        $fund = $this->makeTestFund($implementation->organization);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail('provider_')));
        $product = $this->makeTestProductForReservation($provider);
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $identity);

        $this->makeTestFundProvider($provider, $fund);
        $this->assertFundHasApprovedProviders($fund);

        $product->forceFill([
            'reservation_fields_enabled' => true,
            'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
            'reservation_note' => Product::RESERVATION_FIELD_NO,
        ])->save();

        $field = $this->makeReservationFileField(
            $provider,
            'requester pdf dashboard field',
            ReservationField::FILLABLE_BY_REQUESTER,
        );

        $reservation = $voucher->reserveProduct(product: $product, extraData: [
            'first_name' => 'Pdf',
            'last_name' => 'Requester',
            'user_note' => '',
        ]);

        $pdf = $this->pdfFixtureContents();
        $this->assertIsString($pdf);

        $file = $this->makeProductReservationCustomFieldFile($identity, $fileName, $pdf);
        $this->attachPdfPreviewPages($file, ['dashboard-preview-page']);

        $fieldValue = $reservation->custom_fields()->where('reservation_field_id', $field->id)->firstOrFail();
        $fieldValue->appendFilesByUid($file->uid);

        return [
            'field' => $field,
            'file' => $file->refresh(),
            'fund' => $fund,
            'provider' => $provider,
            'reservation' => $reservation->refresh(),
        ];
    }

    /**
     * @param Browser $browser
     * @param Implementation $implementation
     * @param ProductReservation $reservation
     * @throws ElementClickInterceptedException
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @return void
     */
    private function openProviderReservationDashboardPage(
        Browser $browser,
        Implementation $implementation,
        ProductReservation $reservation,
    ): void {
        $provider = $reservation->product->organization;

        $browser->visit($implementation->urlProviderDashboard());

        $this->loginIdentity($browser, $provider->identity);
        $this->assertIdentityAuthenticatedOnProviderDashboard($browser, $provider->identity);
        $this->selectDashboardOrganization($browser, $provider);
        $this->goToReservationsPage($browser);

        $browser
            ->waitFor("@tableReservationRow$reservation->id td:nth-child(2)")
            ->click("@tableReservationRow$reservation->id td:nth-child(2)")
            ->waitForText($reservation->code);
    }

    /**
     * @return void
     */
    private function assertZipWasDownloaded(): void
    {
        if (Config::get('tests.dusk_github_action')) {
            return;
        }

        $path = $this->findDownloadedFile('zip', 5000);

        if (!$path || !Storage::exists($path)) {
            $this->fail('ZIP file was not downloaded.');
        }

        Storage::delete($path);
    }

    /**
     * @param string $extension
     * @param int $timeout
     * @return string|null
     */
    private function findDownloadedFile(string $extension, int $timeout = 2000): ?string
    {
        $timeout = (int) (round($timeout / 100) * 100);
        $deadline = microtime(true) + ($timeout / 1000);

        do {
            $file = collect(Storage::files('dusk-downloads'))
                ->filter(fn (string $file) => str_ends_with($file, ".$extension"))
                ->sortByDesc(fn (string $file) => Storage::lastModified($file))
                ->first();

            if ($file !== null) {
                return $file;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    /**
     * @param Browser $browser
     * @param ProductReservation $reservation
     * @throws TimeoutException
     * @return void
     */
    private function cancelReservation(Browser $browser, ProductReservation $reservation): void
    {
        $this->goToIdentityReservations($browser);
        $browser->waitFor('@reservationsTitle');
        $this->assertReservationElementExists($browser, $reservation);

        // cancel reservation
        $browser->within("@listReservationsRow$reservation->id", fn (Browser $el) => $el->press('@btnCancelReservation'));

        $browser->waitFor('@modalProductReserveCancel');
        $browser->within('@modalProductReserveCancel', fn (Browser $el) => $el->press('@btnSubmit'));

        $browser->waitUntilMissing("@listReservationsRow$reservation->id")->assertDontSee($reservation->code);

        $reservation->refresh();
        $this->assertTrue($reservation->isCanceledByClient(), 'Reservation not canceled.');
    }

    /**
     * @param Browser $browser
     * @param ProductReservation $reservation
     * @throws TimeoutException
     * @return void
     */
    private function assertReservationElementExists(
        Browser $browser,
        ProductReservation $reservation,
    ): void {
        $selector = "@listReservationsRow$reservation->id";
        $browser->waitFor($selector);

        $browser->within($selector, function (Browser $browser) use ($reservation) {
            $browser->assertVisible($reservation->isExpired() ? '@labelExpired' : [
                'pending' => '@labelPending',
                'accepted' => '@labelAccepted',
                'rejected' => '@labelRejected',
                'canceled' => '@labelCanceled',
                'canceled_by_client' => '@labelCanceled',
            ][$reservation->state]);

            $browser->assertSeeIn('@reservationProduct', $reservation->product->name);
            $browser->assertSeeIn('@reservationCode', $reservation->code);
        });
    }

    /**
     * @param Browser $browser
     * @param Voucher $voucher
     * @throws TimeoutException
     * @return void
     */
    private function goToVoucherPage(Browser $browser, Voucher $voucher): void
    {
        $browser->waitFor("@listVouchersRow$voucher->id");
        $browser->element("@listVouchersRow$voucher->id")->click();

        $browser->waitFor('@voucherTitle');
        $browser->assertSeeIn('@voucherTitle', $voucher->fund->name);
    }
}
