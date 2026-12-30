<?php

namespace Tests\Feature;

use App\Mail\ProductReservations\ProductReservationAcceptedMail;
use App\Mail\ProductReservations\ProductReservationCanceledMail;
use App\Mail\ProductReservations\ProductReservationRejectedMail;
use App\Models\FundProviderProduct;
use App\Models\Implementation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ProviderMessage;
use App\Models\Voucher;
use App\Services\MailDatabaseLoggerService\Models\EmailLog;
use App\Services\MailDatabaseLoggerService\Traits\AssertsSentEmails;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesProviderCheckout;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\TestsReservations;
use Throwable;

class ProductReservationTest extends TestCase
{
    use MakesTestFunds;
    use MakesTestVouchers;
    use MakesProviderCheckout;
    use TestsReservations;
    use AssertsSentEmails;
    use DatabaseTransactions;
    use MakesProductReservations;

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationWithBudgetVoucher(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $product->update([
            'reservation_fields_enabled' => true,
            'reservation_address' => Product::RESERVATION_FIELD_REQUIRED,
        ]);

        $headers = $this->makeApiHeaders($voucher->identity);

        $fields = $this->reservationFields($product, $voucher);

        $address = [
            'street' => 'Sesame Street',
            'house_number' => '12',
            'house_number_addition' => 'A',
            'postal_code' => '1234ab',
            'city' => 'Utrecht',
        ];

        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $this
            ->apiValidateReservationAddressRequest(['product_id' => $product->id], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['street', 'house_number', 'postal_code', 'city']);

        $this
            ->apiValidateReservationAddressRequest(['product_id' => $product->id, ...$address], $headers)
            ->assertSuccessful();

        $reservation = $this->makeReservation($voucher, $product, [...$fields, ...$address]);

        $this->assertDatabaseHas('product_reservations', [
            'street' => $address['street'],
            'house_nr' => $address['house_number'],
            'house_nr_addition' => $address['house_number_addition'],
            'city' => $address['city'],
            'postal_code' => '1234AB',
            'id' => $reservation->id,
            'voucher_id' => $voucher->id,
            'created_by_identity_id' => $voucher->identity_id,
            'voucher_pass_id' => null,
        ]);

        $this
            ->makeReservationGetRequest($reservation)
            ->assertSuccessful()
            ->assertJsonStructure(['data' => $this->productReservationResourceStructure]);

        $this->makeReservationCancelRequest($reservation)->assertSuccessful();
        $this->assertTrue($reservation->refresh()->isCanceledByClient());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOptionalReservationAddressMustBeEmptyOrComplete(): void
    {
        ['product' => $product, 'voucher' => $voucher] = $this->makeReservationContext(withReservation: false);
        $product->update(['reservation_address' => Product::RESERVATION_FIELD_OPTIONAL]);

        $headers = $this->makeApiHeaders($voucher->identity);

        $fields = $this->reservationFields($product, $voucher);

        $missing = ['street', 'postal_code', 'city'];

        foreach ([['house_number' => '12'], ['house_number_addition' => '0']] as $partial) {
            $this
                ->apiValidateReservationAddressRequest(['product_id' => $product->id, ...$partial], $headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($missing);

            $this
                ->apiStoreProductReservationRequest([...$fields, ...$partial], $headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($missing);
        }

        $this->apiValidateReservationAddressRequest(['product_id' => $product->id], $headers)->assertSuccessful();
        $this->apiStoreProductReservationRequest($fields, $headers)->assertSuccessful();
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationWithBudgetVoucherAsGuest(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $this->makeReservationStoreRequest($voucher, $product, [], false)->assertUnauthorized();
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationProviderWithBudgetVoucher(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $this->checkAcceptAndRejectByProvider($voucher, $product);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderCreatesAcceptedReservationWithPhysicalCard(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_single' => true,
        ]);

        $product = $this->createProductForReservation($provider, [$fund], 30);
        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity(), amount: 100);
        $cardNumber = (string) random_int(1000000000000000, 9999999999999999);

        $voucher->addPhysicalCard($cardNumber);

        $response = $this->apiMakeProductReservationAsProviderRequest($provider, [
            'number' => $cardNumber,
            'product_id' => $product->id,
        ], $provider->identity);

        $response->assertSuccessful();
        $response->assertJsonPath('data.state', ProductReservation::STATE_ACCEPTED);

        $this->assertAcceptedProviderReservation(
            ProductReservation::findOrFail($response->json('data.id')),
            $voucher,
            $product,
        );
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDashboardHidesProductsAtTheTotalLimitWithUnlimitedIndividualUse(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_single' => true,
        ]);

        $limited = $this->createProductForReservation($provider, [$fund]);
        $available = $this->createProductForReservation($provider, [$fund]);
        $limited->getFundProviderProduct($fund)->update(['limit_total' => 1, 'limit_per_identity_unlimited' => true]);

        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 100);
        $cardNumber = $this->faker->unique()->numerify('############');
        $voucher->addPhysicalCard($cardNumber);

        $this->withHeader('Client-Type', Implementation::FRONTEND_PROVIDER_DASHBOARD);
        $query = ['organization_id' => $provider->id, 'reservable' => 1];
        $products = fn () => $this->apiMeAppVoucherProductsAsProviderRequest($cardNumber, $provider->identity, $query);

        $this->assertListIds($products(), [$limited->id, $available->id]);
        $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 100)->reserveProduct($limited);

        $this
            ->apiMakeProductReservationAsProviderRequest($provider, [
                'number' => $cardNumber,
                'product_id' => $limited->id,
            ], $provider->identity)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id' => __('validation.product_reservation.no_total_stock')]);

        $this->assertListIds($products(), [$available->id]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDashboardRejectsManualReservationWithExternalPayment(): void
    {
        [$provider, $voucher, $product] = $this->makeDashboardExternalOffer();
        $provider->forceFill(['allow_provider_reservations_single' => true])->save();

        $card = $voucher->addPhysicalCard((string) random_int(1000000000000000, 9999999999999999));
        $balance = $voucher->amount_available;

        $response = $this->postJson("/api/v1/platform/organizations/$provider->id/product-reservations", [
            'number' => $card->code,
            'product_id' => $product->id,
        ], $this->makeApiHeaders($provider->identity));

        $response
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors([
                'product_id' => __('validation.product_reservation.external_payment_not_supported'),
            ]);

        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame($balance, $voucher->refresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDashboardCannotAcceptReservationWithExternalPayment(): void
    {
        [$provider, $voucher, $product, $approval] = $this->makeDashboardExternalOffer();
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $approval->update(['payment_source' => 'voucher']);

        $this->assertSame('25.00', $reservation->amount_external);
        $this->assertDashboardAcceptanceBlocked($reservation, $provider);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDashboardRejectsExternalDiscountWithSponsorContribution(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_reservations' => true]);

        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makeCheckoutModels($fund, $this->makeIdentity());

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
            'reservation_policy' => Product::RESERVATION_POLICY_ACCEPT,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [['id' => $product->id, 'payment_type' => 'subsidy', 'amount' => 5]],
        ], $sponsor->identity);

        $approval = $product->getFundProviderProduct($fund);
        $balance = $voucher->amount_available;

        $response = $this->makeReservationStoreRequest($voucher, $product);

        $response
            ->assertSuccessful()
            ->assertJsonPath('data.state', 'pending')
            ->assertJsonPath('data.checkout_price_required', true)
            ->assertJsonStructure(['data' => ['amount_external']])
            ->assertJsonPath('data.amount_external', null);

        $reservation = $voucher->product_reservations()->sole();

        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('external', $reservation->payment_source->value);
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertTrue($reservation->requiresAppCheckout());

        $this->withHeader('Client-Type', Implementation::FRONTEND_PROVIDER_DASHBOARD);

        $this->assertDashboardAcceptanceBlocked($reservation, $provider);

        $this->assertNull($reservation->extra_payment);
        $this->assertFalse($reservation->product_voucher->transactions()->exists());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame($balance, $voucher->refresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDashboardCanAcceptFullySubsidizedExternalReservation(): void
    {
        [$provider, $voucher, $product, $approval] = $this->makeDashboardExternalOffer();
        $approval->update(['payment_type' => 'subsidy', 'amount' => $product->price]);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this
            ->apiGetProductReservationByProviderRequest($reservation, $provider->identity)
            ->assertOk()
            ->assertJsonPath('data.acceptable', true);

        $this->apiAcceptProductReservationByProviderRequest($reservation, $provider->identity)->assertSuccessful();

        $transaction = $reservation->refresh()->voucher_transaction;

        $this->assertSame('25.00', $transaction->amount);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationArchiving(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $this->checkReservationArchiving($voucher, $product);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationExpireOffset(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $originalAmount = (float) $voucher->amount_available;
        $reservation = $this->makeReservation($voucher, $product);
        $this->expireVoucherAndFund($voucher, Carbon::now()->subDay());

        $voucher->fund->fund_config->update([
            'reservation_approve_offset' => 0,
        ]);

        $this->acceptReservation($originalAmount, $reservation, false);
        Cache::clear();

        $voucher->fund->fund_config->update([
            'reservation_approve_offset' => 1,
        ]);

        $this->acceptReservation($originalAmount, $reservation, true);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationCancellationMailLog(): void
    {
        $note = 'Test reservation note from provider';

        foreach ([false, true] as $accepted) {
            foreach ([true, false] as $noteShared) {
                $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
                $voucher = $this->makeTestVoucher($this->makeTestFund($organization), $organization->identity);
                $product = $this->findProductForReservation($voucher);
                $reservation = $this->makeReservation($voucher, $product);

                if ($accepted) {
                    $reservation->acceptProvider();
                    $this->assertCanceledReservationProviderNote($reservation, $note, $noteShared);
                } else {
                    $this->assertRejectedReservationProviderNote($reservation, $note, $noteShared);
                }
            }
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationNote(): void
    {
        foreach ([
            Product::RESERVATION_FIELD_GLOBAL => 'global-note',
            Product::RESERVATION_FIELD_CUSTOM => 'custom-local-note',
            Product::RESERVATION_FIELD_NO => null,
        ] as $noteSetting => $expectedNote) {
            $startTime = Carbon::now();
            $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
            $fund = $this->makeTestFund($organization);
            $this->makeProviderAndProducts($fund, 1);

            $voucher = $this->makeTestVoucher($fund, $organization->identity);
            $product = $this->findProductForReservation($voucher);

            $product->organization->update([
                'reservation_note' => true,
                'reservation_note_text' => 'global-note',
            ]);

            $product->update([
                'reservation_note' => $noteSetting,
                'reservation_note_text' => 'custom-local-note',
            ]);

            $reservation = $this->makeReservation($voucher, $product);
            $this->makeReservationGetRequest($reservation)->assertSuccessful();

            $reservation->acceptProvider();
            $content = $this->getEmailLog($voucher, $startTime)->content;

            if ($expectedNote !== null) {
                $this->assertStringContainsString($expectedNote, $content);
            }

            if ($noteSetting !== Product::RESERVATION_FIELD_GLOBAL) {
                $this->assertStringNotContainsString('global-note', $content);
            }
        }
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationDropsNonRequestedRequesterFields(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);
        $product->organization->update(['reservation_user_note' => Product::RESERVATION_FIELD_NO]);

        $product->update([
            'reservation_fields_enabled' => true,
            'reservation_phone' => Product::RESERVATION_FIELD_NO,
            'reservation_address' => Product::RESERVATION_FIELD_NO,
            'reservation_birth_date' => Product::RESERVATION_FIELD_NO,
        ]);

        $response = $this->makeReservationStoreRequest($voucher, $product, [
            'user_note' => 'This note should be ignored.',
            'phone' => '0612345678',
            'birth_date' => '1980-01-10',
            'street' => 'Sesame Street',
            'house_number' => '12',
            'house_number_addition' => 'A',
            'postal_code' => '1234ab',
            'city' => 'Utrecht',
        ]);

        $response->assertSuccessful();
        $response->assertJsonStructure(['data' => $this->productReservationResourceStructure]);
        $response->assertJsonPath('data.user_note', null);

        $reservation = ProductReservation::find($response->json('data.id'));

        $this->assertNotNull($reservation);
        $this->assertNull($reservation->user_note);
        $this->assertNull($reservation->phone);
        $this->assertNull($reservation->birth_date);
        $this->assertNull($reservation->street);
        $this->assertNull($reservation->house_nr);
        $this->assertNull($reservation->house_nr_addition);
        $this->assertNull($reservation->postal_code);
        $this->assertNull($reservation->city);
        $this->assertSame('', $reservation->address);
    }

    /**
     * @throws Exception
     * @throws Throwable
     * @return void
     */
    public function testReservationDropsNonRequestedRequesterFieldsWhenAddressIsGlobalAndOrganizationDisablesIt(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($organization);

        $this->makeProviderAndProducts($fund, 1);

        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity());
        $product = $this->findProductForReservation($voucher);

        $organization->update([
            'reservation_address' => Product::RESERVATION_FIELD_NO,
        ]);

        $product->update([
            'reservation_fields_enabled' => true,
            'reservation_address' => Product::RESERVATION_FIELD_GLOBAL,
        ]);

        $response = $this->makeReservationStoreRequest($voucher, $product, [
            'street' => 'Sesame Street',
            'house_number' => '12',
            'house_number_addition' => 'A',
            'postal_code' => '1234ab',
            'city' => 'Utrecht',
        ]);

        $response->assertSuccessful();
        $response->assertJsonStructure(['data' => $this->productReservationResourceStructure]);

        $reservation = ProductReservation::find($response->json('data.id'));

        $this->assertNotNull($reservation);
        $this->assertNull($reservation->street);
        $this->assertNull($reservation->house_nr);
        $this->assertNull($reservation->house_nr_addition);
        $this->assertNull($reservation->postal_code);
        $this->assertNull($reservation->city);
        $this->assertSame('', $reservation->address);
    }

    /**
     * @param Voucher $voucher
     * @param Carbon $startTime
     * @return EmailLog
     */
    protected function getEmailLog(Voucher $voucher, Carbon $startTime): EmailLog
    {
        return $this->findEmailLog($voucher->identity, ProductReservationAcceptedMail::class, $startTime);
    }

    /**
     * @param ProductReservation $reservation
     * @param bool $assertSuccess
     * @return void
     */
    protected function archiveReservationAsProvider(
        ProductReservation $reservation,
        bool $assertSuccess = true,
    ): void {
        $proxy = $this->makeIdentityProxy($reservation->product->organization->identity);
        $headers = $this->makeApiHeaders($proxy);
        $providers = $reservation->product->organization;

        $response = $this->post(
            "/api/v1/platform/organizations/$providers->id/product-reservations/$reservation->id/archive",
            [],
            $headers,
        );

        if ($assertSuccess) {
            $response->assertSuccessful();
            $response->assertJsonStructure(['data' => $this->productReservationResourceStructure]);
        } else {
            $response->assertForbidden();
        }

        if ($assertSuccess) {
            $this->assertTrue($reservation->refresh()->isArchived());
        }
    }

    /**
     * @param ProductReservation $reservation
     * @param array $apiHeaders
     * @param bool $assertSuccess
     * @return void
     */
    protected function unarchiveReservation(
        ProductReservation $reservation,
        array $apiHeaders,
        bool $assertSuccess = true
    ): void {
        $providers = $reservation->product->organization;

        $response = $this->post(
            "/api/v1/platform/organizations/$providers->id/product-reservations/$reservation->id/unarchive",
            [],
            $apiHeaders,
        );

        if ($assertSuccess) {
            $response->assertSuccessful();
            $response->assertJsonStructure(['data' => $this->productReservationResourceStructure]);
        } else {
            $response->assertForbidden();
        }

        if ($assertSuccess) {
            $this->assertTrue(!$reservation->refresh()->isArchived());
        }
    }

    /**
     * @param float $originalAmount
     * @param ProductReservation $reservation
     * @param bool $assertSuccess
     * @return void
     */
    protected function acceptReservation(
        float $originalAmount,
        ProductReservation $reservation,
        bool $assertSuccess,
    ): void {
        $startTime = Carbon::now();
        $provider = $reservation->product->organization;

        // accept reservation
        $response = $this->post(
            "/api/v1/platform/organizations/$provider->id/product-reservations/$reservation->id/accept",
            [],
            $this->makeApiHeaders($this->makeIdentityProxy($provider->employees[0]->identity)),
        );

        if ($assertSuccess) {
            $response->assertSuccessful();
            $response->assertJsonFragment([
                'state' => ProductReservation::STATE_ACCEPTED,
            ]);

            $this->assertSame((float) $reservation->voucher->amount_available, $originalAmount - $reservation->amount);

            $reservation = ProductReservation::find($reservation->id);
            $this->assertTrue($reservation->isAccepted());

            // check transaction exists
            $transaction = $reservation->product_voucher->transactions()
                ->where('created_at', '>=', $startTime)
                ->first();

            $this->assertNotNull($transaction);
        } else {
            $response->assertForbidden();
        }
    }

    /**
     * @param ProductReservation $reservation
     * @param string $note
     * @param bool $noteShared
     * @return void
     */
    protected function assertRejectedReservationProviderNote(
        ProductReservation $reservation,
        string $note,
        bool $noteShared,
    ): void {
        $email = $reservation->voucher->identity->email;
        $from = Carbon::now();

        $this->apiCancelReservationByProvider($reservation, $reservation->product->organization->identity, [
            'note' => $note,
            'share_note_by_email' => $noteShared,
        ]);

        if ($noteShared) {
            $this->assertSame(
                ProviderMessage::TYPE_REJECT_RESERVATION,
                $reservation->provider_messages()->where('message', $note)->value('type'),
            );
        }

        $this->assertReservationCancelNoteInMail($email, ProductReservationRejectedMail::class, $from, $note, $noteShared);
    }

    /**
     * @param ProductReservation $reservation
     * @param string $note
     * @param bool $noteShared
     * @return void
     */
    protected function assertCanceledReservationProviderNote(
        ProductReservation $reservation,
        string $note,
        bool $noteShared,
    ): void {
        $email = $reservation->voucher->identity->email;
        $from = Carbon::now();

        $this->apiCancelReservationByProvider($reservation, $reservation->product->organization->identity, [
            'note' => $note,
            'share_note_by_email' => $noteShared,
        ]);

        if ($noteShared) {
            $this->assertSame(
                ProviderMessage::TYPE_CANCEL_RESERVATION,
                $reservation->provider_messages()->where('message', $note)->value('type'),
            );
        }

        $this->assertReservationCancelNoteInMail($email, ProductReservationCanceledMail::class, $from, $note, $noteShared);
    }

    /**
     * @param string $email
     * @param string $mailable
     * @param Carbon $from
     * @param string $note
     * @param bool $exists
     * @return void
     */
    protected function assertReservationCancelNoteInMail(
        string $email,
        string $mailable,
        Carbon $from,
        string $note,
        bool $exists
    ): void {
        $this->assertMailableSent($email, $mailable, $from);
        $email = $this->getEmailOfTypeQuery($email, $mailable, $from)->first();

        $exists
            ? $this->assertStringContainsString($note, $email->content)
            : $this->assertStringNotContainsString($note, $email->content);
    }

    /**
     * @throws Throwable
     * @return array{Organization, Voucher, Product, FundProviderProduct}
     */
    private function makeDashboardExternalOffer(): array
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);

        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makeCheckoutModels($fund, $this->makeIdentity());

        $product = $this->makeTestProduct($provider, price: 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $this->withHeader('Client-Type', Implementation::FRONTEND_PROVIDER_DASHBOARD);

        return [$provider, $voucher, $product, $approval];
    }

    /**
     * @param ProductReservation $reservation
     * @param Organization $provider
     * @return void
     */
    private function assertDashboardAcceptanceBlocked(ProductReservation $reservation, Organization $provider): void
    {
        $this
            ->apiGetProductReservationByProviderRequest($reservation, $provider->identity)
            ->assertOk()
            ->assertJsonPath('data.acceptable', false);

        $this->apiAcceptProductReservationByProviderRequest($reservation, $provider->identity)->assertForbidden();

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @throws Throwable
     * @return void
     */
    private function checkReservationArchiving(
        Voucher $voucher,
        Product $product,
    ): void {
        $reservation = $this->makeReservation($voucher, $product);
        $this->archiveReservationAsProvider($reservation, false);

        $reservation->acceptProvider();
        /*$this->archiveReservation($reservation, $headers);
        $this->unarchiveReservation($reservation, $headers);*/

        $reservation->rejectOrCancelProvider();
        /*$this->archiveReservation($reservation, $headers);
        $this->unarchiveReservation($reservation, $headers);*/
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @return void
     */
    private function checkAcceptAndRejectByProvider(Voucher $voucher, Product $product): void
    {
        $originalAmount = (float) $voucher->amount_available;

        $reservation = $this->makeReservation($voucher, $product);
        $autoAccept = $product->organization->reservations_auto_accept;
        $stateIsValid = $autoAccept ? $reservation->isAccepted() : $reservation->isPending();

        $this->assertTrue($stateIsValid, 'Wrong reservation status');
        $this->assertSame((float) $voucher->amount_available, $originalAmount - $reservation->amount);

        if (!$autoAccept) {
            $this->acceptReservation($originalAmount, $reservation, true);
        }

        $reservation = $this->apiCancelReservationByProvider($reservation, $product->organization->employees->first()->identity);

        $this->assertSame(ProductReservation::STATE_CANCELED_BY_PROVIDER, $reservation->state);
        $this->assertSame((float) $voucher->amount_available, $originalAmount);
        $this->assertTrue($reservation->isCanceledByProvider());
    }
}
