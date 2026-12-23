<?php

namespace Tests\Browser;

use App\Models\Enums\WebshopWalletMode;
use App\Models\Implementation;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Services\MollieService\Models\MollieConnection;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasProductReservationActions;
use Tests\DuskTestCase;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class ProductReservationPricingTest extends DuskTestCase
{
    use HasFrontendActions;
    use MakesTestFunds;
    use MakesTestVouchers;
    use HasProductReservationActions;

    /**
     * @throws Throwable
     * @return void
     */
    public function testFreeReservationShowsNoPaymentAndOpensAcceptedDetail(): void
    {
        [$implementation, $product, $voucher] = $this->makePricingContext('free', 0, source: 'voucher');

        $this->browse(function (Browser $browser) use ($implementation, $product, $voucher) {
            $this->openVoucherPicker($browser, $implementation, $product, $voucher);
            $this->assertFreePrice($browser, "@reservationVoucher$voucher->id");
            $this->selectReservationVoucher($browser, $voucher);
            $this->assertFreePrice($browser, '@reservationSelection');
            $this->confirmReservationDetails($browser);
            $this->assertFreePrice($browser, '@reservationSelection');

            $reservation = $this->submitReservation($browser, $product, $voucher);
            $this->assertSame(ProductReservation::STATE_ACCEPTED, $reservation->state);
            $this->assertSame('voucher', $reservation->payment_source->value);
            $this->assertSame('0.00', currency_format($reservation->amount));
            $this->assertNull($reservation->amount_voucher);
            $this->assertSame('100.00', currency_format($voucher->refresh()->amount_available));
            $this->assertSame('0.00', $reservation->amount_extra);
            $this->assertSame('0.00', $reservation->amount_external);
            $this->assertNull($reservation->extra_payment);
            $this->openBookedReservation($browser, $reservation);
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalReservationRefreshesTheChangedPrice(): void
    {
        [$implementation, $product, $voucher] = $this->makePricingContext('regular', 30, source: 'external');

        $this->browse(function (Browser $browser) use ($implementation, $product, $voucher) {
            $this->openVoucherPicker($browser, $implementation, $product, $voucher);
            $this->assertProviderPrice($browser, "@reservationVoucher$voucher->id", '€ 30,-');
            $this->selectReservationVoucher($browser, $voucher);
            $this->assertProviderPrice($browser, '@reservationSelection', '€ 30,-');
            $this->confirmReservationDetails($browser);
            $this->assertProviderPrice($browser, '@reservationSelection', '€ 30,-');

            $product->getFundProviderProduct($voucher->fund)->update(['payment_type' => 'subsidy', 'amount' => 10]);
            $browser->click('@modalProductReserve @btnSubmit');
            $this->assertAndCloseDangerNotification($browser);
            $browser->waitFor('@reservationStepSelection');
            $this->assertFalse($product->product_reservations()->withTrashed()->exists());
            $this->assertProviderPrice($browser, '@reservationSelection', '€ 20,-');

            $this->continueReservationTo($browser, 'Details');
            $this->continueReservationTo($browser, 'Confirm');
            $this->assertProviderPrice($browser, '@reservationSelection', '€ 20,-');

            $reservation = $this->submitReservation($browser, $product, $voucher);
            $this->assertSame(ProductReservation::STATE_PENDING, $reservation->state);
            $this->assertSame('external', $reservation->payment_source->value);
            $this->assertSame('10.00', currency_format($reservation->amount));
            $this->assertSame('20.00', $reservation->amount_external);
            $this->assertSame('100.00', currency_format($voucher->refresh()->amount_available));
            $this->assertSame('0.00', $reservation->amount_voucher);
            $this->assertSame('0.00', $reservation->amount_extra);
            $this->assertNull($reservation->extra_payment);
            $this->openBookedReservation($browser, $reservation);
            $this->logout($browser);
        });
    }

    /**
     * @return array
     */
    public static function checkoutPrices(): array
    {
        return [
            'fixed discount' => ['discount_fixed', 5, null, '€ 5,-', 'External', 'accepted'],
            'percentage discount' => ['discount_percentage', 20, 'voucher', '20%', 'Voucher', 'pending'],
            'informational' => ['informational', 0, null, null, 'External', 'pending'],
        ];
    }

    /**
     * @param string $type
     * @param int $discount
     * @param string|null $source
     * @param string|null $expectedDiscount
     * @param string $method
     * @param string $state
     * @throws Throwable
     * @return void
     */
    #[DataProvider('checkoutPrices')]
    public function testCheckoutPricedReservationShowsDiscountAndPaymentMethod(
        string $type,
        int $discount,
        ?string $source,
        ?string $expectedDiscount,
        string $method,
        string $state,
    ): void {
        [$implementation, $product, $voucher] = $this->makePricingContext($type, 0, $discount, $source);

        $this->browse(function (Browser $browser) use (
            $implementation,
            $product,
            $voucher,
            $method,
            $expectedDiscount,
            $state,
        ) {
            $this->openVoucherPicker($browser, $implementation, $product, $voucher);
            $this->assertCheckoutPrice($browser, "@reservationVoucher$voucher->id", $method, $expectedDiscount);
            $this->selectReservationVoucher($browser, $voucher);
            $this->assertCheckoutPrice($browser, '@reservationSelection', $method, $expectedDiscount);
            $this->confirmReservationDetails($browser);
            $this->assertCheckoutPrice($browser, '@reservationSelection', $method, $expectedDiscount);

            $reservation = $this->submitReservation($browser, $product, $voucher);
            $this->assertSame($state, $reservation->state);
            $this->assertSame($product->price_type, $reservation->price_type);
            $this->assertSame(strtolower($method), $reservation->payment_source->value);
            $this->assertNull($reservation->extra_payment);
            $this->openBookedReservation($browser, $reservation);
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSplitReservationShowsPaymentBreakdown(): void
    {
        [$implementation, $product, $voucher] = $this->makePricingContext('regular', 120, source: 'voucher');
        $this->enableSplitPayment($product, $voucher);

        $this->browse(function (Browser $browser) use ($implementation, $product, $voucher) {
            $this->openVoucherPicker($browser, $implementation, $product, $voucher);

            $prices = ['price' => '€ 110,-', 'covered' => '€ 100,-', 'pay_online' => '€ 10,-'];
            $this->assertReservationPrices($browser, "@reservationVoucher$voucher->id", $prices);
            $this->selectReservationVoucher($browser, $voucher);
            $this->assertReservationPrices($browser, '@reservationSelection', $prices);
            $this->confirmReservationDetails($browser);
            $this->assertReservationPrices($browser, '@reservationSelection', $prices);

            $browser
                ->assertVisible('@reservationPayOnline')
                ->assertMissing('@reservationPrice_pay_provider')
                ->click('@modalProductReserve @closeModalButton')
                ->waitUntilMissing('@modalProductReserve');

            $this->logout($browser);
        });
    }

    /**
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return void
     */
    private function enableSplitPayment(Product $product, Voucher $voucher): void
    {
        $sponsor = $voucher->fund->organization;
        $allowed = $sponsor->allow_provider_extra_payments;

        $this->beforeApplicationDestroyed(function () use ($sponsor, $allowed) {
            $sponsor->forceFill(['allow_provider_extra_payments' => $allowed])->save();
        });

        $sponsor->forceFill(['allow_provider_extra_payments' => true])->save();
        $product->update(['reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_YES]);

        $approval = $product->getFundProviderProduct($voucher->fund);

        $approval->update(['payment_type' => 'subsidy', 'amount' => 10]);
        $approval->fund_provider->update(['allow_extra_payments' => true, 'allow_extra_payments_full' => false]);

        // Only the local eligibility check needs a completed connection. Never start Mollie onboarding.
        $connection = $product->organization->mollie_connections()->create([
            'connection_state' => MollieConnection::STATE_ACTIVE,
            'onboarding_state' => MollieConnection::ONBOARDING_STATE_COMPLETED,
        ]);

        $this->beforeApplicationDestroyed(fn () => $connection->forceDelete());

        $connection->tokens()->create([
            'access_token' => 'dusk-only',
            'remember_token' => 'dusk-only',
            'expired_at' => now()->addHour(),
        ]);
    }

    /**
     * @param string $type
     * @param int $price
     * @param int $discount
     * @param string|null $source
     * @throws Throwable
     * @return array{Implementation, Product, Voucher}
     */
    private function makePricingContext(string $type, int $price, int $discount = 0, ?string $source = null): array
    {
        $implementation = Implementation::byKey('nijmegen');
        $mode = $implementation->webshop_reservation_mode;
        $sponsor = $implementation->organization;

        $this->beforeApplicationDestroyed(function () use ($implementation, $mode) {
            $implementation->forceFill(['webshop_reservation_mode' => $mode])->save();
        });

        $implementation->forceFill(['webshop_reservation_mode' => WebshopWalletMode::VouchersOnly])->save();

        $fund = $this->makeTestFund($sponsor, fundConfigsData: [
            'allow_reservations' => true,
            'show_payment_source' => $source !== null,
        ], implementation: $implementation);

        $this->beforeApplicationDestroyed(fn () => $fund->archive($sponsor->employees[0]));

        $owner = $this->makeIdentity($this->makeUniqueEmail());
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 100);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'reservation_user_note' => Product::RESERVATION_FIELD_NO,
        ]);

        $product = $this->makeTestProduct($provider, $price, attributes: [
            'price_type' => $type,
            'price_discount' => $discount,
            'reservation_enabled' => true,
            'reservation_policy' => Product::RESERVATION_POLICY_ACCEPT,
        ]);

        $fundProvider = $this->makeTestFundProvider($provider, $fund);

        if ($source !== null) {
            $product->fund_provider_products()->create([
                'fund_provider_id' => $fundProvider->id,
                'payment_type' => 'budget',
                'payment_source' => $source,
                'amount' => 0,
                'limit_total' => 10,
                'limit_per_identity' => 1,
            ]);
        }

        return [$implementation, $product, $voucher];
    }

    /**
     * @param Browser $browser
     * @param Implementation $implementation
     * @param Product $product
     * @param Voucher $voucher
     * @throws Throwable
     * @return void
     */
    private function openVoucherPicker(
        Browser $browser,
        Implementation $implementation,
        Product $product,
        Voucher $voucher,
    ): void {
        $browser->visit($implementation->urlWebshop());
        $this->loginIdentity($browser, $voucher->identity);
        $this->assertIdentityAuthenticatedOnWebshop($browser, $voucher->identity);
        $this->visitReservationProduct($browser, $implementation, $product);
        $this->openReservationModal($browser);
        $browser->waitFor("@reservationVoucher$voucher->id");
    }

    /**
     * @param Browser $browser
     * @throws Throwable
     * @return void
     */
    private function confirmReservationDetails(Browser $browser): void
    {
        $this->continueReservationTo($browser, 'Details');
        $this->fillReservationNames($browser, 'Anne', 'Jansen');
        $this->continueReservationTo($browser, 'Confirm');
    }

    /**
     * @param Browser $browser
     * @param string $scope
     * @throws Throwable
     * @return void
     */
    private function assertNoPaymentRows(Browser $browser, string $scope): void
    {
        $browser
            ->assertMissing("$scope @reservationPrice_covered")
            ->assertMissing("$scope @reservationPrice_pay_online")
            ->assertMissing("$scope @reservationPrice_pay_provider");
    }

    /**
     * @param Browser $browser
     * @param string $scope
     * @throws Throwable
     * @return void
     */
    private function assertFreePrice(Browser $browser, string $scope): void
    {
        $browser->assertVisible("$scope @reservationPriceFree @reservationPrice_price");
        $this->assertNoPaymentRows($browser, $scope);
    }

    /**
     * @param Browser $browser
     * @param string $scope
     * @param string $amount
     * @throws Throwable
     * @return void
     */
    private function assertProviderPrice(Browser $browser, string $scope, string $amount): void
    {
        $this->assertReservationPrices($browser, $scope, ['price' => $amount, 'pay_provider' => $amount]);

        $browser
            ->assertMissing("$scope @reservationPrice_covered")
            ->assertMissing("$scope @reservationPrice_pay_online");
    }

    /**
     * @param Browser $browser
     * @param string $scope
     * @param string $method
     * @param string|null $discount
     * @throws Throwable
     * @return void
     */
    private function assertCheckoutPrice(Browser $browser, string $scope, string $method, ?string $discount): void
    {
        $browser
            ->assertVisible("$scope @reservationPriceAtCheckout @reservationPrice_price")
            ->assertVisible("$scope @reservationMethod$method @reservationPrice_method")
            ->assertMissing("$scope @reservationPriceFree");

        $this->assertNoPaymentRows($browser, $scope);

        if ($discount === null) {
            $browser->assertMissing("$scope @reservationPrice_discount");
        } else {
            $this->assertReservationPrices($browser, $scope, ['discount' => $discount]);
        }
    }
}
