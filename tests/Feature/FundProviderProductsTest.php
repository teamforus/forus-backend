<?php

namespace Tests\Feature;

use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Scopes\Builders\ProductSubQuery;
use App\Services\MailDatabaseLoggerService\Traits\AssertsSentEmails;
use Carbon\Carbon;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\TestsReservations;
use Throwable;

class FundProviderProductsTest extends TestCase
{
    use MakesTestFunds;
    use MakesTestVouchers;
    use TestsReservations;
    use AssertsSentEmails;
    use DatabaseTransactions;
    use MakesProductReservations;

    private int $throttleTotalPendingCount;
    private int $throttleRecentlyCanceledCount;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->throttleTotalPendingCount = Config::get('forus.reservations.throttle_total_pending');
        $this->throttleRecentlyCanceledCount = Config::get('forus.reservations.throttle_recently_canceled');

        Config::set('forus.reservations.throttle_total_pending', 4);
        Config::set('forus.reservations.throttle_recently_canceled', 2);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        Config::set('forus.reservations.throttle_total_pending', $this->throttleTotalPendingCount);
        Config::set('forus.reservations.throttle_recently_canceled', $this->throttleRecentlyCanceledCount);
    }

    /**
     * @return void
     */
    public function testFundWithoutExternalPaymentsRejectsTheEntireApprovalBatch(): void
    {
        $fundProvider = $this->setupFundProvider();
        $sponsor = $fundProvider->fund->organization;
        $provider = $fundProvider->organization;
        $regular = $this->apiMakeProduct($provider, ['price' => 20], $provider->identity);
        $external = $this->apiMakeProduct($provider, ['price' => 30], $provider->identity);

        $response = $this->apiUpdateFundProviderRequest($sponsor, $fundProvider, [
            'state' => 'accepted',
            'enable_products' => [
                $this->productData($regular->id, 'budget'),
                [...$this->productData($external->id, 'subsidy', amount: 10), 'payment_source' => 'external'],
            ],
        ], $sponsor->identity);

        $response->assertUnprocessable()->assertJsonValidationErrors('enable_products.1.payment_source');

        $this->assertSame(FundProvider::STATE_PENDING, $fundProvider->refresh()->state);
        $this->assertFalse($fundProvider->fund_provider_products_with_trashed()->exists());
    }

    /**
     * @return void
     */
    public function testDisablingExternalPaymentsRequiresExplicitCorrectionOfAnExternalApproval(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $sponsor = $fund->organization;
        $product = $this->approveExternalProduct($fundProvider);
        $offer = $this->productData($product->id, 'budget');
        $approval = $product->getFundProviderProduct($fund);

        $this->assertSame('external', $approval->payment_source->value);

        $fund->fund_config->forceFill(['show_payment_source' => false])->save();
        $changes = ['enable_products' => [[...$offer, 'limit_total' => 1]]];

        $this
            ->apiUpdateFundProviderRequest($sponsor, $fundProvider, $changes, $sponsor->identity)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('enable_products.0.payment_source');

        $this->assertSame($approval->id, $product->getFundProviderProduct($fund)->id);

        $this->updateFundProvider($fundProvider, enable: [[...$offer, 'payment_source' => 'voucher']]);

        $this->assertSame('voucher', $product->getFundProviderProduct($fund)->payment_source->value);
    }

    /**
     * @return void
     */
    public function testQuickApprovalCannotRestoreExternalPaymentWhileDisabled(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $sponsor = $fund->organization;
        $product = $this->approveExternalProduct($fundProvider);
        $offer = $this->productData($product->id, 'budget');
        $approval = $product->getFundProviderProduct($fund);

        $fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $this->updateFundProvider($fundProvider, disable: [$product->id]);

        $this->assertSoftDeleted($approval);

        $this
            ->apiUpdateFundProviderRequest($sponsor, $fundProvider, ['enable_products' => [$offer]], $sponsor->identity)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('enable_products.0.payment_source');

        $this->assertSoftDeleted($approval);
        $this->assertNull($product->getFundProviderProduct($fund));

        $fund->fund_config->forceFill(['show_payment_source' => true])->save();
        $this->updateFundProvider($fundProvider, enable: [$offer]);

        $this->assertSame('external', $product->getFundProviderProduct($fund)->payment_source->value);
    }

    /**
     * @return void
     */
    public function testWebshopVoucherPickerUsesMinimumBalanceForExternallyPaidProduct(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $provider = $fundProvider->organization;

        $fund->forceFill(['external_payment_min_voucher_balance' => 5])->save();
        $fund->fund_config->forceFill(['allow_reservations' => true, 'show_payment_source' => true])->save();
        $provider->forceFill(['reservations_enabled' => true])->save();

        $productData = ['price' => 100, 'reservation_enabled' => true];
        $product = $this->apiMakeProduct($provider, $productData, $provider->identity);

        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [[
            ...$this->productData($product->id, 'budget'),
            'payment_source' => 'external',
        ]]);

        foreach ([[5, true], [4.99, false]] as [$balance, $expectedReservable]) {
            $voucher = $this->setupVoucher($fundProvider, $balance);
            $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

            $options = $this
                ->apiGetReservationOptionsRequest($product->id, $headers)
                ->assertOk()
                ->assertJsonPath('data.direct_voucher_ids', $expectedReservable ? [$voucher->id] : [])
                ->assertJsonCount($expectedReservable ? 1 : 0, 'data.vouchers');

            if ($expectedReservable) {
                $options
                    ->assertJsonPath('data.vouchers.0.quote.price_user', '100.00')
                    ->assertJsonPath('data.vouchers.0.quote.amount_external', '100.00')
                    ->assertJsonPath('data.vouchers.0.quote.amount_voucher', '0.00');
            }
        }
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testUnlimitedOfferRequiresApprovalForTheVouchersOwnFund(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $provider = $fundProvider->organization;

        $provider->forceFill(['reservations_enabled' => true])->save();
        $fund->update(['external_payment_min_voucher_balance' => 5]);
        $fund->fund_config->forceFill(['allow_reservations' => true, 'show_payment_source' => false])->save();

        $unrelatedFund = $this->makeTestFund(
            $fund->organization,
            fundData: ['external_payment_min_voucher_balance' => 5],
            fundConfigsData: ['allow_reservations' => true, 'show_payment_source' => false],
            implementation: $fund->fund_config->implementation,
        );

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
            'unlimited_stock' => true,
            'total_amount' => 0,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->updateFundProvider($fundProvider, state: 'accepted', products: true);

        $owner = $this->makeIdentity();
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 10);
        $unrelated = $this->makeTestVoucher($unrelatedFund, $owner, amount: 10);
        $headers = $this->makeWebshopHeaders($owner, $fund);

        /** @var Product $stats */
        $stats = ProductSubQuery::appendReservationStats(
            ['voucher_id' => $unrelated->id],
            Product::query()->whereKey($product->id),
        )->sole();

        $this->assertFalse($product->fund_provider_products()->exists());
        $this->assertNull($stats['limit_available']);
        $this->assertNull($stats['limit_total_available']);
        $this->assertTrue($unrelated->hasMinimumBalanceForExternalPayment());
        $this->assertFalse($unrelated->expired);

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id])
            ->assertJsonCount(1, 'data.vouchers')
            ->assertJsonPath('data.vouchers.0.id', $voucher->id);

        $this->assertSame('10.00', $unrelated->fresh()->amount_available);
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(0, $product->countSold());

        $this
            ->makeReservationStoreRequest($unrelated, $product)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('product_id');

        $this->assertFalse($product->product_reservations()->withTrashed()->exists());
        $this->assertFalse($product->voucher_transactions()->exists());
        $this->assertFalse($unrelated->product_vouchers()->exists());
        $this->assertFalse($unrelated->transactions()->exists());
        $this->assertSame('10.00', $unrelated->fresh()->amount_available);
        $this->assertSame('10.00', $voucher->fresh()->amount_available);
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return void
     */
    public function testWebshopCannotReserveAnExternalOfferAfterTheFundDisablesExternalPayments(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $provider = $fundProvider->organization;
        $fund->fund_config->forceFill(['allow_reservations' => true, 'show_payment_source' => true])->save();
        $provider->forceFill(['reservations_enabled' => true])->save();

        $productData = ['price' => 25, 'reservation_enabled' => true];
        $product = $this->apiMakeProduct($provider, $productData, $provider->identity);
        $external = [...$this->productData($product->id, 'budget'), 'payment_source' => 'external'];
        $this->updateFundProvider($fundProvider, state: 'accepted', products: true, enable: [$external]);

        $voucher = $this->setupVoucher($fundProvider, 60);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);
        $fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [])
            ->assertJsonPath('data.vouchers', []);

        $this->makeProductReservation($voucher, $product, false, [
            'product_id' => __('validation.external_payment_disabled'),
        ]);

        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertSame('external', $product->getFundProviderProduct($fund)->payment_source->value);
    }

    /**
     * @return void
     */
    public function testProviderProductVisibilityOnWebshop(): void
    {
        $fundProvider = $this->setupFundProvider();

        $this->assertProviderProductVisibilityOnWebshop($fundProvider);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testProviderVoucherVisibilityOnMeApp(): void
    {
        // assert visibility voucher, products and product vouchers on provider's me app
        $this->assertProviderVoucherVisibilityOnMeApp($this->setupFundProvider());
        $this->assertProviderVoucherProductsVisibilityOnMeApp($this->setupFundProvider());
        $this->assertProviderVoucherProductVouchersVisibilityOnMeApp($this->setupFundProvider());
    }

    /**
     * @return void
     */
    public function testProviderCanSelectSubsidizedProductWhenVoucherCoversRequesterShare(): void
    {
        $fundProvider = $this->setupFundProvider();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 100], $provider->identity);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'subsidy', amount: 30)]);

        $exactBalance = $this->setupVoucher($fundProvider, 70);
        $insufficientBalance = $this->setupVoucher($fundProvider, 69.99);

        $this->assertMeAppProviderVoucherProductsAccess($exactBalance, $provider, $product, accessible: true);
        $this->assertMeAppProviderVoucherProductsAccess($insufficientBalance, $provider, $product, accessible: false);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductMinimumPriceUsesLatestApprovalPerFund(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->makeTestProduct($provider, 100);
        $otherProduct = $this->makeTestProduct($provider, 60);

        $this->addProductToFund($fund, $otherProduct, false);
        $this->addProductToFund($fund, $product, false);

        $approval = $product->getFundProviderProduct($fund);
        $approval->update(['payment_type' => 'subsidy', 'amount' => 80]);

        $latestApproval = $approval
            ->replicate()
            ->forceFill(['amount' => 30, 'created_at' => $approval->created_at]);

        $latestApproval->save();

        $url = "/api/v1/platform/products?organization_id=$provider->id&order_by=price_min&order_dir=asc";
        $headers = $this->makeRequesterAppHeaders();

        $this
            ->apiGetRequesterAppProduct($product, $headers)
            ->assertOk()
            ->assertJsonPath('data.user_price.value', currency_format_locale(70));

        $this
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.0.id', $otherProduct->id)
            ->assertJsonPath('data.1.id', $product->id)
            ->assertJsonPath('data.1.price_min', '70.00');

        $secondFund = $this->makeTestFund($sponsor);
        $this->addProductToFund($secondFund, $product, false);
        $secondApproval = $product->getFundProviderProduct($secondFund);
        $secondApproval->update(['payment_type' => 'subsidy', 'amount' => 50]);

        $this
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.price_min', '50.00');

        $this
            ->apiGetRequesterAppProduct($product, $headers)
            ->assertOk()
            ->assertJsonPath('data.user_price.value', currency_format_locale(50));

        $secondApproval->fund_provider->update(['excluded' => true]);
        $latestApproval->update(['payment_type' => 'budget', 'amount' => null]);

        $this
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.1.id', $product->id)
            ->assertJsonPath('data.1.price_min', '100.00');
    }

    /**
     * @return void
     */
    public function testDiscountProductHistoryDoesNotShowNegativeRequesterPrice(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fundProvider->fund->fund_config->forceFill(['show_payment_source' => false])->save();
        $sponsor = $fundProvider->fund->organization->identity;
        $provider = $fundProvider->organization;
        $regular = $this->makeTestProduct($provider, 25);

        $discount = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [
            $this->productData($discount->id, 'subsidy', amount: 5),
            $this->productData($regular->id, 'subsidy', amount: 5),
        ]);

        $this
            ->apiGetSponsorFundProviderProductRequest($fundProvider, $discount, $sponsor)
            ->assertOk()
            ->assertJsonPath('data.default_payment_source', 'external')
            ->assertJsonPath('data.deals_history.0.payment_source', 'external')
            ->assertJsonStructure(['data' => ['deals_history' => [['amount_identity', 'amount_identity_locale']]]])
            ->assertJsonPath('data.deals_history.0.amount_identity', null)
            ->assertJsonPath('data.deals_history.0.amount_identity_locale', null);

        $this
            ->apiGetSponsorFundProviderProductRequest($fundProvider, $regular, $sponsor)
            ->assertOk()
            ->assertJsonPath('data.default_payment_source', 'voucher')
            ->assertJsonPath('data.deals_history.0.payment_source', 'voucher')
            ->assertJsonPath('data.deals_history.0.amount_identity', '20.00')
            ->assertJsonPath('data.deals_history.0.amount_identity_locale', currency_format_locale(20));
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testDiscountVoucherSourceSurvivesEditsAndReapproval(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $fund->fund_config->forceFill(['show_payment_source' => true])->save();
        $this->freezeTime();

        $product = $this->makeTestProduct($fundProvider->organization, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
        ]);

        $offer = $this->productData($product->id, 'budget', total: 2);

        $this->updateFundProvider($fundProvider, state: 'accepted', products: false, enable: [$offer]);

        $original = $product->getFundProviderProduct($fund);

        $this->assertSame('external', $original->payment_source->value);

        $this->updateFundProvider($fundProvider, enable: [[...$offer, 'payment_source' => 'voucher']]);

        $override = $product->getFundProviderProduct($fund);

        $this->assertSame('voucher', $override->payment_source->value);
        $this->assertSoftDeleted($original);

        $fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', total: 3)]);

        $latest = $product->getFundProviderProduct($fund);

        $this->assertSame('voucher', $latest->payment_source->value);
        $this->assertSame(3, $latest->limit_total);
        $this->assertSoftDeleted($override);

        $this->updateFundProvider($fundProvider, disable: [$product->id]);

        $this->assertSoftDeleted($latest);
        $this->assertNull($product->getFundProviderProduct($fund));

        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget')]);

        $restored = $product->fund_provider_products()->sole();

        $this->assertSame($latest->id, $restored->id);
        $this->assertSame('voucher', $restored->payment_source->value);
        $this->assertSame(3, $restored->limit_total);
        $this->assertSame(3, $product->fund_provider_products()->withTrashed()->count());
        $this->assertSame('external', $original->refresh()->payment_source->value);
        $this->assertSame('voucher', $override->refresh()->payment_source->value);
        $this->assertSame(2, $override->limit_total);
    }

    /**
     * @return void
     */
    public function testQuickApprovalClearsOnlyExpiredDeadlines(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $product = $this->makeTestProduct($fundProvider->organization);
        $deadline = Carbon::today()->addDays(3);
        $replacement = Carbon::today()->addWeek();
        $offer = $this->productData($product->id, 'budget', expireAt: $deadline);

        $this->updateFundProvider($fundProvider, state: 'accepted', products: false, enable: [$offer]);
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', total: 3)]);

        $approval = $product->getFundProviderProduct($fund);

        $this->assertSame(3, $approval->limit_total);
        $this->assertSame($deadline->toDateString(), $approval->expire_at->toDateString());

        $extended = $this->productData($product->id, 'budget', expireAt: $replacement);

        $this->updateFundProvider($fundProvider, enable: [$extended]);

        $expiring = $product->getFundProviderProduct($fund);

        $this->assertSame($replacement->toDateString(), $expiring->expire_at->toDateString());

        $this->travelTo($replacement->copy()->addDay());
        $this->artisan('forus.action.expiration:check');

        $this->assertSoftDeleted($expiring);
        $this->assertNull($product->getFundProviderProduct($fund));

        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget')]);

        $renewed = $product->getFundProviderProduct($fund);

        $this->assertNotNull($renewed);
        $this->assertNotSame($expiring->id, $renewed->id);
        $this->assertNull($renewed->expire_at);
        $this->assertSame($replacement->toDateString(), $expiring->refresh()->expire_at->toDateString());
        $this->assertFalse($fundProvider->refresh()->allow_products);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testGlobalDiscountAutoAcceptsAtTheMinimumVoucherBalance(): void
    {
        $fundProvider = $this->setupFundProvider();
        $fund = $fundProvider->fund;
        $fund->forceFill(['external_payment_min_voucher_balance' => 5])->save();
        $fund->fund_config->forceFill(['allow_reservations' => true, 'show_payment_source' => false])->save();
        $fundProvider->organization->forceFill(['reservations_enabled' => true])->save();

        $product = $this->makeTestProduct($fundProvider->organization, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
            'reservation_policy' => Product::RESERVATION_POLICY_ACCEPT,
        ]);

        $this->updateFundProvider($fundProvider, state: 'accepted', products: true);

        $belowMinimum = $this->setupVoucher($fundProvider, 4.99);
        $voucher = $this->setupVoucher($fundProvider, 5);

        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.vouchers.0.id', $voucher->id)
            ->assertJsonPath('data.vouchers.0.quote.payment_source', 'external')
            ->assertJsonPath('data.vouchers.0.quote.price_type', 'discount_fixed')
            ->assertJsonPath('data.vouchers.0.quote.price_discount', '5.00')
            ->assertJsonPath('data.vouchers.0.quote.checkout_price_required', true)
            ->assertJsonPath('data.vouchers.0.quote.price_user', null);

        $this
            ->makeReservationStoreRequest($belowMinimum, $product)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors([
                'product_id' => __('validation.product_reservation.external_payment_min_balance'),
            ]);

        $this->assertFalse($belowMinimum->product_reservations()->exists());
        $this->assertFalse($belowMinimum->product_vouchers()->exists());
        $this->assertFalse($belowMinimum->transactions()->exists());
        $this->assertSame('4.99', $belowMinimum->refresh()->amount_available);

        $reservation = $this->makeProductReservation($voucher, $product, assertSuccess: true);

        $this->assertTrue($reservation->isAccepted());
        $this->assertSame('external', $reservation->payment_source->value);
        $this->assertNull($reservation->fund_provider_product_id);
        $this->assertSame(Product::PRICE_TYPE_DISCOUNT_FIXED, $reservation->price_type);
        $this->assertSame('5.00', $reservation->price_discount);
        $this->assertNull($reservation->extra_payment);
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('5.00', $voucher->refresh()->amount_available);

        $transaction = $reservation->product_voucher->transactions()->sole();

        $this->assertSame($reservation->voucher_transaction_id, $transaction->id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('0.00', $transaction->amount);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertNull($transaction->product_price);
    }

    /**
     * @return void
     */
    public function testProviderProductListUsesLatestApprovalForEligibilityAndPrice(): void
    {
        $fundProvider = $this->setupFundProvider();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 100], $provider->identity);
        $voucherWith20 = $this->setupVoucher($fundProvider, 20);
        $voucherWith70 = $this->setupVoucher($fundProvider, 70);

        $this->updateFundProvider($fundProvider, state: 'accepted', products: false, enable: [
            $this->productData($product->id, 'subsidy', amount: 80),
        ]);

        $earlierApproval = $product->getFundProviderProduct($fundProvider->fund);
        $latestApproval = $earlierApproval->replicate();
        $latestApproval->forceFill(['amount' => 30, 'created_at' => $earlierApproval->created_at])->save();

        $this->assertMeAppProviderVoucherProductsAccess($voucherWith20, $provider, $product, accessible: false);

        $this
            ->apiMeAppVoucherProductsAsProviderRequest($voucherWith70, $provider->identity)
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.price_user', '70.00');

        $implementation = $fundProvider->fund->fund_config->implementation;

        $this->assertWebshopProductsListVisibility($implementation, $product, true);

        $latestApproval->update(['expire_at' => now()->subDay()]);

        $this->assertTrue($latestApproval->refresh()->isExpired());
        $this->assertFalse($earlierApproval->refresh()->isExpired());
        $this->assertSame(2, $fundProvider->fund_provider_products()->where('product_id', $product->id)->count());
        $this->assertNull($product->getFundProviderProduct($fundProvider->fund));
        $this->assertWebshopProductsListVisibility($implementation, $product, false);
        $this->assertMeAppProviderVoucherProductsAccess($voucherWith70, $provider, $product, accessible: false);
    }

    /**
     * @return void
     */
    public function testPurchasesUnderAnEarlierApprovalCountTowardTheLatestLimit(): void
    {
        $fundProvider = $this->setupFundProvider();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 10], $provider->identity);
        $buyerVoucher = $this->setupVoucher($fundProvider, 100);
        $otherBuyerVoucher = $this->setupVoucher($fundProvider, 100);

        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [
            $this->productData($product->id, 'budget', identity: 3),
        ]);

        $purchase = $this->makeProviderVoucherTransaction(
            $buyerVoucher,
            $provider,
            ['product_id' => $product->id],
            $provider->identity,
        );

        $this->assertMeAppProviderVoucherProductsAccess($buyerVoucher, $provider, $product, accessible: true);

        $purchase->fund_provider_product->replicate()->fill(['limit_per_identity' => 1])->save();

        $this->assertMeAppProviderVoucherProductsAccess($buyerVoucher, $provider, $product, accessible: false);
        $this->assertMeAppProviderVoucherProductsAccess($otherBuyerVoucher, $provider, $product, accessible: true);
    }

    /**
     * @return void
     */
    public function testWebshopReservationUsesLatestApprovalLimitAndCountsEarlierPurchases(): void
    {
        $fundProvider = $this->setupFundProvider();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 10], $provider->identity);
        $voucher = $this->setupVoucher($fundProvider, 100);

        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [
            $this->productData($product->id, 'budget', total: 10, identity: 3),
        ]);

        $purchase = $this->makeProviderVoucherTransaction(
            $voucher,
            $provider,
            ['product_id' => $product->id],
            $provider->identity,
        );

        $purchase->fund_provider_product->replicate()->fill(['limit_per_identity' => 1])->save();

        $voucher->update(['expire_at' => today()->addWeek()]);
        $offerExpiry = $fundProvider->fund->end_date->toDateString();

        $this
            ->apiGetProductRequest($product, $voucher->identity)
            ->assertOk()
            ->assertJsonPath('data.funds.0.id', $voucher->fund_id)
            ->assertJsonPath('data.funds.0.limit', 1)
            ->assertJsonPath('data.funds.0.expire_at', $offerExpiry);

        foreach ([false, $voucher->identity] as $viewer) {
            $this
                ->apiGetRequesterAppProduct($product, $this->makeRequesterAppHeaders($viewer))
                ->assertOk()
                ->assertJsonPath('data.funds.0.limit', 1)
                ->assertJsonPath('data.funds.0.expire_at', $offerExpiry);
        }

        $headers = $this->makeWebshopHeaders($voucher->identity, $fundProvider->fund);

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [])
            ->assertJsonPath('data.vouchers', []);

        $this
            ->makeReservationStoreRequest($voucher, $product)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id' => __('validation.product_reservation.no_identity_stock')]);
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationLimitsOnWebshop(): void
    {
        $fundProvider = $this->setupFundProvider();

        // assert product visibility on webshop for limited products
        $this->assertReservationLimitsOnWebshop($fundProvider);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testReservationsAreLimitedByVoucherBalanceOnWebshop(): void
    {
        $fundProvider = $this->setupFundProvider();

        // assert reservation is restricted to voucher's balance
        $this->assertReservationsAreLimitedByVoucherBalanceForBudgetProductsOnWebshop($fundProvider);
        $this->assertReservationsAreLimitedByVoucherBalanceForSubsidyProductsOnWebshop($fundProvider);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testReservationsAreLimitedByExpirationDateOnWebshop(): void
    {
        $fundProvider = $this->setupFundProvider();

        // assert reservation is restricted to voucher's balance
        $this->assertReservationsAreLimitedByExpirationDateOnWebshop($fundProvider);
    }

    /**
     * @throws Exception
     * @return void
     */
    public function testReservationTransactionAmount(): void
    {
        $fundProvider = $this->setupFundProvider();

        // assert reservation's voucher_transactions have correct values
        $this->assertReservationTransactionAmountForBudgetProduct($fundProvider);
        $this->assertReservationTransactionAmountForSubsidyProduct($fundProvider);
    }

    /**
     * @return void
     */
    public function testDirectSubsidizedProductTransactionRecordsFullPriceAndDebitsRequesterShare(): void
    {
        $fundProvider = $this->setupFundProvider();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 100], $provider->identity);
        $voucher = $this->setupVoucher($fundProvider, 70);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'subsidy', amount: 30)]);

        $transaction = $this->makeProviderVoucherTransaction(
            $voucher,
            $provider,
            ['product_id' => $product->id],
            $provider->identity,
        );

        $this->assertSame(currency_format(100), $transaction->amount);
        $this->assertSame('100.00', $transaction->product_price);
        $this->assertSame(currency_format(70), $transaction->amount_voucher);
        $this->assertVoucherBalance($voucher, amount: 70, spent: 70, available: 0);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertProviderProductVisibilityOnWebshop(FundProvider $fundProvider): void
    {
        $implementation = $fundProvider->fund->getImplementation();
        $product = $this->apiMakeProduct($fundProvider->organization, [], $fundProvider->organization->identity);

        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: false);
        $this->assertWebshopProductsListVisibility($implementation, $product, false);

        $this->updateFundProvider($fundProvider, budget: true);
        $this->assertWebshopProductsListVisibility($implementation, $product, false);

        $this->updateFundProvider($fundProvider, products: true);
        $this->assertWebshopProductsListVisibility($implementation, $product, true);

        $this->updateFundProvider($fundProvider, products: false, enable: [$this->productData($product->id, 'budget')]);
        $this->assertWebshopProductsListVisibility($implementation, $product, true);

        $this->updateFundProvider($fundProvider, state: 'rejected');
        $this->assertWebshopProductsListVisibility($implementation, $product, false);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->assertWebshopProductsListVisibility($implementation, $product, true);

        $this->updateFundProvider($fundProvider, disable: [$product->id]);
        $this->assertWebshopProductsListVisibility($implementation, $product, false);

        $this->apiDeleteProduct($fundProvider->organization, $product, $fundProvider->organization->identity);
    }

    /**
     * @return FundProvider
     */
    protected function setupFundProvider(): FundProvider
    {
        // make test organizations
        $organizationSponsor = $this->apiMakeOrganization([], $this->makeIdentity($this->makeUniqueEmail()));
        $organizationProvider = $this->apiMakeOrganization([], $this->makeIdentity($this->makeUniqueEmail()));

        // make a test product, implementation and fund
        $fund = $this->apiMakeFund($organizationSponsor, [], $organizationSponsor->identity);

        // setup fund and assign the implementation
        $this->activateFundAndSetImplementation($fund, Implementation::create([
            'name' => $this->faker->text(20),
            'key' => $this->faker->uuid(),
        ]));

        // apply provider to the fund
        return $this->apiApplyProviderToFund($organizationProvider, $fund, $organizationProvider->identity);
    }

    /**
     * @param FundProvider $fundProvider
     * @param float $amount
     * @return Voucher
     */
    protected function setupVoucher(FundProvider $fundProvider, float $amount = 10): Voucher
    {
        return $this->apiMakeVoucherAsSponsor($fundProvider->fund->organization, $fundProvider->fund, [
            'assign_by_type' => 'email',
            'email' => $this->makeIdentity($this->makeUniqueEmail())->email,
            'amount' => $amount,
        ], $fundProvider->fund->organization->identity);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertProviderVoucherVisibilityOnMeApp(FundProvider $fundProvider): void
    {
        $voucher = $this->setupVoucher($fundProvider);

        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: false);
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, false);

        $this->updateFundProvider($fundProvider, products: true);
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, false);

        $this->updateFundProvider($fundProvider, budget: true);
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, true);

        $this->updateFundProvider($fundProvider, products: false);
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, true);

        $this->updateFundProvider($fundProvider, state: 'rejected');
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, false);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->assertMeAppProviderVoucherAccess($voucher, $fundProvider->organization, true);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertProviderVoucherProductsVisibilityOnMeApp(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [], $fundProvider->organization->identity);

        $voucher = $this->apiMakeVoucherAsSponsor($fundProvider->fund->organization, $fundProvider->fund, [
            'assign_by_type' => 'email',
            'email' => $this->makeIdentity($this->makeUniqueEmail())->email,
        ], $fundProvider->fund->organization->identity);

        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: false);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, false);

        $this->updateFundProvider($fundProvider, budget: true);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, false);

        $this->updateFundProvider($fundProvider, products: true);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, true);

        $this->updateFundProvider($fundProvider, products: false);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, false);

        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget')]);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, true);

        $this->updateFundProvider($fundProvider, state: 'rejected');
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, false);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, true);

        $this->updateFundProvider($fundProvider, disable: [$product->id]);
        $this->assertMeAppProviderVoucherProductsAccess($voucher, $fundProvider->organization, $product, false);

        $this->apiDeleteProduct($fundProvider->organization, $product, $fundProvider->organization->identity);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertProviderVoucherProductVouchersVisibilityOnMeApp(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [], $fundProvider->organization->identity);

        $voucher = $this->apiMakeVoucherAsSponsor($fundProvider->fund->organization, $fundProvider->fund, [
            'assign_by_type' => 'email',
            'email' => $this->makeIdentity($this->makeUniqueEmail())->email,
        ], $fundProvider->fund->organization->identity);

        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: true);
        $reservation = $this->makeProductReservation($voucher, $product, assertSuccess: true);

        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: false, disable: [$product->id]);
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, false);

        $this->updateFundProvider($fundProvider, budget: true);
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, false);

        $this->updateFundProvider($fundProvider, budget: true, products: true);
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, true);

        $this->updateFundProvider($fundProvider, products: false, enable: [$this->productData($product->id, 'budget')]);
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, true);

        $this->updateFundProvider($fundProvider, state: 'rejected');
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, false);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, true);

        $this->updateFundProvider($fundProvider, budget: true, products: false, disable: [$product->id]);
        $this->assertMeAppProviderVoucherProductVouchersAccess($reservation, false);

        $this->cancelProductReservation($reservation);
        $this->apiDeleteProduct($fundProvider->organization, $product, $fundProvider->organization->identity);
    }

    /**
     * @param FundProvider $fundProvider
     * @throws Throwable
     * @return void
     */
    protected function assertReservationLimitsOnWebshop(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [], $fundProvider->organization->identity);

        $voucher = $this->apiMakeVoucherAsSponsor($fundProvider->fund->organization, $fundProvider->fund, [
            'assign_by_type' => 'email',
            'email' => $this->makeIdentity($this->makeUniqueEmail())->email,
        ], $fundProvider->fund->organization->identity);

        // assert product without limits
        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [$this->productData($product->id, 'budget')]);

        $reservation1 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $reservation2 = $this->makeProductReservation($voucher, $product, assertSuccess: true);

        // assert total limits are respected
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', 2)]);
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);
        $this->cancelProductReservation($reservation1);
        $this->cancelProductReservation($reservation2);

        // assert that new reservations are allowed only after 1h from 2 canceled reservations
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);
        $this->travelTo(now()->addHour()->addMinute());
        $this->makeProductReservation($voucher, $product, assertSuccess: true);

        // assert increasing total limits but keeping the identity limit at one still caps the limit at 1
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', 2, 1)]);
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);

        // assert increasing limit_per_identity to 2 raises the cap to 2
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', 2, 2)]);

        $reservation3 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);

        // assert canceling the latest reservation allows for a new one
        $this->cancelProductReservation($reservation3);
        $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);

        // assert that at least 3 new reservations can be made when limits are set to unlimited
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget', totalUnlimited: true, identityUnlimited: true)]);

        $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->makeProductReservation($voucher, $product, assertSuccess: true);

        $otherVoucher = $this->makeTestVoucher($fundProvider->fund, $voucher->identity, amount: 100);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fundProvider->fund);

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$otherVoucher->id])
            ->assertJsonCount(1, 'data.vouchers')
            ->assertJsonPath('data.vouchers.0.id', $otherVoucher->id);

        $fields = [
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'first_name' => 'Ada',
            'last_name' => 'Dijk',
        ];

        $this
            ->apiValidateReservationFieldsRequest([...$fields, 'voucher_id' => $otherVoucher->id], $headers)
            ->assertSuccessful();

        $limitError = ['product_id' => __('validation.product_reservation.reservations_limit_reached', ['count' => 4])];

        $this
            ->apiValidateReservationFieldsRequest($fields, $headers)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors($limitError);

        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: $limitError);

        $this->apiDeleteProduct($fundProvider->organization, $product, $fundProvider->organization->identity);
        $this->travelBack();
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertReservationsAreLimitedByVoucherBalanceForBudgetProductsOnWebshop(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [
            'price' => 5,
        ], $fundProvider->organization->identity);

        $voucher = $this->setupVoucher($fundProvider);

        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
        $this->assertSame(currency_format(5), $product->price);

        // assert product can be reserved as long as the voucher has enough funds and then fail after the balance is exceeded
        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [$this->productData($product->id, 'budget')]);

        // assert 4 reservations succeed since they are within the balance
        $reservation1 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 5, available: 5);
        $reservation2 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 10, available: 0);

        // assert product can no longer be reserver by the $voucher since the balance is exhausted
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);

        // assert both reservations can be canceled and the voucher balance is restored
        $this->cancelProductReservation($reservation1);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 5, available: 5);
        $this->cancelProductReservation($reservation2);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertReservationsAreLimitedByVoucherBalanceForSubsidyProductsOnWebshop(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [
            'price' => 5,
        ], $fundProvider->organization->identity);

        $voucher = $this->setupVoucher($fundProvider);

        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
        $this->assertSame(currency_format(5), $product->price);

        // assert product can be reserved as long as the voucher has enough funds and then fail after the balance is exceeded
        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'subsidy', amount: 2.5)]);

        // assert 4 reservations succeed and the voucher balance is reduced
        $reservation1 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 2.5, available: 7.5);
        $reservation2 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 5, available: 5);
        $reservation3 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 7.5, available: 2.5);
        $reservation4 = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 10, available: 0);

        // assert product can no longer be reserver by the $voucher since the balance is exhausted
        $this->makeProductReservation($voucher, $product, assertSuccess: false, assertErrors: ['product_id']);

        // assert all 4 reservations can be canceled and the voucher balance is restored
        $this->cancelProductReservation($reservation1);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 7.5, available: 2.5);
        $this->cancelProductReservation($reservation2);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 5, available: 5);
        $this->cancelProductReservation($reservation3);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 2.5, available: 7.5);
        $this->cancelProductReservation($reservation4);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertReservationsAreLimitedByExpirationDateOnWebshop(FundProvider $fundProvider): void
    {
        $product1 = $this->apiMakeProduct($fundProvider->organization, ['price' => 5], $fundProvider->organization->identity);
        $product2 = $this->apiMakeProduct($fundProvider->organization, ['price' => 5], $fundProvider->organization->identity);

        $voucher = $this->setupVoucher($fundProvider, 20);
        $expireAt = Carbon::now()->addDays(7);
        $implementation = $fundProvider->fund->getImplementation();

        // assert voucher balance and products prices
        $this->assertVoucherBalance($voucher, amount: 20, spent: 0, available: 20);
        $this->assertSame(currency_format(5), $product1->price);
        $this->assertSame(currency_format(5), $product2->price);

        // assert product can be reserved as long as the voucher has enough funds and then fail after the balance is exceeded
        $this->updateFundProvider($fundProvider, state: 'accepted', budget: false, products: false);
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product1->id, 'budget')]);
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product2->id, 'subsidy', amount: 2.5)]);

        // assert product reservations succeed and the voucher balance is reduced
        $this->makeProductReservation($voucher, $product1, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 20, spent: 5, available: 15);
        $this->makeProductReservation($voucher, $product2, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 20, spent: 7.5, available: 12.5);

        // assert products are visible and reservable
        $this->assertWebshopProductsListVisibility($implementation, $product1, true);
        $this->assertWebshopProductsListVisibility($implementation, $product2, true);

        // set product expiration date in 7 days
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product1->id, 'budget', expireAt: $expireAt)]);
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product2->id, 'subsidy', amount: 2.5, expireAt: $expireAt)]);

        // move to the next day after the product's expiration date and execute expiration:check command
        $this->travelTo($expireAt->clone()->addDay());
        $this->artisan('forus.action.expiration:check');

        // assert the products are no longer visible or reservable
        $this->assertWebshopProductsListVisibility($implementation, $product1, false);
        $this->assertWebshopProductsListVisibility($implementation, $product2, false);
        $this->makeProductReservation($voucher, $product1, assertSuccess: false, assertErrors: ['product_id']);
        $this->makeProductReservation($voucher, $product2, assertSuccess: false, assertErrors: ['product_id']);

        // approve all provider's products
        $this->updateFundProvider($fundProvider, products: true);

        // assert the products are now available since all products are now available and the product
        $this->assertWebshopProductsListVisibility($implementation, $product1, true);
        $this->assertWebshopProductsListVisibility($implementation, $product2, true);
        $this->makeProductReservation($voucher, $product1, assertSuccess: true);
        $this->makeProductReservation($voucher, $product2, assertSuccess: true);

        // remove products approval
        $this->updateFundProvider($fundProvider, products: false);

        // assert the products are no longer visible or reservable
        $this->assertWebshopProductsListVisibility($implementation, $product1, false);
        $this->assertWebshopProductsListVisibility($implementation, $product2, false);
        $this->makeProductReservation($voucher, $product1, assertSuccess: false, assertErrors: ['product_id']);
        $this->makeProductReservation($voucher, $product2, assertSuccess: false, assertErrors: ['product_id']);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertReservationTransactionAmountForBudgetProduct(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [
            'price' => 5,
        ], $fundProvider->organization->identity);

        $voucher = $this->setupVoucher($fundProvider);

        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
        $this->assertSame(currency_format(5), $product->price);

        // assert product can be reserved as long as the voucher has enough funds and then fail after the balance is exceeded
        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'budget')]);

        // assert 4 reservations succeed and the voucher balance is reduced
        $reservation = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 5, available: 5);

        $this->assertSame(currency_format(5), $reservation->amount);
        $this->assertSame(null, $reservation->amount_voucher);
    }

    /**
     * @param FundProvider $fundProvider
     * @return void
     */
    protected function assertReservationTransactionAmountForSubsidyProduct(FundProvider $fundProvider): void
    {
        $product = $this->apiMakeProduct($fundProvider->organization, [
            'price' => 5,
        ], $fundProvider->organization->identity);

        $voucher = $this->setupVoucher($fundProvider);

        $this->assertVoucherBalance($voucher, amount: 10, spent: 0, available: 10);
        $this->assertSame(currency_format(5), $product->price);

        $this->updateFundProvider($fundProvider, state: 'accepted');
        $this->updateFundProvider($fundProvider, enable: [$this->productData($product->id, 'subsidy', amount: 2)]);

        $reservation = $this->makeProductReservation($voucher, $product, assertSuccess: true);
        $this->assertSame(currency_format(5), $reservation->amount);
        $this->assertSame(currency_format(3), $reservation->amount_voucher);
        $this->assertVoucherBalance($voucher, amount: 10, spent: 3, available: 7);

        $this
            ->apiAcceptProductReservationByProviderRequest($reservation, $fundProvider->organization->identity)
            ->assertSuccessful();

        $transaction = $reservation->refresh()->voucher_transaction;

        $this->assertSame(currency_format(5), $transaction->amount);
        $this->assertSame(currency_format(3), $transaction->amount_voucher);
        $this->assertVoucherBalance($voucher->refresh(), amount: 10, spent: 3, available: 7);
    }

    /**
     * @param Implementation $implementation
     * @param Product $product
     * @param bool $visible
     * @return void
     */
    protected function assertWebshopProductsListVisibility(
        Implementation $implementation,
        Product $product,
        bool $visible
    ): void {
        $response = $this
            ->getJson('/api/v1/platform/products?per_page=100', ['client-key' => $implementation->key])
            ->assertSuccessful();

        // Extract all returned IDs
        $ids = array_map(fn (array $item) => $item['id'], $response->json('data'));

        if ($visible) {
            $this->assertContains($product->id, $ids, "Expected product ID $product->id to be visible, but it was not.");
        } else {
            $this->assertNotContains($product->id, $ids, "Expected product ID $product->id to be hidden, but it was returned.");
        }
    }

    /**
     * @param Voucher $voucher
     * @param Organization $organization
     * @param bool $accessible
     * @return void
     */
    protected function assertMeAppProviderVoucherAccess(Voucher $voucher, Organization $organization, bool $accessible): void
    {
        $response = $this->apiMeAppVoucherAsProviderRequest($voucher, $organization->identity);

        if ($accessible) {
            $response->assertJsonPath('data.address', $voucher->address);
        } else {
            $response->assertForbidden();
        }
    }

    /**
     * @param Voucher $voucher
     * @param Organization $organization
     * @param Product $product
     * @param bool $accessible
     * @return void
     */
    protected function assertMeAppProviderVoucherProductsAccess(
        Voucher $voucher,
        Organization $organization,
        Product $product,
        bool $accessible,
    ): void {
        $response = $this->apiMeAppVoucherProductsAsProviderRequest($voucher, $organization->identity);

        if ($accessible) {
            $response
                ->assertSuccessful()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $product->id);
        } else {
            $response->assertForbidden();
        }
    }

    /**
     * @param ProductReservation $reservation
     * @param bool $accessible
     * @return void
     */
    protected function assertMeAppProviderVoucherProductVouchersAccess(
        ProductReservation $reservation,
        bool $accessible,
    ): void {
        $response = $this->apiMeAppVoucherProductVouchersAsProviderRequest(
            $reservation->voucher,
            $reservation->product->organization,
            $reservation->product->organization->identity,
        );

        if ($accessible) {
            $response
                ->assertSuccessful()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.address', $reservation->product_voucher->address);
        } else {
            $response
                ->assertSuccessful()
                ->assertJsonCount(0, 'data');
        }
    }

    /**
     * @param FundProvider $fundProvider
     * @param string|null $state
     * @param bool|null $budget
     * @param bool|null $products
     * @param array|null $enable
     * @param array|null $disable
     * @return void
     */
    protected function updateFundProvider(
        FundProvider $fundProvider,
        ?string $state = null,
        ?bool $budget = null,
        ?bool $products = null,
        ?array $enable = null,
        ?array $disable = null,
    ): void {
        $this->apiUpdateFundProvider($fundProvider->fund->organization, $fundProvider, [
            ...$state !== null ? ['state' => $state] : [],
            ...$budget !== null ? ['allow_budget' => $budget] : [],
            ...$products !== null ? ['allow_products' => $products] : [],
            ...$enable !== null ? ['enable_products' => $enable] : [],
            ...$disable !== null ? ['disable_products' => $disable] : [],
        ], $fundProvider->fund->organization->identity);
    }

    /**
     * @param Fund $fund
     * @param Implementation $implementation
     * @return void
     */
    protected function activateFundAndSetImplementation(Fund $fund, Implementation $implementation): void
    {
        $fund->update([
            'state' => 'active',
        ]);

        $fund->fund_config()->first()->forceFill([
            'is_configured' => true,
            'implementation_id' => $implementation->id,
        ])->save();

        $fund->getOrCreateTopUp()->transactions()->create([
            'amount' => '100000',
        ]);
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param bool $assertSuccess
     * @param array|null $assertErrors
     * @return ProductReservation|null
     */
    protected function makeProductReservation(
        Voucher $voucher,
        Product $product,
        bool $assertSuccess,
        ?array $assertErrors = null,
    ): ?ProductReservation {
        $response = $this->apiMakeProductReservationRequest([
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'first_name' => $this->faker->firstName(),
            'last_name' => $this->faker->lastName(),
        ], $voucher->identity);

        if ($assertSuccess) {
            return ProductReservation::findOrFail($response->assertSuccessful()->json('data.id'));
        }

        if (!$assertErrors) {
            $response->assertForbidden();
        } else {
            $response->assertJsonValidationErrors($assertErrors);
        }

        return null;
    }

    /**
     * @param ProductReservation $reservation
     * @return ProductReservation
     */
    protected function cancelProductReservation(ProductReservation $reservation): ProductReservation
    {
        return $this->apiCancelProductReservation($reservation, $reservation->voucher->identity);
    }

    /**
     * @param int $id
     * @param string|null $type
     * @param int|null $total
     * @param int|null $identity
     * @param float|null $amount
     * @param bool|null $totalUnlimited
     * @param bool|null $identityUnlimited
     * @param Carbon|null $expireAt
     * @return array
     */
    protected function productData(
        int $id,
        string $type = null,
        ?int $total = null,
        ?int $identity = null,
        ?float $amount = null,
        ?bool $totalUnlimited = null,
        ?bool $identityUnlimited = null,
        ?Carbon $expireAt = null,
    ): array {
        return [
            'id' => $id,
            'payment_type' => $type,
            ...$total !== null ? ['limit_total' => $total] : [],
            ...$identity !== null ? ['limit_per_identity' => $identity] : [],
            ...$amount !== null ? ['amount' => currency_format($amount)] : [],
            ...$totalUnlimited !== null ? ['limit_total_unlimited' => $totalUnlimited] : [],
            ...$identityUnlimited !== null ? ['limit_per_identity_unlimited' => $identityUnlimited] : [],
            ...$expireAt !== null ? ['expire_at' => $expireAt->format('Y-m-d')] : [],
        ];
    }

    /**
     * @param Voucher $voucher
     * @param string $amount
     * @param string $spent
     * @param string $available
     * @return void
     */
    protected function assertVoucherBalance(Voucher $voucher, string $amount, string $spent, string $available): void
    {
        $this->assertSame($voucher->amount, currency_format($amount));
        $this->assertSame($voucher->amount_spent, currency_format($spent));
        $this->assertSame($voucher->amount_available, currency_format($available));
    }

    /**
     * @param FundProvider $fundProvider
     * @return Product
     */
    private function approveExternalProduct(FundProvider $fundProvider): Product
    {
        $fundProvider->fund->fund_config->forceFill(['show_payment_source' => true])->save();
        $provider = $fundProvider->organization;
        $product = $this->apiMakeProduct($provider, ['price' => 25], $provider->identity);
        $offer = [...$this->productData($product->id, 'budget'), 'payment_source' => 'external'];

        $this->updateFundProvider($fundProvider, state: 'accepted', enable: [$offer]);

        return $product;
    }
}
