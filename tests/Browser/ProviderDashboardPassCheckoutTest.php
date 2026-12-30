<?php

namespace Tests\Browser;

use App\Models\Employee;
use App\Models\Implementation;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ReservationExtraPayment;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\NavigatesFrontendDashboard;
use Tests\DuskTestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestVoucherPasses;
use Throwable;

class ProviderDashboardPassCheckoutTest extends DuskTestCase
{
    use HasFrontendActions;
    use MakesTestVoucherPasses;
    use MakesProductReservations;
    use NavigatesFrontendDashboard;

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderPassBudgetPayment(): void
    {
        [$employee, $pass, $voucher] = $this->makePassCheckoutContext(20);
        $category = $this->makeProductCategory(name: "Sport $pass->id");

        $this->browse(function (Browser $browser) use ($employee, $pass, $voucher, $category) {
            $note = 'Kassabon 1042';

            $this->loginProvider($browser, $employee);
            $browser->waitFor('@tableTransactionContent');
            $this->openPassCheckout($browser, $employee, $pass);

            $browser
                ->assertDisabled('@passCheckoutAction_products')
                ->assertDisabled('@passCheckoutAction_reservations')
                ->click('@passCheckoutAction_budget')
                ->waitFor('@passCheckoutCategory')
                ->assertSeeIn('@modalPassCheckout', currency_format_locale(20))
                ->click('@passCheckoutCategory')
                ->waitFor('@passCheckoutCategory input')
                ->type('@passCheckoutCategory input', $category->name);

            $this->findOptionElement($browser, '@passCheckoutCategory', $category->name)->click();

            $browser
                ->type('@passCheckoutAmount', '30,00')
                ->click('@passCheckoutSubmit')
                ->waitFor('@passCheckoutReview')
                ->assertSeeIn('@passCheckoutReview', $category->name)
                ->assertSeeIn('@passCheckoutTotal', currency_format_locale(30))
                ->assertSeeIn('@passCheckoutDebit', currency_format_locale(20))
                ->assertSeeIn('@passCheckoutCollection', 'Bijbetaling')
                ->assertSeeIn('@passCheckoutCollection', currency_format_locale(10));

            $this->confirmPaymentCollection($browser, 'card');
            $browser->type('@passCheckoutNote', $note);
            $this->submitPayment($browser, $employee);

            $browser
                ->assertSeeIn('@passCheckoutResult', $category->name)
                ->assertSeeIn('@passCheckoutResult', currency_format_locale(20))
                ->assertSeeIn('@passCheckoutResult', currency_format_locale(10))
                ->assertSeeIn('@passCheckoutResult', __('transaction.payment_method.card'));

            $transaction = $this->assertCheckoutReceipt($browser, $employee, $pass, $voucher);

            $this->assertSame($category->id, $transaction->product_category_id);
            $this->assertSame($note, $transaction->notes_provider()->sole()->message);
            $this->assertSame('20.00', currency_format($transaction->amount));
            $this->assertSame('10.00', currency_format($transaction->amount_extra_cash));
            $this->assertSame('card', $transaction->amount_extra_payment_method->value);
            $this->assertSame('0.00', $voucher->fresh()->amount_available);

            $browser->waitFor("@tableTransactionRow$transaction->id");
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderPassProductPurchase(): void
    {
        [$employee, $pass, $voucher] = $this->makePassCheckoutContext(60, visible: false, permissions: [
            Permission::VIEW_FINANCES, Permission::SCAN_VOUCHERS, Permission::MANAGE_PRODUCTS,
        ]);

        $fund = $voucher->fund;
        $other = $this->makeTestVoucher($fund, $voucher->identity, amount: 40);

        $product = $this->makeTestProduct($employee->organization, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $this->addProductToFund($fund, $product, false);
        $approval = $product->fund_provider_products()->sole();
        $approval->update(['payment_source' => 'external']);

        $this->browse(function (Browser $browser) use ($employee, $pass, $voucher, $other, $product, $approval) {
            $this->loginProvider($browser, $employee);
            $this->goToTransactionsPage($browser);
            $browser->waitFor('@tableTransactionContent');
            $this->openPassCheckout($browser, $employee, $pass);

            $row = "@passCheckoutVoucher$voucher->id";
            $productUrl = "/organisaties/$employee->organization_id/producten/$product->id";

            $browser
                ->click('@passCheckoutAction_products')
                ->waitFor('@passCheckoutProduct')
                ->click('@passCheckoutProduct')
                ->waitFor("@passCheckoutProductOption$product->id")
                ->click("@passCheckoutProductOption$product->id")
                ->waitFor('@passCheckoutPrice')
                ->type('@passCheckoutPrice', '30,00')
                ->click('@passCheckoutSubmit')
                ->waitFor($row)
                ->assertVisible("@passCheckoutVoucher$other->id")
                ->assertSeeIn("$row @passCheckoutBalance", '---')
                ->assertAttribute("$row @passCheckoutBalance", 'title', 'Saldo verborgen')
                ->assertDontSeeIn($row, currency_format_locale(60))
                ->click("$row button")
                ->waitFor('@passCheckoutReview')
                ->assertSeeIn('@passCheckoutProductLink', $product->name)
                ->assertAttributeContains('@passCheckoutProductLink', 'href', $productUrl)
                ->assertAttribute('@passCheckoutProductLink', 'target', '_blank')
                ->assertSeeIn('@passCheckoutReview', $voucher->fund->name . " #$voucher->id")
                ->assertSeeIn('@passCheckoutReview', $voucher->fund->organization->name)
                ->assertDontSeeIn('@passCheckoutReview', currency_format_locale(60))
                ->assertSeeIn('@passCheckoutReview', currency_format_locale(30))
                ->assertSeeIn('@passCheckoutTotal', currency_format_locale(24))
                ->assertSeeIn('@passCheckoutDebit', currency_format_locale(0))
                ->assertSeeIn('@passCheckoutCollection', 'Externe betaling')
                ->assertSeeIn('@passCheckoutCollection', currency_format_locale(24));

            $this->confirmPaymentCollection($browser, 'cash');
            $this->submitPayment($browser, $employee);

            $browser
                ->assertSeeIn('@passCheckoutResult', __('transaction.payment_method.cash'))
                ->assertSeeIn('@passCheckoutResult', currency_format_locale(0))
                ->assertSeeIn('@passCheckoutCollection', currency_format_locale(24));

            $transaction = $this->assertCheckoutReceipt($browser, $employee, $pass, $voucher);

            $this->assertSame($product->id, $transaction->product_id);
            $this->assertSame($approval->id, $transaction->fund_provider_product_id);
            $this->assertSame('30.00', $transaction->price_before_discount);
            $this->assertSame('24.00', $transaction->price_after_discount);
            $this->assertSame('24.00', $transaction->amount_external);
            $this->assertSame('cash', $transaction->amount_external_payment_method->value);
            $this->assertSame('0.00', $transaction->amount_voucher);
            $this->assertNull($transaction->amount_extra_cash);
            $this->assertNull($transaction->amount_extra_payment_method);
            $this->assertSame('60.00', $voucher->fresh()->amount_available);
            $this->assertSame('40.00', $other->fresh()->amount_available);

            $browser->waitFor("@tableTransactionRow$transaction->id");
            $this->logout($browser);
        });
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderPassReservationRedemption(): void
    {
        [$employee, $pass, $voucher] = $this->makePassCheckoutContext(10, permissions: [Permission::SCAN_VOUCHERS]);

        $product = $this->makeTestProduct($employee->organization, 20, attributes: [
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->addProductToFund($voucher->fund, $product, false);

        $reservation = $voucher->reserveProduct($product, extraData: [
            'first_name' => 'Ada',
            'last_name' => 'Jansen',
        ], hasExtraPayment: true);

        $payment = $this->makeTestExtraPayment($reservation, ReservationExtraPayment::STATE_PAID, 10, [
            'paid_at' => now(),
            'amount_refunded' => 0,
        ]);

        $reservation = $reservation->updateStateAfterExtraPaymentReceived();
        $balance = $voucher->fresh()->amount_available;

        $this->assertTrue($reservation->isPending());
        $this->assertSame('10.00', $reservation->amount_extra);
        $this->assertSame('0.00', $balance);

        $this->browse(function (Browser $browser) use ($employee, $pass, $reservation, $voucher, $payment, $balance) {
            $this->loginProvider($browser, $employee);

            $state = "@tableReservationRow$reservation->id @reservationState";
            $row = "@passCheckoutReservation$reservation->id";

            $browser->waitFor('@tableReservationContent')->waitForTextIn($state, $reservation->state_locale);
            $this->openPassCheckout($browser, $employee, $pass);

            $browser
                ->click('@passCheckoutAction_reservations')
                ->waitFor($row)
                ->assertSeeIn($row, $reservation->code)
                ->click("$row button")
                ->waitFor('@passCheckoutReview')
                ->assertSeeIn('@passCheckoutReview', $reservation->code)
                ->assertSeeIn('@passCheckoutReview', $reservation->product->name)
                ->assertMissing('@passCheckoutProductLink')
                ->assertSeeIn('@passCheckoutReview', 'Ada Jansen')
                ->assertSeeIn('@passCheckoutReview', $voucher->fund->organization->name)
                ->assertSeeIn('@modalPassCheckout', 'De prijs is bij de reservering vastgelegd.')
                ->assertSeeIn('@modalPassCheckout', 'U hoeft niets meer te innen.')
                ->assertMissing('@passCheckoutMethod')
                ->assertMissing('@passCheckoutReceived');

            $this->submitPayment($browser, $employee);

            $browser
                ->assertSeeIn('@passCheckoutResult', 'Aan u uit te betalen')
                ->assertSeeIn('@passCheckoutResult', currency_format_locale(10));

            $transaction = $this->assertCheckoutReceipt($browser, $employee, $pass, $reservation->product_voucher);

            $this->assertTrue($reservation->refresh()->isAccepted());
            $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
            $this->assertSame($reservation->product_id, $transaction->product_id);
            $this->assertSame('10.00', currency_format($transaction->amount));
            $this->assertNull($transaction->amount_extra_cash);
            $this->assertNull($transaction->amount_extra_payment_method);
            $this->assertNull($transaction->amount_external);
            $this->assertNull($transaction->amount_external_payment_method);
            $this->assertSame($balance, $voucher->fresh()->amount_available);

            $paid = $reservation->extra_payment()->sole();
            $this->assertTrue($paid->is($payment));
            $this->assertTrue($paid->isPaid());
            $this->assertSame('10.00', currency_format($paid->amount));
            $this->assertSame('0.00', currency_format($paid->amount_refunded));

            $browser->waitForTextIn($state, $reservation->state_locale);
            $this->logout($browser);
        });
    }

    /**
     * @param int $amount
     * @param bool $visible
     * @param array $permissions
     * @throws Throwable
     * @return array{Employee, VoucherPass, Voucher}
     */
    private function makePassCheckoutContext(
        int $amount,
        bool $visible = true,
        array $permissions = [Permission::VIEW_FINANCES, Permission::SCAN_VOUCHERS],
    ): array {
        ['sharedPass' => $pass, 'fund' => $fund, 'owner' => $owner] = $this->makeRequesterPassFixture();

        $fund->fund_config->forceFill([
            'voucher_amount_visible' => $visible,
            'show_payment_source' => true,
            'allow_reservations' => true,
        ])->save();

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), ['is_provider' => true]);
        $employee = $this->makeTestEmployeeWithPermissions($provider, $permissions);
        $this->makeTestFundProvider($provider, $fund)->update(['allow_products' => false]);

        return [$employee, $pass, $this->makeTestVoucher($fund, $owner, amount: $amount)];
    }

    /**
     * @param Browser $browser
     * @param Employee $employee
     * @throws Throwable
     * @return void
     */
    private function loginProvider(Browser $browser, Employee $employee): void
    {
        $browser->visit(Implementation::general()->urlFrontend('provider'));
        $this->loginIdentity($browser, $employee->identity);
        $browser->waitFor('@identityEmail')->assertSeeIn('@identityEmail', $employee->identity->email);
    }

    /**
     * @param Browser $browser
     * @param Employee $employee
     * @param VoucherPass $pass
     * @throws Throwable
     * @return void
     */
    private function openPassCheckout(Browser $browser, Employee $employee, VoucherPass $pass): void
    {
        $browser
            ->waitFor('@passCheckoutButton')
            ->click('@passCheckoutButton')
            ->waitFor('@passCheckoutCode')
            ->type('@passCheckoutCode', $pass->code)
            ->click('@passCheckoutSubmit')
            ->waitFor('@passCheckoutAction_budget')
            ->assertSeeIn('@modalPassCheckout', '•••• •••• •••• ' . substr($pass->code, -4))
            ->assertDontSeeIn('@modalPassCheckout', $pass->code)
            ->assertSeeIn('@modalPassCheckout', $employee->organization->name);
    }

    /**
     * @param Browser $browser
     * @param string $method
     * @throws Throwable
     * @return void
     */
    private function confirmPaymentCollection(Browser $browser, string $method): void
    {
        $browser
            ->waitForTextIn('@passCheckoutMethod', 'Kies een betaalmethode')
            ->assertDisabled('@passCheckoutSubmit')
            ->assertDisabled('@passCheckoutReceived input');

        $this->changeSelectControl($browser, '@passCheckoutMethod', __("transaction.payment_method.$method"));

        $browser
            ->assertDisabled('@passCheckoutSubmit')
            ->click('@passCheckoutReceived')
            ->assertEnabled('@passCheckoutSubmit');
    }

    /**
     * @param Browser $browser
     * @param Employee $employee
     * @throws Throwable
     * @return void
     */
    private function submitPayment(Browser $browser, Employee $employee): void
    {
        // consecutive checkouts share the browser's payment limit, even with different employees
        $ip = $employee->identity->sessions()->sole()->last_request->ip;
        $timeout = Config::get('forus.transactions.hard_limit') + 1;

        $browser
            ->waitUsing($timeout, 100, fn () => RateLimiter::attempts("make_transaction_$ip") === 0)
            ->click('@passCheckoutSubmit')
            ->waitFor('@passCheckoutResult');
    }

    /**
     * @param Browser $browser
     * @param Employee $employee
     * @param VoucherPass $pass
     * @param Voucher $voucher
     * @throws Throwable
     * @return VoucherTransaction
     */
    private function assertCheckoutReceipt(
        Browser $browser,
        Employee $employee,
        VoucherPass $pass,
        Voucher $voucher,
    ): VoucherTransaction {
        $transaction = VoucherTransaction::where('voucher_pass_id', $pass->id)->sole();

        $this->assertSame($voucher->id, $transaction->voucher_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame($employee->organization_id, $transaction->organization_id);

        $this->assertSame((string) $transaction->id, $browser->text('@passCheckoutTransactionId'));

        $browser
            ->assertSeeIn('@passCheckoutResult', $transaction->state_locale)
            ->click('@passCheckoutClose')
            ->waitUntilMissing('@modalPassCheckout');

        return $transaction;
    }
}
