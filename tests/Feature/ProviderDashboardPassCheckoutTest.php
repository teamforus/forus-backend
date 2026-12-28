<?php

namespace Tests\Feature;

use App\Models\FundProvider;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Tests\Traits\MakesTest2FA;
use Throwable;

class ProviderDashboardPassCheckoutTest extends TestCase
{
    use MakesProviderPassCheckout;
    use MakesTest2FA;

    /**
     * @throws Throwable
     * @return void
     */
    public function testHiddenProvidersNeedBudgetApprovalForPassCheckout(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity(), [
            'is_sponsor' => true,
            'allow_voucher_passes' => true,
        ]);

        $fund = $this->makeTestFund($sponsor);
        $owner = $this->makeIdentity();
        $provider = $this->makeTestProviderOrganization($owner);
        $productsOnly = $this->makeTestProviderOrganization($owner);
        $rejected = $this->makeTestProviderOrganization($owner);
        $headers = $this->makeProviderDashboardHeaders($owner);

        $this->makeTestFundProvider($provider, $fund)->update(['excluded' => true, 'allow_products' => false]);
        $this->makeTestFundProvider($productsOnly, $fund)->update(['excluded' => true, 'allow_budget' => false]);
        $this->makeTestFundProvider($rejected, $fund)->update(['state' => FundProvider::STATE_REJECTED]);

        $organizations = $this->apiGetDashboardOrganizations($headers)->assertOk()->collect('data')->keyBy('id');

        $this->assertTrue($organizations[$provider->id]['can_checkout_passes']);
        $this->assertFalse($organizations[$productsOnly->id]['can_checkout_passes']);
        $this->assertFalse($organizations[$rejected->id]['can_checkout_passes']);

        $this
            ->apiGetDashboardOrganizations($headers, $provider)
            ->assertOk()
            ->assertJsonPath('data.can_checkout_passes', true);

        $sponsor->forceFill(['allow_voucher_passes' => false])->save();

        $this
            ->apiGetDashboardOrganizations($headers, $provider)
            ->assertOk()
            ->assertJsonPath('data.can_checkout_passes', false);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCheckoutRequiresAnAuthenticatedProviderDashboardClient(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $query = ['organization_id' => $provider->id];
        $payment = [...$query, ...$this->budgetPayment($voucher)];
        $guest = $this->makeProviderDashboardHeaders();

        $this->apiGetDashboardPass($pass->code, $guest, $query)->assertUnauthorized();
        $this->apiGetDashboardPaymentMethods($guest)->assertUnauthorized();
        $this->apiStoreDashboardPassPayment($pass, $guest, $payment)->assertUnauthorized();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $clients = [
            Implementation::FRONTEND_SPONSOR_DASHBOARD,
            Implementation::FRONTEND_WEBSHOP,
            Implementation::ME_APP_PROVIDER_ANDROID,
        ];

        foreach ($clients as $client) {
            $other = [...$headers, 'Client-Type' => $client];

            $this->apiGetDashboardPass($pass->code, $other, $query)->assertForbidden();
            $this->apiGetDashboardPaymentMethods($other)->assertForbidden();

            $this
                ->apiStoreDashboardPassPayment($pass, $other, $payment)
                ->assertForbidden()
                ->assertJsonPath('message', 'unknown_client_type');
        }

        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCheckoutRequiresTwoFactorConfirmationWhenTheProviderRequiresIt(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $provider->update(['auth_2fa_policy' => Organization::AUTH_2FA_POLICY_REQUIRED]);
        $proxy = $this->makeIdentityProxy($provider->identity);
        $headers = $this->makeProviderDashboardHeaders($proxy);
        $query = ['organization_id' => $provider->id];
        $payment = [...$query, ...$this->budgetPayment($voucher)];

        $this->apiGetDashboardPass($pass->code, $headers, $query)->assertUnauthorized()->assertJsonPath('error', '2fa');

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, $payment)
            ->assertUnauthorized()
            ->assertJsonPath('error', '2fa');

        $this->assertFalse($voucher->transactions()->exists());

        $authenticator = $this->setup2FAProvider($proxy, 'authenticator');
        $this->assertNotNull($authenticator);
        $this->activate2FAProvider($proxy, $authenticator);

        $this->apiGetDashboardPass($pass->code, $headers, $query)->assertOk();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanPermissionIsRequiredForTheExplicitlySelectedProvider(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $employee = $this->makeTestEmployeeWithPermissions($provider, [Permission::VIEW_FINANCES]);
        $other = $this->makeTestProviderOrganization($employee->identity);
        $headers = $this->makeProviderDashboardHeaders($employee->identity);
        $payment = $this->budgetPayment($voucher);

        $this
            ->apiGetDashboardPass($pass->code, $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization_id');

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, $payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization_id');

        $this->apiGetDashboardPass($pass->code, $headers, ['organization_id' => $other->id])->assertOk();

        $query = ['organization_id' => $provider->id];

        $this->apiGetDashboardPass($pass->code, $headers, $query)->assertNotFound();
        $this->apiStoreDashboardPassPayment($pass, $headers, [...$query, ...$payment])->assertNotFound();

        $outsider = $this->makeProviderDashboardHeaders($this->makeIdentity());

        $this->apiGetDashboardPass($pass->code, $outsider, $query)->assertNotFound();
        $this->apiStoreDashboardPassPayment($pass, $outsider, [...$query, ...$payment])->assertNotFound();

        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testUnknownAndDeactivatedPassesCannotBeUsed(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $query = ['organization_id' => $provider->id];

        $this->apiGetDashboardPass(VoucherPass::generateCode(), $headers, $query)->assertNotFound();
        $this->apiGetDashboardPass($pass->code, $headers, $query)->assertOk();

        $pass->update(['state' => VoucherPass::STATE_DEACTIVATED]);

        $this
            ->apiGetDashboardPass($pass->code, $headers, $query)
            ->assertForbidden()
            ->assertJsonPath('error', 'pass_inactive');

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, [...$query, ...$this->budgetPayment($voucher)])
            ->assertForbidden()
            ->assertJsonPath('error', 'pass_inactive');

        $this->assertFalse($voucher->transactions()->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanOnlyEmployeeCanLoadPaymentMethodsAndRootCategoriesWithoutAPass(): void
    {
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $employee = $this->makeTestEmployeeWithPermissions($provider, [Permission::SCAN_VOUCHERS]);
        $headers = $this->makeProviderDashboardHeaders($employee->identity);
        $methods = $this->apiGetDashboardPaymentMethods($headers)->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['card', 'cash', 'other'], array_column($methods, 'key'));

        foreach ($methods as $method) {
            $this->assertNotEmpty($method['name']);
        }

        $category = $this->makeProductCategory();
        $child = $this->makeProductCategory($category->id, $category->name . ' child');
        $query = ['parent_id' => 'null', 'per_page' => 1000, 'q' => $category->name];
        $categories = $this->apiGetPlatformProductCategories($headers, $query)->assertOk()->json('data');

        $this->assertContains($category->id, array_column($categories, 'id'));
        $this->assertNotContains($child->id, array_column($categories, 'id'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanOnlyEmployeeCanPageThroughVouchersAndCollectAnExtraPayment(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'fund' => $fund, 'owner' => $owner] = $this->makePassCheckout();

        $employee = $this->makeTestEmployeeWithPermissions($provider, [Permission::SCAN_VOUCHERS]);
        $headers = $this->makeProviderDashboardHeaders($employee->identity);
        $query = ['organization_id' => $provider->id];
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 10);

        $this
            ->apiGetDashboardPass($pass->code, $headers, $query)
            ->assertOk()
            ->assertJsonPath('data.id', $pass->id)
            ->assertJsonPath('data.can_charge_amount', true)
            ->assertJsonStructure(['data' => ['purchasable_products_count', 'redeemable_reservations_count']]);

        $page = [...$query, 'page' => 2, 'per_page' => 1];

        $this
            ->apiGetDashboardPass($pass->code, $headers, $page, '/budget-vouchers')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.fund.id', $fund->id)
            ->assertJsonStructure(['data' => [['balance', 'balance_locale', 'fund' => ['name', 'organization_name']]]]);

        $category = $this->makeProductCategory();

        $id = $this
            ->apiStoreDashboardPassPayment($pass, $headers, [
                ...$query,
                'voucher_id' => $voucher->id,
                'product_category_id' => $category->id,
                'amount' => '10.00',
                'amount_extra' => '3.00',
                'amount_extra_payment_method' => 'card',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount_extra', '3.00')
            ->assertJsonPath('data.amount_extra_payment_method', 'card')
            ->json('data.id');

        $transaction = $voucher->transactions()->sole();

        $this->assertSame($id, $transaction->id);
        $this->assertSame($category->id, $transaction->product_category_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('3.00', currency_format($transaction->amount_extra_cash));
        $this->assertSame('card', $transaction->amount_extra_payment_method->value);
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRepeatedBudgetPaymentFromTheSameIpIsThrottledBeforeASecondDebit(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $payment = ['organization_id' => $provider->id, ...$this->budgetPayment($voucher)];

        Config::set('forus.transactions.hard_limit', 5);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.101']);

        $id = $this->apiStoreDashboardPassPayment($pass, $headers, $payment)->assertCreated()->json('data.id');

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, $payment)
            ->assertForbidden()
            ->assertJsonPath('error', 'to_many_attempts')
            ->assertJsonPath('meta.decay_seconds', 5);

        $this->assertSame($id, $voucher->transactions()->sole()->id);
        $this->assertSame('50.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFixedProductPurchaseDebitsOnlyTheCustomerShareAndSettlesTheFullPrice(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $query = ['organization_id' => $provider->id];
        $product = $this->makeTestProduct($provider, 25);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_type' => 'subsidy', 'amount' => 5]);

        $this
            ->apiGetDashboardPass($pass->code, $headers, $query, '/products')
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.checkout_price_required', false)
            ->assertJsonPath('data.0.price_locale', $product->price_locale);

        $quote = $this
            ->apiGetDashboardPass($pass->code, $headers, $query, "/products/$product->id/vouchers")
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.quote.amount_voucher', '20.00')
            ->assertJsonPath('data.0.quote.amount_external', null)
            ->assertJsonPath('data.0.amount_voucher_locale', currency_format_locale(20))
            ->assertJsonPath('data.0.user_price_locale', currency_format_locale(20))
            ->json('data.0.quote');

        $id = $this
            ->apiStoreDashboardPassPayment($pass, $headers, [
                ...$query,
                'product_id' => $product->id,
                'voucher_id' => $voucher->id,
                'quote' => $quote,
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', '25.00')
            ->assertJsonStructure(['data' => ['state', 'state_locale', 'created_at_locale', 'amount_locale']])
            ->json('data.id');

        $transaction = $voucher->transactions()->sole();

        $this->assertSame($id, $transaction->id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame('25.00', currency_format($transaction->amount));
        $this->assertSame('20.00', $transaction->amount_voucher);
        $this->assertSame('40.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDiscountPurchaseRequiresAMethodForTheQuotedExternalPayment(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $query = ['organization_id' => $provider->id, 'checkout_price' => '30.00'];

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $quote = $this
            ->apiGetDashboardPass($pass->code, $headers, $query, "/products/$product->id/vouchers")
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.quote.payment_source', 'external')
            ->assertJsonPath('data.0.quote.amount_external', '24.00')
            ->json('data.0.quote');

        $payment = [...$query, 'product_id' => $product->id, 'voucher_id' => $voucher->id, 'quote' => $quote];

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, $payment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount_external_payment_method');

        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);

        $this->useNextPaymentIp();

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, [...$payment, 'amount_external_payment_method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.amount_external', '24.00');

        $transaction = $voucher->transactions()->sole();

        $this->assertSame('30.00', $transaction->price_before_discount);
        $this->assertSame('24.00', $transaction->amount_external);
        $this->assertSame('cash', $transaction->amount_external_payment_method->value);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testKnownPriceReservationCanBeRedeemedOnceWithoutAQuote(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $employee = $this->makeTestEmployeeWithPermissions($provider, [Permission::SCAN_VOUCHERS]);
        $headers = $this->makeProviderDashboardHeaders($employee->identity);
        $query = ['organization_id' => $provider->id];
        $product = $this->makeTestProduct($provider, 10);
        $this->approveCheckoutOffer($fundProvider, $product);

        $reservation = $voucher->reserveProduct($product);
        $payment = [...$query, 'reservation_id' => $reservation->id];

        $this
            ->apiGetDashboardPass($pass->code, $headers, $query, '/reservations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $reservation->id)
            ->assertJsonPath('data.0.code', $reservation->code)
            ->assertJsonPath('data.0.product_id', $product->id)
            ->assertJsonPath('data.0.expire_at', $reservation->expire_at->toDateString())
            ->assertJsonPath('data.0.expire_at_locale', format_date_locale($reservation->expire_at))
            ->assertJsonPath('data.0.checkout_price_required', false)
            ->assertJsonStructure(['data' => [['product_name', 'fund_organization_name']]]);

        $id = $this->apiStoreDashboardPassPayment($pass, $headers, $payment)->assertCreated()->json('data.id');

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($id, $reservation->voucher_transaction_id);
        $this->assertListIds($this->apiGetDashboardPass($pass->code, $headers, $query, '/reservations'), []);

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, $payment)
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $transaction = $reservation->product_voucher->transactions()->sole();

        $this->assertSame($id, $transaction->id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame('50.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRejectedReservationQuoteLeavesTheReservationRedeemableAtTheQuotedPrice(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderDashboardHeaders($provider->identity);
        $product = $this->makeTestProduct($provider);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $reservation = $this->makeUnpricedReservation($voucher, $approval, Product::PRICE_TYPE_DISCOUNT_FIXED, '5');
        $query = ['organization_id' => $provider->id, 'checkout_price' => '25.00'];

        $quote = $this
            ->apiGetDashboardPass($pass->code, $headers, $query, "/reservations/$reservation->id/quote")
            ->assertOk()
            ->assertJsonPath('data.price_after_discount', '20.00')
            ->assertJsonPath('data.quote.amount_external', '20.00')
            ->json('data.quote');

        $payment = [
            ...$query,
            'reservation_id' => $reservation->id,
            'quote' => $quote,
            'amount_external_payment_method' => 'card',
        ];

        $this
            ->apiStoreDashboardPassPayment($pass, $headers, [...$payment, 'checkout_price' => '30.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote');

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertFalse($reservation->product_voucher->transactions()->exists());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);

        $this->useNextPaymentIp();

        $id = $this->apiStoreDashboardPassPayment($pass, $headers, $payment)->assertCreated()->json('data.id');
        $transaction = $reservation->product_voucher->transactions()->sole();

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($id, $reservation->voucher_transaction_id);
        $this->assertSame($id, $transaction->id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame('20.00', $transaction->amount_external);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    private function budgetPayment(Voucher $voucher): array
    {
        return [
            'voucher_id' => $voucher->id,
            'product_category_id' => $this->makeProductCategory()->id,
            'amount' => '10.00',
        ];
    }
}
