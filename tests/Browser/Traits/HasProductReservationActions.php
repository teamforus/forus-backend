<?php

namespace Tests\Browser\Traits;

use App\Models\Implementation;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use Laravel\Dusk\Browser;
use Throwable;

trait HasProductReservationActions
{
    /**
     * @param Browser $browser
     * @param Implementation $implementation
     * @param Product $product
     * @throws Throwable
     * @return void
     */
    protected function visitReservationProduct(Browser $browser, Implementation $implementation, Product $product): void
    {
        $browser
            ->visit($implementation->urlWebshop("products/$product->id"))
            ->waitFor('@productName')
            ->assertSeeIn('@productName', $product->name);
    }

    /**
     * @param Browser $browser
     * @throws Throwable
     * @return void
     */
    protected function openReservationModal(Browser $browser): void
    {
        $browser
            ->waitFor('@reserveProduct')
            ->click('@reserveProduct')
            ->waitFor('@modalProductReserve');
    }

    /**
     * @param Browser $browser
     * @param VoucherPass $pass
     * @throws Throwable
     * @return void
     */
    protected function selectReservationPass(Browser $browser, VoucherPass $pass): void
    {
        $browser
            ->waitFor("@reservationPass$pass->id")
            ->click("@reservationPass$pass->id")
            ->waitFor('@reservationStepVoucher')
            ->assertVisible("@reservationSelectedPass$pass->id");
    }

    /**
     * @param Browser $browser
     * @param Voucher $voucher
     * @throws Throwable
     * @return void
     */
    protected function selectReservationVoucher(Browser $browser, Voucher $voucher): void
    {
        $card = "@reservationVoucher$voucher->id";

        $browser
            ->waitFor('@reservationStepVoucher')
            ->waitFor($card)
            ->assertSeeIn($card, "#$voucher->number")
            ->click($card)
            ->waitFor('@reservationStepSelection')
            ->assertSeeIn('@reservationSelection', "#$voucher->number");
    }

    /**
     * @param Browser $browser
     * @param string $step
     * @throws Throwable
     * @return void
     */
    protected function continueReservationTo(Browser $browser, string $step): void
    {
        $browser
            ->waitUntilEnabled('@modalProductReserve @btnSubmit')
            ->click('@modalProductReserve @btnSubmit')
            ->waitFor("@reservationStep$step");
    }

    /**
     * @param Browser $browser
     * @param string $firstName
     * @param string $lastName
     * @throws Throwable
     * @return void
     */
    protected function fillReservationNames(Browser $browser, string $firstName, string $lastName): void
    {
        $browser->type('@productReserveFormFirstName', $firstName)->type('@productReserveFormLastName', $lastName);
    }

    /**
     * @param Browser $browser
     * @param ReservationField $field
     * @param string $value
     * @throws Throwable
     * @return void
     */
    protected function fillReservationCustomField(Browser $browser, ReservationField $field, string $value): void
    {
        $control = "@customField$field->id";

        if ($field->type === ReservationField::TYPE_BOOLEAN) {
            $option = $control . ($value === 'Ja' ? 'Yes' : 'No');
            $browser->click($control)->waitFor($option)->click($option)->waitUntilMissing($control . 'Options');

            return;
        }

        $browser->type($control, $value);
    }

    /**
     * @param Browser $browser
     * @param int $fieldId
     * @param string $path
     * @throws Throwable
     * @return void
     */
    protected function attachReservationFile(Browser $browser, int $fieldId, string $path): void
    {
        $browser->within("@customField$fieldId", function (Browser $field) use ($path) {
            $this->attachFilesToFileUploader($field, waitForItems: false, filePath: $path);
            $field->waitFor('@filePreviewButton')->assertSee(basename($path));
        });

        $browser->waitUntilEnabled('@modalProductReserve @btnSubmit');
    }

    /**
     * @param Browser $browser
     * @param array $address
     * @throws Throwable
     * @return void
     */
    protected function fillReservationAddress(Browser $browser, array $address): void
    {
        $browser
            ->waitFor('@productReserveAddressForm')
            ->type('@productReserveFormStreet', $address['street'])
            ->type('@productReserveFormHouseNumber', $address['house_number'])
            ->type('@productReserveFormHouseNumberAddition', $address['house_number_addition'])
            ->type('@productReserveFormPostalCode', $address['postal_code'])
            ->type('@productReserveFormCity', $address['city']);
    }

    /**
     * @param Browser $browser
     * @param string $scope
     * @param array<string, string> $expected
     * @throws Throwable
     * @return void
     */
    protected function assertReservationPrices(Browser $browser, string $scope, array $expected): void
    {
        foreach ($expected as $key => $amount) {
            $this->assertSame($amount, $browser->text("$scope @reservationPrice_$key"));
        }
    }

    /**
     * @param Browser $browser
     * @param array $values
     * @throws Throwable
     * @return void
     */
    protected function assertReservationSummary(Browser $browser, array $values): void
    {
        foreach ($values as $key => $value) {
            $selector = "@reservationSummary_$key";

            if ($value === null) {
                $browser->assertMissing($selector);
            } else {
                $browser->assertSeeIn($selector, (string) $value);
            }
        }
    }

    /**
     * @param Browser $browser
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return ProductReservation
     */
    protected function submitReservation(Browser $browser, Product $product, Voucher $voucher): ProductReservation
    {
        $bookings = $product->product_reservations()->where('voucher_id', $voucher->id);
        $previousIds = $bookings->pluck('id');

        $browser
            ->waitFor('@reservationStepConfirm')
            ->waitUntilEnabled('@modalProductReserve @btnSubmit')
            ->click('@modalProductReserve @btnSubmit')
            ->waitFor('@productReserveSuccess');

        $reservation = $bookings->whereNotIn('id', $previousIds)->sole();
        $this->assertSame($voucher->identity_id, $reservation->voucher->identity_id);

        return $reservation;
    }

    /**
     * @param Browser $browser
     * @param ProductReservation $reservation
     * @throws Throwable
     * @return void
     */
    protected function openBookedReservation(Browser $browser, ProductReservation $reservation): void
    {
        $browser
            ->click('@btnReservationFinish')
            ->waitUntilMissing('@modalProductReserve')
            ->waitFor('@reservationOverview')
            ->assertSeeIn('@reservationOverviewCode', "#$reservation->code")
            ->assertSeeIn('@reservationOverviewTitle', $reservation->product->name);

        $this->assertMatchesRegularExpression(
            "~/(reserveringen|reservations)/$reservation->id(?:[/?#]|$)~",
            $browser->driver->getCurrentURL(),
        );
    }
}
