<?php

namespace Tests\Feature;

use App\Events\ProductReservations\ProductReservationCreated;
use App\Events\Products\ProductReserved;
use App\Events\Products\ProductSoldOut;
use App\Events\ReservationExtraPayments\ReservationExtraPaymentCreated;
use App\Models\Enums\WebshopWalletMode;
use App\Models\FundProductLimit;
use App\Models\FundProvider;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationExtraPayment;
use App\Models\ReservationExtraPaymentRefund;
use App\Models\ReservationField;
use App\Models\Voucher;
use App\Scopes\Builders\ProductSubQuery;
use App\Services\MollieService\Exceptions\MollieException;
use App\Services\MollieService\Interfaces\MollieServiceInterface;
use App\Services\MollieService\Objects\Payment;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Traits\MakesMollieConnection;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFundProductLimits;
use Tests\Traits\MakesTestFundProviders;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesTestProducts;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\TestsReservations;
use Throwable;

class MollieExtraPaymentsTest extends TestCase
{
    use WithFaker;
    use MakesTestFunds;
    use MakesTestProducts;
    use TestsReservations;
    use MakesTestVouchers;
    use DatabaseTransactions;
    use MakesMollieConnection;
    use MakesTestOrganizations;
    use MakesTestFundProviders;
    use MakesTestVoucherPasses;
    use MakesProductReservations;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testOnboardingAccount(): void
    {
        $provider = $this->prepareFundProvider()->organization;
        $connection = $this->createPendingMollieConnection($provider, false);

        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testConnectExistingAccount(): void
    {
        $provider = $this->prepareFundProvider()->organization;
        $connection = $this->createPendingMollieConnection($provider);

        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProvidersWithoutConnectionCantUseExtraPayments(): void
    {
        $provider = $this->prepareFundProvider()->organization;

        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($provider->identity));
        $response = $this->getJson("/api/v1/platform/organizations/$provider->id/mollie-connection", $apiHeaders);

        $response->assertSuccessful();
        $response->assertJsonIsArray('data');
        $response->assertJsonCount(0, 'data');

        $this->assertFalse(
            $provider->canReceiveExtraPayments(),
            "Failed to assert that providers without mollie connection can't receive extra payments.",
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProvidersWithActiveConnectionButDisallowedExtraPayments(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;
        $organization = $fund->organization;

        $this->createPendingMollieConnection($provider);

        $response = $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/funds/$fund->id/providers/$fundProvider->id",
            [ 'allow_extra_payments' => false ],
            $this->makeApiHeaders($this->makeIdentityProxy($organization->identity))
        );

        $response->assertSuccessful();
        $response->assertJsonFragment(['allow_extra_payments' => false]);
        $provider->refresh();

        $this->assertAccessToActiveMollieConnectionEndpoint($provider, true);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProvidersWithActiveConnectionAndAllowedExtraPayments(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;
        $organization = $fund->organization;

        $connection = $this->createPendingMollieConnection($provider);
        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($organization->identity));

        $response = $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/funds/$fund->id/providers/$fundProvider->id",
            [ 'allow_extra_payments' => true ],
            $apiHeaders,
        );

        $response->assertSuccessful();
        $response->assertJsonFragment(['allow_extra_payments' => true]);
        $provider->refresh();

        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);
        $this->assertAccessToActiveMollieConnectionEndpoint($provider, false);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentReservationSuccess(): void
    {
        $reservation = $this->makeReservation();
        $this->payExtraPayment($reservation);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentReservationEmptyVoucherSuccess(): void
    {
        $reservation = $this->makeReservation(emptyVoucher: true, amountLimit: 5);
        $this->assertSame('0.00', currency_format($reservation->product_voucher->amount));
        $this->assertSame('10.00', $reservation->amount_extra);
        $this->payExtraPayment($reservation);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedReservationCheckoutRequiresCurrentAccess(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $fund = $fundProvider->fund;
        $provider = $fundProvider->organization;
        $this->setupMollieConnection($provider);

        $fund
            ->getImplementation()
            ->forceFill(['webshop_reservation_mode' => WebshopWalletMode::BothPassesPrimary])
            ->save();

        $fundProvider->update(['allow_extra_payments_full' => false]);

        $owner = $this->makeIdentity();
        $recipient = $this->makeIdentity();
        $headers = $this->makeWebshopHeaders($recipient, $fund);
        $pass = $this->makeTestVoucherPass($fund->organization, $owner, $recipient);
        $pass->explicit_funds()->attach($fund);

        $voucher = $this->makeTestVoucher($fund, $owner, amount: 5);
        $product = $this->makeTestProductForReservation($provider, 10);

        $fields = [
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'pass_id' => $pass->id,
            'first_name' => 'Ada',
            'last_name' => 'Dijk',
        ];

        $payment = new Payment([
            'id' => 'payment_shared',
            'status' => ReservationExtraPayment::STATE_OPEN,
            'method' => MollieServiceInterface::PAYMENT_METHOD_IDEAL,
            'expires_at' => now()->addMinutes(15),
            'checkout_url' => 'https://example.test/checkout/shared',
        ]);

        $mollie = Mockery::mock(MollieServiceInterface::class);

        $mollie
            ->shouldReceive('createPayment')
            ->once()
            ->with(Mockery::any(), Mockery::subset(['amount' => 9.90, 'currency' => 'EUR']))
            ->andReturn($payment);

        $mollie->shouldReceive('getPayment')->once()->with($payment->id)->andReturn($payment);
        $this->app->bind('mollie_service', fn () => $mollie);

        $options = fn () => $this->apiGetReservationOptionsRequest($product->id, $headers)->assertOk();

        $quote = $options()
            ->assertJsonPath('data.passes.0.voucher_ids', [$voucher->id])
            ->assertJsonPath('data.vouchers.0.quote.amount_voucher', '5.00')
            ->assertJsonPath('data.vouchers.0.quote.amount_extra', '5.00')
            ->json('data.vouchers.0.quote');

        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $voucher->update(['amount' => '0.09']);
        $options()->assertJsonPath('data.vouchers', [])->assertJsonPath('data.passes', []);

        $voucher->update(['amount' => '0.10']);
        $this->assertBookingRejectedOnUnusedVoucher($voucher, [...$fields, 'quote' => $quote], $headers, 'quote');
        $mollie->shouldNotHaveReceived('createPayment');

        $current = $options()
            ->assertJsonPath('data.passes.0.id', $pass->id)
            ->assertJsonPath('data.passes.0.voucher_ids', [$voucher->id])
            ->assertJsonPath('data.vouchers.0.quote.price_user', '10.00')
            ->assertJsonPath('data.vouchers.0.quote.amount_voucher', '0.10')
            ->assertJsonPath('data.vouchers.0.quote.amount_extra', '9.90')
            ->json('data.vouchers.0.quote');

        $response = $this
            ->apiStoreProductReservationRequest([...$fields, 'quote' => $current], $headers)
            ->assertSuccessful()
            ->assertJsonPath('checkout_url', $payment->checkout_url);

        $reservation = $voucher->product_reservations()->withTrashed()->sole();

        $this->assertSame($reservation->id, $response->json('id'));
        $this->assertTrue($reservation->isWaiting());
        $this->assertSame($recipient->id, $reservation->created_by_identity_id);
        $this->assertSame($pass->id, $reservation->voucher_pass_id);
        $this->assertSame($owner->id, $reservation->product_voucher->identity_id);
        $this->assertSame('0.10', currency_format($reservation->amount));
        $this->assertNull($reservation->amount_voucher);
        $this->assertSame('9.90', $reservation->amount_extra);
        $this->assertSame('9.90', $reservation->extra_payment->amount);
        $this->assertSame('0.00', $voucher->fresh()->amount_available);

        $this
            ->apiResumeWebshopReservationPayment($reservation, $headers)
            ->assertOk()
            ->assertJsonPath('url', $payment->checkout_url);

        $mollie
            ->shouldReceive('getPayment')
            ->once()
            ->with($payment->id)
            ->andReturnUsing(function () use ($pass, $owner, $payment) {
                $pass->update(['target_identity_id' => $owner->id]);

                return $payment;
            });

        $this
            ->apiResumeWebshopReservationPayment($reservation, $headers)
            ->assertForbidden()
            ->assertJsonMissingPath('url');

        $this->assertSame($owner->id, $pass->refresh()->target_identity_id);

        $this->apiResumeWebshopReservationPayment($reservation, $headers)->assertForbidden();

        $this->assertSame($reservation->id, $voucher->product_reservations()->withTrashed()->sole()->id);
        $this->assertSame($payment->id, $reservation->extra_payment()->withTrashed()->sole()->payment_id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationBlocksRetryAndHidesCountdownUntilMolliePaymentIsReady(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;

        $this->setupMollieConnection($provider);
        $fundProvider->update(['allow_extra_payments_full' => true]);

        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 5);

        $product = $this->makeTestProduct($provider, attributes: [
            'total_amount' => 2,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
            'reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_YES,
        ]);

        $fundProvider->fund_provider_products()->create([
            'product_id' => $product->id,
            'payment_type' => 'budget',
            'limit_total' => 2,
            'limit_per_identity' => 2,
        ]);

        $events = [];
        $providerEvents = [];

        Event::listen(function (ProductReserved $event) use (&$providerEvents): void {
            $providerEvents[] = [$event::class, $event->getVoucher()->id];
        });

        Event::listen(function (ProductSoldOut $event) use (&$providerEvents): void {
            $providerEvents[] = [$event::class, $event->getProduct()->id];
        });

        Event::listen(function (ProductReservationCreated $event) use (&$events): void {
            $events[] = [$event::class, $event->getProductReservation()->id];
        });

        Event::listen(function (ReservationExtraPaymentCreated $event) use (&$events): void {
            $events[] = [$event::class, $event->getReservationExtraPayment()->id];
        });

        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id]);

        $reservation = $voucher->reserveProduct($product, hasExtraPayment: true);
        $child = $reservation->product_voucher;

        $this->assertTrue($reservation->refresh()->isWaiting());
        $this->assertSame('5.00', currency_format($reservation->amount));
        $this->assertSame('5.00', $reservation->amount_extra);
        $this->assertNull($reservation->amount_voucher);
        $this->assertNull($reservation->extra_payment);
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertGreaterThan(0, $reservation->expiresIn());
        $this->assertSame('5.00', currency_format($child->amount));
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertTrue($product->reservationExtraPaymentsEnabled($fund, '0.00'));
        $this->assertFalse($child->transactions()->exists());
        $this->assertFalse($voucher->transactions()->exists());

        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [])
            ->assertJsonPath('data.vouchers', []);

        $this
            ->makeReservationGetRequest($reservation)
            ->assertOk()
            ->assertJsonPath('data.can_pay_extra', false)
            ->assertJsonStructure(['data' => ['extra_payment_expires_in']])
            ->assertJsonPath('data.extra_payment_expires_in', null);

        $before = $reservation->refresh()->getAttributes();

        $this
            ->makeReservationStoreRequest($voucher, $product)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors([
                'product_id' => __('validation.product_reservation.reservations_has_unpaid_extra'),
            ]);

        /** @var Product $stats */
        $stats = ProductSubQuery::appendReservationStats(
            ['voucher_id' => $voucher->id],
            Product::query()->whereKey($product->id),
        )->sole();

        $this->assertSame($before, $voucher->product_reservations()->withTrashed()->sole()->getAttributes());
        $this->assertSame($child->id, $voucher->product_vouchers()->sole()->id);
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
        $this->assertFalse($reservation->extra_payment()->withTrashed()->exists());
        $this->assertFalse($child->transactions()->exists());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame(1, $stats['stock_amount']);
        $this->assertSame(1, $stats['limit_total_available']);
        $this->assertSame(1, $stats['limit_identity_available']);
        $this->assertSame([], $events);

        $otherVoucher = $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 5);
        $lastReservation = $otherVoucher->reserveProduct($product, hasExtraPayment: true);

        $this->assertTrue($product->fresh()->sold_out);
        $this->assertSame([], $providerEvents);

        $payment = $reservation->createExtraPayment($fund->fund_config->implementation);
        $extra = $reservation->extra_payment()->sole();

        $this->assertNotNull($payment);
        $this->assertNotEmpty($extra->payment_id);
        $this->assertSame($payment->id, $extra->payment_id);
        $this->assertSame(ReservationExtraPayment::STATE_OPEN, $extra->state);
        $this->assertSame('5.00', $extra->amount);

        $this->assertSame([
            [ProductReservationCreated::class, $reservation->id],
            [ReservationExtraPaymentCreated::class, $extra->id],
        ], $events);
        $this->assertSame([[ProductReserved::class, $child->id]], $providerEvents);

        $this->assertTrue($reservation->refresh()->isWaiting());
        $this->assertSame($child->id, $reservation->product_voucher->id);
        $this->assertSame('5.00', currency_format($reservation->product_voucher->amount));
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
        $this->assertFalse($child->transactions()->exists());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame(2, $product->countReserved());
        $this->assertSame(0, $product->countSold());

        $lastReservation->createExtraPayment($fund->fund_config->implementation);

        $this->assertEqualsCanonicalizing([
            [ProductReserved::class, $child->id],
            [ProductSoldOut::class, $product->id],
            [ProductReserved::class, $lastReservation->product_voucher->id],
        ], $providerEvents);

        $this->payExtraPayment($lastReservation);
        $lastReservation->acceptProvider();
        $this->assertCount(3, $providerEvents);

        $this->freezeSecond();
        $extra->update(['expires_at' => now()->addSeconds(31)]);

        $this
            ->makeReservationGetRequest($reservation)
            ->assertOk()
            ->assertJsonPath('data.extra_payment_expires_in', 31)
            ->assertJsonPath('data.can_pay_extra', true);

        $this->travel(1)->second();

        $this
            ->makeReservationGetRequest($reservation)
            ->assertOk()
            ->assertJsonPath('data.extra_payment_expires_in', 30)
            ->assertJsonPath('data.can_pay_extra', false);

        $this->travel(31)->seconds();

        $this
            ->makeReservationGetRequest($reservation)
            ->assertOk()
            ->assertJsonPath('data.can_pay_extra', false)
            ->assertJsonStructure(['data' => ['extra_payment_expires_in']])
            ->assertJsonPath('data.extra_payment_expires_in', null);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFailedPaymentSetupReleasesTheReservationHold(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;

        $this->setupMollieConnection($provider);

        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 5);

        $product = $this->makeTestProduct($provider, attributes: [
            'total_amount' => 1,
            'reservation_fields_enabled' => true,
            'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
            'reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_YES,
        ]);

        $proof = $this->makeReservationFileField($provider, 'Proof', ReservationField::FILLABLE_BY_REQUESTER, true);
        $upload = $this->apiUploadProductReservationCustomFieldFile($voucher->identity);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $fields = [
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'first_name' => 'Ada',
            'last_name' => 'Dijk',
            'custom_fields' => [$proof->id => [$upload->uid]],
        ];

        $fundProvider->fund_provider_products()->create([
            'product_id' => $product->id,
            'payment_type' => 'budget',
            'limit_total' => 1,
            'limit_per_identity' => 1,
        ]);

        $events = [];
        $hold = null;
        $mollie = Mockery::mock(MollieServiceInterface::class);

        Event::listen(function (
            ProductReservationCreated|ReservationExtraPaymentCreated|ProductReserved|ProductSoldOut $event
        ) use (&$events): void {
            $events[] = $event::class;
        });

        $mollie
            ->shouldReceive('createPayment')
            ->once()
            ->andReturnUsing(function () use ($voucher, $product, &$hold) {
                $reservation = $voucher->product_reservations()->sole();

                $hold = [
                    'id' => $reservation->id,
                    'state' => $reservation->state,
                    'proof' => $reservation->custom_fields->sole()->files->sole()->uid,
                    'child_amount' => currency_format($reservation->product_voucher->amount),
                    'balance' => $voucher->fresh()->amount_available,
                    'stock' => $product->fresh()->stock_amount,
                ];

                throw new MollieException('Payment setup failed.');
            });

        $this->app->bind('mollie_service', fn () => $mollie);

        $this->apiStoreProductReservationRequest($fields, $headers)->assertStatus(503);

        $failed = $voucher->product_reservations()->withTrashed()->sole();

        $this->assertSame([
            'id' => $failed->id,
            'state' => ProductReservation::STATE_WAITING,
            'proof' => $upload->uid,
            'child_amount' => '5.00',
            'balance' => '0.00',
            'stock' => 0,
        ], $hold);

        $this->assertSoftDeleted($failed);
        $this->assertSame(ProductReservation::STATE_CANCELED_PAYMENT_EXPIRED, $failed->state);
        $this->assertNull($failed->voucher_transaction_id);
        $this->assertFalse($failed->extra_payment()->withTrashed()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertFalse($product->voucher_transactions()->exists());
        $this->assertSame('5.00', $voucher->fresh()->amount_available);
        $this->assertSame([], $events);

        /** @var Product $stats */
        $stats = ProductSubQuery::appendReservationStats(
            ['voucher_id' => $voucher->id],
            Product::query()->whereKey($product->id),
        )->sole();

        $this->assertSame(0, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertFalse((bool) $product->fresh()->sold_out);
        $this->assertSame(1, $stats['stock_amount']);
        $this->assertSame(1, $stats['limit_total_available']);
        $this->assertSame(1, $stats['limit_identity_available']);

        $this->assertFalse($upload->refresh()->trashed());
        $this->assertNull($upload->fileable_id);
        $this->assertNull($upload->fileable_type);
        Storage::disk(Config::get('file.filesystem_driver', 'local'))->assertExists($upload->path);

        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentReservationWhileExtraIsPendingSuccess(): void
    {
        $reservation = $this->makeReservation(true);

        // second reservation of the same product before extra payment is paid
        $response = $this->makeReservationStoreRequest($reservation->voucher, $reservation->product);
        $response->assertUnprocessable();

        $this->payExtraPayment($reservation);

        // second reservation of the same product after the extra payment is paid
        $response = $this->makeReservationStoreRequest($reservation->voucher, $reservation->product);
        $response->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentDoubleReservationForNonFullFails(): void
    {
        $reservation = $this->makeReservation();
        $this->payExtraPayment($reservation);

        $response = $this->makeReservationStoreRequest($reservation->voucher, $reservation->product);
        $response->assertUnprocessable();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationRejectNotPaidAndNotExpired(): void
    {
        $reservation = $this->makeReservation();
        $provider = $reservation->product->organization;
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($provider->identity));

        $response = $this->postJson(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/reject",
            [],
            $headers
        );

        $response->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationRejectNotPaidAndExpired(): void
    {
        $reservation = $this->makeReservation();
        $reservation->extra_payment->update(['expires_at' => now()->subMinute()]);
        $provider = $reservation->product->organization;
        $headers = $this->makeApiHeaders($this->makeIdentityProxy($provider->identity));

        $response = $this->postJson(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/reject",
            [],
            $headers
        );

        $response->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationRejectPaid(): void
    {
        $reservation = $this->makeReservation();
        $provider = $reservation->product->organization;

        $this->payExtraPayment($reservation);

        $proxy = $this->makeIdentityProxy($provider->identity);
        $headers = $this->makeApiHeaders($proxy);

        $response = $this->postJson(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/reject",
            [],
            $headers
        );

        $response->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationRefundAndReject(): void
    {
        $reservation = $this->makeReservation();
        $provider = $reservation->product->organization;

        $this->payExtraPayment($reservation);

        $proxy = $this->makeIdentityProxy($provider->identity);
        $headers = $this->makeApiHeaders($proxy);

        $response = $this->postJson(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/extra-payments/refund",
            headers: $headers,
        );

        $response->assertSuccessful();
        $reservation->refresh();

        $this->assertTrue($reservation->extra_payment->isFullyRefunded());

        $response = $this->postJson(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/reject",
            [],
            $headers
        );

        $response->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRefundInProgressBlocksReservationAcceptance(): void
    {
        $reservation = $this->makeReservation();
        $reservation->product->update(['reservation_policy' => Product::RESERVATION_POLICY_REVIEW]);
        $provider = $reservation->product->organization->identity;

        $this->payExtraPayment($reservation);
        $this->assertTrue($reservation->isAcceptable());

        $payment = $reservation->extra_payment;
        $refund = $payment->refunds()->create([
            'state' => ReservationExtraPaymentRefund::STATE_QUEUED,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
        ]);

        $this->assertTrue($payment->hasPendingRefunds());
        $this
            ->apiGetProductReservationByProviderRequest($reservation, $provider)
            ->assertOk()
            ->assertJsonPath('data.acceptable', false);

        $this->apiAcceptProductReservationByProviderRequest($reservation, $provider)->assertForbidden();

        $refund->update(['state' => ReservationExtraPaymentRefund::STATE_PROCESSING]);
        $this->assertTrue($payment->fresh()->hasPendingRefunds());
        $this->assertThrows(
            fn () => $reservation->acceptProvider(),
            fn (HttpException $exception) => $exception->getStatusCode() === 403,
        );

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertFalse($reservation->product_voucher->transactions()->exists());

        $refund->update(['state' => ReservationExtraPaymentRefund::STATE_FAILED]);
        $this->assertTrue($reservation->acceptProvider()->isAccepted());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOnlineRefundCannotReleaseCreditAfterProviderSettlement(): void
    {
        $reservation = $this->makeReservation();
        $reservation->product->update(['reservation_policy' => Product::RESERVATION_POLICY_REVIEW]);
        $provider = $reservation->product->organization->identity;
        $payment = $reservation->extra_payment;

        Config::set('mollie.test_data.payment.amount', $payment->amount);
        Config::set('mollie.test_data.payment.amount_remaining', $payment->amount);

        $this->payExtraPayment($reservation);

        $this
            ->apiAcceptProductReservationByProviderRequest($reservation, $provider)
            ->assertOk()
            ->assertJsonPath('data.extra_payment.is_refundable', true);

        $transaction = $reservation->refresh()->voucher_transaction;
        $this->assertSame('10.00', $transaction->product_price);
        $transaction->setPaid(null, Carbon::now());

        $this
            ->apiGetProductReservationByProviderRequest($reservation, $provider)
            ->assertOk()
            ->assertJsonPath('data.extra_payment.is_refundable', false);

        $this->postJson(
            $this->apiProductReservationProviderUrl($reservation) . '/extra-payments/refund',
            headers: $this->makeApiHeaders($provider),
        )->assertForbidden();

        Config::set('mollie.test_data.payment.amount_refunded', $payment->amount);
        Config::set('mollie.test_data.payment.amount_remaining', 0);

        Config::set('mollie.test_data.refund', [
            ...Config::get('mollie.test_data.refund_sample'),
            'payment_id' => $payment->payment_id,
            'amount' => $payment->amount,
        ]);

        $this->payExtraPayment($reservation);
        $this->assertTrue($reservation->extra_payment->isFullyRefunded());
        $this->apiCancelProductReservationByProviderRequest($reservation, $provider)->assertForbidden();
        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertTrue($transaction->refresh()->isPaid());
        $this->assertSame('0.00', $reservation->voucher->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationCancelPaidByRequester(): void
    {
        $reservation = $this->makeReservation();

        $this->payExtraPayment($reservation);
        $this->makeReservationCancelRequest($reservation)->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationCancelNotPaidAndNotExpiredByRequester(): void
    {
        $this->makeReservationCancelRequest($this->makeReservation())->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationCancelNotPaidAndExpiredByRequester(): void
    {
        $reservation = $this->makeReservation();
        $reservation->extra_payment->update(['expires_at' => now()->subMinute()]);

        $this->makeReservationCancelRequest($reservation)->assertSuccessful();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testMollieAccountReservationSuccessByProductConfig(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;

        /** @var Voucher $voucher */
        /** @var Product $product */
        $voucher = $fund->vouchers()->first();
        $product = $provider->products()->first();

        $provider->update([
            'reservation_allow_extra_payments' => false,
        ]);

        $product->update([
            'reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_YES,
        ]);

        $connection = $this->createPendingMollieConnection($provider);
        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);

        $fundProvider->fund_provider_products()->create([
            'product_id' => $product->id,
            'payment_type' => 'subsidy',
            'amount' => 10,
        ]);

        $covered = $this->makeTestVoucher($fund, $voucher->identity, amount: 110);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $vouchers = $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->collect('data.vouchers')
            ->keyBy('id');

        $this->assertSame('110.00', $vouchers[$voucher->id]['quote']['price_user']);
        $this->assertSame('10.00', $vouchers[$voucher->id]['quote']['amount_extra']);

        $this->assertSame('110.00', $vouchers[$covered->id]['quote']['price_user']);
        $this->assertSame('0.00', $vouchers[$covered->id]['quote']['amount_extra']);

        $response = $this->makeReservationStoreRequest($voucher, $product);

        $response->assertSuccessful();
        $response->assertJsonStructure(['checkout_url']);

        /** @var ProductReservation $reservation */
        $reservation = $voucher->product_reservations()->first();

        $this->assertNotNull($reservation);
        $this->assertNotNull($reservation->extra_payment?->payment_id);
        $this->assertSame('10.00', $reservation->extra_payment->amount);

        $response = $this->postJson('/mollie/webhooks', [
            'id' => $reservation->extra_payment->payment_id,
        ]);

        $response->assertSuccessful();

        $reservation->refresh();
        $this->assertTrue($reservation->extra_payment->isPaid());

        $this
            ->makeReservationGetRequest($reservation)
            ->assertOk()
            ->assertJsonPath('data.amount', '110.00')
            ->assertJsonPath('data.amount_locale', currency_format_locale(110))
            ->assertJsonPath('data.amount_voucher', '100.00')
            ->assertJsonPath('data.amount_voucher_locale', currency_format_locale(100))
            ->assertJsonPath('data.amount_extra', '10.00')
            ->assertJsonPath('data.amount_extra_locale', currency_format_locale(10))
            ->assertJsonPath('data.price_voucher', '110.00')
            ->assertJsonPath('data.price_voucher_locale', currency_format_locale(110));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testMollieAccountReservationFailNotAllowedByFund(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;
        $organization = $fund->organization;

        $connection = $this->createPendingMollieConnection($provider);
        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);

        $this->enableFundProviderExtraPayments($organization, $fund, $fundProvider, false);

        $response = $this->makeReservationStoreRequest(
            $fund->vouchers()->first(),
            $provider->products()->first(),
        );

        $response->assertJsonValidationErrorFor('product_id');
        $response->assertJsonFragment(['errors' => ['product_id' => [trans('validation.product_reservation.not_enough_voucher_funds')]]]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testMollieAccountReservationFailNotAllowedByProduct(): void
    {
        $fundProvider = $this->prepareFundProvider();
        $provider = $fundProvider->organization;
        $fund = $fundProvider->fund;

        $connection = $this->createPendingMollieConnection($provider);
        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);

        /** @var Product $product */
        $product = $provider->products()->first();

        $product->update([
            'reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_NO,
        ]);

        $response = $this->makeReservationStoreRequest($fund->vouchers()->first(), $product);

        $response->assertJsonValidationErrorFor('product_id');

        $response->assertJsonFragment(['errors' => ['product_id' => [
            trans('validation.product_reservation.not_enough_voucher_funds'),
        ]]]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testMollieAccountReservationFailNoConnection(): void
    {
        $fundProvider = $this->prepareFundProvider();

        /** @var Voucher $voucher */
        /** @var Product $product */
        $voucher = $fundProvider->fund->vouchers()->first();
        $product = $fundProvider->organization->products()->first();

        $response = $this->makeReservationStoreRequest($voucher, $product);

        $response->assertJsonValidationErrorFor('product_id');
        $response->assertJsonFragment(['errors' => ['product_id' => [trans('validation.product_reservation.not_enough_voucher_funds')]]]);
    }

    /**
     * @throws Throwable
     * @return FundProvider
     */
    private function prepareFundProvider(): FundProvider
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $fund = $this->makeTestFund($organization);

        $organization->update([
            'allow_provider_extra_payments' => true,
        ]);

        $fund->fund_config->forceFill(['allow_reservations' => true])->save();

        $this->assertNotNull($this->makeTestVoucher($fund, $organization->identity, [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 100));

        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $product = $this->makeTestProductForReservation($provider);
        $fundProvider = $this->makeTestFundProvider($provider, $fund);

        $this->assertNotNull($product);
        $this->assertNotNull($fundProvider);
        $this->assertFalse($fundProvider->allow_extra_payments);

        $this->enableFundProviderExtraPayments($organization, $fund, $fundProvider);

        return $fundProvider;
    }

    /**
     * @param Organization $provider
     * @param bool $forbidden
     * @return void
     */
    private function assertAccessToActiveMollieConnectionEndpoint(
        Organization $provider,
        bool $forbidden,
    ): void {
        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($provider->identity));
        $response = $this->getJson("/api/v1/platform/organizations/$provider->id/mollie-connection", $apiHeaders);

        if ($forbidden) {
            $response->assertForbidden();
        } else {
            $response->assertSuccessful();
        }
    }

    /**
     * @param bool $emptyVoucher
     * @param int|null $amountLimit
     * @throws Throwable
     * @return ProductReservation
     */
    private function makeReservation(bool $emptyVoucher = false, ?int $amountLimit = null): ProductReservation
    {
        $fundProvider = $this->prepareFundProvider();
        $this->setupMollieConnection($fundProvider->organization);

        $amount = $emptyVoucher ? 0 : 5;
        $voucher = $this->makeTestVoucher($fundProvider->fund, $this->makeIdentity($this->makeUniqueEmail()), amount: $amount);
        $product = $this->makeTestProductForReservation($fundProvider->organization);

        $product->update(['price' => 10]);

        if ($amountLimit !== null) {
            $this->makeFundProductLimit(
                $voucher->fund,
                limit: $amountLimit,
                limitBy: FundProductLimit::LIMIT_BY_AMOUNT,
            );
        }

        if ($emptyVoucher) {
            $response = $this->makeReservationStoreRequest($voucher, $product);
            $response->assertUnprocessable()->assertJsonValidationErrorFor('product_id');

            $fundProvider->update([
                'allow_extra_payments' => true,
                'allow_extra_payments_full' => true,
            ]);

            $headers = $this->makeWebshopHeaders($voucher->identity, $voucher->fund);

            $this
                ->apiGetReservationOptionsRequest($product->id, $headers)
                ->assertOk()
                ->assertJsonPath('data.vouchers.0.quote.amount_voucher', '0.00')
                ->assertJsonPath('data.vouchers.0.quote.amount_extra', '10.00');
        }

        $response = $this->makeReservationStoreRequest($voucher, $product);
        $response->assertSuccessful();
        $response->assertJsonStructure(['checkout_url']);

        $reservation = ProductReservation::find($response->json('id'));
        $this->assertProductReservationWithPaymentIdCreate($reservation);

        return $reservation;
    }

    /**
     * @param ProductReservation $reservation
     * @return void
     */
    private function assertProductReservationWithPaymentIdCreate(
        ProductReservation $reservation,
    ): void {
        $this->assertNotNull($reservation);
        $this->assertNotNull($reservation->extra_payment?->payment_id);
    }

    /**
     * @param ProductReservation $reservation
     * @return void
     */
    private function payExtraPayment(ProductReservation $reservation): void
    {
        $response = $this->postJson('/mollie/webhooks', [
            'id' => $reservation->extra_payment->payment_id,
        ]);

        $response->assertSuccessful();

        $reservation->refresh();
        $this->assertTrue($reservation->extra_payment->isPaid());
    }

    /**
     * @param Organization $provider
     * @return void
     */
    private function setupMollieConnection(Organization $provider): void
    {
        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($provider->identity));
        $response = $this->postJson("/api/v1/platform/organizations/$provider->id/mollie-connection/connect", [], $apiHeaders);

        $response->assertSuccessful();
        $response->assertJsonStructure(['url']);

        $connection = $this->createPendingMollieConnection($provider);

        $this->activateMollieConnection($connection);
        $this->assertConnectionActiveAndOnboarded($provider, $connection);
    }
}
