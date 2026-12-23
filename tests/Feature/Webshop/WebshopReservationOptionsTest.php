<?php

namespace Tests\Feature\Webshop;

use App\Models\Enums\WebshopWalletMode;
use App\Models\Implementation;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestVoucherPasses;
use Throwable;

class WebshopReservationOptionsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesProductReservations;
    use MakesTestVoucherPasses;

    /**
     * @return array
     */
    public static function reservationDeadlines(): array
    {
        return [
            'voucher plus approval offset' => [30, 9, 'fund'],
            'earlier product expiry' => [5, 5, 'product'],
        ];
    }

    /**
     * @param int $productDays
     * @param int $deadlineDays
     * @param string $expire
     * @throws Throwable
     * @return void
     */
    #[DataProvider('reservationDeadlines')]
    public function testOptionsAndBookingRespectVoucherAndOfferDeadlines(
        int $productDays,
        int $deadlineDays,
        string $expire,
    ): void {
        ['fund' => $fund, 'product' => $product, 'voucher' => $voucher] = $this->makeReservationContext(false);
        $owner = $voucher->identity;
        $headers = $this->makeWebshopHeaders($owner, $fund);
        $offerExpiry = today()->addDays($productDays);
        $deadline = today()->addDays($deadlineDays)->toDateString();

        $product->update([
            'expire_at' => $offerExpiry,
            'reservation_extra_payments' => Product::RESERVATION_EXTRA_PAYMENT_NO,
        ]);

        $fund->fund_config->forceFill(['reservation_approve_offset' => 2])->save();
        $voucher->update(['expire_at' => today()->addWeek()]);

        $this->makeTestVoucher($fund, $owner)->update(['state' => Voucher::STATE_DEACTIVATED]);
        $this->makeTestVoucher($fund, $owner)->update(['expire_at' => today()->subDay()]);
        $this->makeTestVoucher($fund, $owner, amount: 9);

        $this
            ->apiGetProductRequest($product, $owner)
            ->assertOk()
            ->assertJsonPath('data.funds.0.expire_at', $offerExpiry->toDateString());

        $quote = $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id])
            ->assertJsonCount(1, 'data.vouchers')
            ->assertJsonPath('data.vouchers.0.id', $voucher->id)
            ->assertJsonPath('data.vouchers.0.reservable_expire_at', $deadline)
            ->json('data.vouchers.0.quote');

        $this->assertSame('10.00', $quote['price_user']);
        $this->assertSame('0.00', $quote['amount_extra']);

        $fields = $this->reservationFields($product, $voucher);
        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        if ($expire === 'fund') {
            $fund->update(['end_date' => today()->subDay()]);
        } else {
            $product->update(['expire_at' => today()->subDay()]);
        }

        $this->assertEmptyOptions($product, $headers);

        $this->assertBookingRejectedOnUnusedVoucher(
            $voucher,
            [...$fields, 'quote' => $quote],
            $headers,
            $expire === 'fund' ? 'voucher_id' : 'product_id',
        );
    }

    /**
     * @return array
     */
    public static function lastAvailableUnit(): array
    {
        return [
            'approval total' => [2, 10],
            'product stock' => [10, 2],
        ];
    }

    /**
     * @param int $totalLimit
     * @param int $stock
     * @throws Throwable
     * @return void
     */
    #[DataProvider('lastAvailableUnit')]
    public function testRemainingUsesReflectTheLimitingAllowanceAndHeldStock(int $totalLimit, int $stock): void
    {
        ['fund' => $fund, 'product' => $product, 'voucher' => $voucher] = $this->makeReservationContext(false);
        $owner = $voucher->identity;
        $used = $this->makeTestVoucher($fund, $owner);
        $headers = $this->makeWebshopHeaders($owner, $fund);
        $approval = $product->getFundProviderProduct($fund);

        $product->update(['unlimited_stock' => true, 'reservation_policy' => Product::RESERVATION_POLICY_REVIEW]);
        $approval->update(['limit_total_unlimited' => true, 'limit_per_identity_unlimited' => true]);

        $options = fn () => $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->collect('data.vouchers')
            ->keyBy('id');

        $this->assertSame([$voucher->id => null, $used->id => null], $options()->pluck('remaining_uses', 'id')->all());

        $approval->update(['limit_per_identity_unlimited' => false, 'limit_per_identity' => 3]);
        $this->makeReservation($used, $product)->acceptProvider();
        $this->assertSame([$voucher->id => 3, $used->id => 2], $options()->pluck('remaining_uses', 'id')->all());

        $approval->update(['limit_total_unlimited' => false, 'limit_total' => $totalLimit]);
        $product->update(['unlimited_stock' => false, 'total_amount' => $stock]);

        $choices = $options();
        $this->assertSame([$voucher->id => 1, $used->id => 1], $choices->pluck('remaining_uses', 'id')->all());

        $fields = $this->reservationFields($product, $voucher);
        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $hold = $this->makeReservation($used, $product);
        $this->assertTrue($hold->isPending());
        $this->assertEmptyOptions($product, $headers);

        $booking = [...$fields, 'quote' => $choices[$voucher->id]['quote']];
        $this->assertBookingRejectedOnUnusedVoucher($voucher, $booking, $headers, 'product_id');

        $this->apiCancelWebshopReservationRequest($hold, $headers)->assertSuccessful();
        $this->assertSame(1, $options()[$voucher->id]['remaining_uses']);
    }

    /**
     * @return array
     */
    public static function reservationPrices(): array
    {
        return [
            'free' => ['free', 'voucher', null, '0.00', '0.00', null],
            'informational' => ['informational', 'external', null, null, '0.00', '0.00'],
            'percentage discount' => ['discount_percentage', 'voucher', '20.00', null, '0.00', '0.00'],
            'external with subsidy' => ['regular', 'external', null, '7.00', '3.00', '0.00'],
        ];
    }

    /**
     * @param string $type
     * @param string $source
     * @param string|null $discount
     * @param string|null $price
     * @param string $providerAmount
     * @param string|null $debit
     * @throws Throwable
     * @return void
     */
    #[DataProvider('reservationPrices')]
    public function testReservationQuoteDistinguishesFreeAndCheckoutPricedOffers(
        string $type,
        string $source,
        ?string $discount,
        ?string $price,
        string $providerAmount,
        ?string $debit,
    ): void {
        ['fund' => $fund, 'product' => $product, 'voucher' => $voucher] = $this->makeReservationContext(false);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $fund->fund_config->forceFill(['show_payment_source' => true])->save();

        $product->update([
            'price_type' => $type,
            'price' => $type === 'regular' ? 10 : 0,
            'price_discount' => $discount ?? 0,
            'reservation_policy' => Product::RESERVATION_POLICY_ACCEPT,
        ]);

        $product->getFundProviderProduct($fund)->update([
            'payment_type' => $type === 'regular' ? 'subsidy' : 'budget',
            'payment_source' => $source,
            'amount' => $providerAmount,
        ]);

        $quote = $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id])
            ->json('data.vouchers.0.quote');

        $this->assertSame($type, $quote['price_type']);
        $this->assertSame($source, $quote['payment_source']);
        $this->assertSame($discount, $quote['price_discount']);
        $this->assertSame($price === null, $quote['checkout_price_required']);
        $this->assertSame($price, $quote['price_user']);
        $this->assertSame($type === 'free' ? '0.00' : $price, $quote['amount_external']);
        $this->assertSame($price === null ? null : '0.00', $quote['amount_voucher']);
        $this->assertSame($price === null ? null : '0.00', $quote['amount_extra']);

        $fields = $this->reservationFields($product, $voucher);
        $response = $this->apiStoreProductReservationRequest([...$fields, 'quote' => $quote], $headers);
        $reservation = ProductReservation::findOrFail($response->assertSuccessful()->json('data.id'));

        $this->assertSame($type, $reservation->price_type);
        $this->assertSame($source, $reservation->payment_source->value);
        $this->assertSame($discount ?? '0.00', $reservation->price_discount);
        $this->assertSame($providerAmount, currency_format($reservation->amount));
        $this->assertSame($debit, $reservation->amount_voucher);
        $this->assertSame($price ?? '0.00', $reservation->amount_external);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame($type === 'free' ? 'accepted' : 'pending', $reservation->state);
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function reservationModes(): array
    {
        return [
            'direct only' => ['vouchers_only', 'passes_only', ['direct']],
            'pass required' => ['passes_only', 'both_passes_primary', ['pass']],
            'both with vouchers first' => ['both_vouchers_primary', 'both_passes_primary', ['direct', 'pass']],
            'both with passes first' => ['both_passes_primary', 'both_vouchers_primary', ['pass', 'direct']],
        ];
    }

    /**
     * @param string $reservationMode
     * @param string $walletMode
     * @param list<string> $paths
     * @throws Throwable
     * @return void
     */
    #[DataProvider('reservationModes')]
    public function testReservationModeControlsOptionsAndBookingIndependentlyOfWalletMode(
        string $reservationMode,
        string $walletMode,
        array $paths,
    ): void {
        ['fund' => $fund, 'product' => $product, 'voucher' => $voucher] = $this->makeReservationContext(false);

        $fund->getImplementation()->forceFill([
            'webshop_reservation_mode' => $reservationMode,
            'webshop_wallet_mode' => $walletMode,
        ])->save();

        $owner = $voucher->identity;
        $pass = $this->makeTestVoucherPass($fund->organization, $owner, $owner);
        $pass->explicit_funds()->attach($fund);
        $headers = $this->makeWebshopHeaders($owner, $fund);

        $directAllowed = in_array('direct', $paths, true);
        $passAllowed = in_array('pass', $paths, true);

        $options = $this->apiGetReservationOptionsRequest($product->id, $headers)->assertOk()->json('data');

        $this->assertSame([$voucher->id], array_column($options['vouchers'], 'id'));
        $this->assertSame($directAllowed ? [$voucher->id] : [], $options['direct_voucher_ids']);
        $this->assertSame($passAllowed ? [$pass->id] : [], array_column($options['passes'], 'id'));

        if ($passAllowed) {
            $this->assertSame([$voucher->id], $options['passes'][0]['voucher_ids']);
        }

        $direct = $this->reservationFields($product, $voucher);
        $selections = ['direct' => $direct, 'pass' => [...$direct, 'pass_id' => $pass->id]];
        $quote = $options['vouchers'][0]['quote'];

        foreach ($selections as $path => $fields) {
            if (in_array($path, $paths, true)) {
                $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();
            } else {
                $this->assertSelectionRejected($voucher, $fields, $quote, $headers, 'pass_id');
            }
        }

        $this->assertFalse($voucher->product_reservations()->exists());

        $fields = $selections[$paths[0]];
        $response = $this->apiStoreProductReservationRequest([...$fields, 'quote' => $quote], $headers);
        $reservation = ProductReservation::findOrFail($response->assertSuccessful()->json('data.id'));

        $this->assertSame($owner->id, $reservation->created_by_identity_id);
        $this->assertSame($fields['pass_id'] ?? null, $reservation->voucher_pass_id);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame($owner->id, $reservation->product_voucher->identity_id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationOptionsRespectProductVisibility(): void
    {
        [
            'fund' => $fund,
            'provider' => $provider,
            'product' => $product,
            'voucher' => $voucher,
        ] = $this->makeReservationContext(false);

        $attributes = ['price_type' => Product::PRICE_TYPE_INFORMATIONAL];
        $payout = $this->makeTestProduct($provider, 0, attributes: $attributes);
        $informational = $this->makeTestProduct($provider, 0, attributes: $attributes);
        $implementation = $fund->getImplementation();

        $implementation->forceFill([
            'webshop_reservation_mode' => WebshopWalletMode::BothPassesPrimary,
            'voucher_payout_informational_product_id' => $payout->id,
        ])->save();

        $pass = $this->makeTestVoucherPass($fund->organization, $voucher->identity, $voucher->identity);
        $pass->explicit_funds()->attach($fund);
        $headers = $this->makeWebshopHeaders($voucher->identity, $fund);

        $response = $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id])
            ->assertJsonPath('data.passes.0.id', $pass->id);

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $guest = $this->makeApiHeaders(false, ['Client-Key' => $implementation->key]);
        $otherFund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $otherHeaders = $this->makeWebshopHeaders($voucher->identity, $otherFund);
        $unapproved = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->assertEmptyOptions($product, $guest);
        $this->assertEmptyOptions($product, $otherHeaders);
        $this->assertEmptyOptions($unapproved, $headers);

        $this
            ->apiGetReservationOptionsRequest($informational->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id]);

        $this->assertEmptyOptions($payout, $headers);

        $product->update(['expire_at' => now()->subDay()]);
        $this->assertEmptyOptions($product, $headers);

        $product->update(['expire_at' => now()->addYear()]);
        $product->delete();
        $this->assertEmptyOptions($product, $headers);

        $this->apiGetReservationOptionsRequest(PHP_INT_MAX, $headers)->assertNotFound()->assertJsonMissingPath('data');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testGeneralWebshopCannotBookPassRequiredFundsDirectly(): void
    {
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $restricted = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));

        $restricted
            ->getImplementation()
            ->forceFill(['webshop_reservation_mode' => WebshopWalletMode::PassesOnly])
            ->save();

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund, $restricted]);
        $owner = $this->makeIdentity();
        $voucher = $this->makeTestVoucher($fund, $owner);
        $restrictedVoucher = $this->makeTestVoucher($restricted, $owner);
        $headers = $this->makeApiHeaders($owner, ['Client-Key' => Implementation::KEY_GENERAL]);

        $options = $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertJsonPath('data.direct_voucher_ids', [$voucher->id])
            ->assertJsonPath('data.passes', [])
            ->json('data.vouchers');

        $this->assertSame([$voucher->id], array_column($options, 'id'));

        $this->assertSelectionRejected(
            $restrictedVoucher,
            $this->reservationFields($product, $restrictedVoucher),
            $options[0]['quote'],
            $headers,
            'pass_id',
        );

        $this
            ->apiStoreProductReservationRequest($this->reservationFields($product, $voucher), $headers)
            ->assertSuccessful();

        $this->assertTrue($voucher->product_reservations()->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPassOptionsMatchOwnerAndIssuerWithoutDuplicatingVouchers(): void
    {
        [
            'organization' => $sponsor,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $viewer,
            'type' => $type,
            'sharedPass' => $sharedPass,
        ] = $this->makeRequesterPassFixture();

        $implementation = $fund->getImplementation();
        $implementation->forceFill(['webshop_reservation_mode' => WebshopWalletMode::BothPassesPrimary])->save();

        $secondFund = $this->makeTestFund($sponsor, fundConfigsData: ['hide_voucher_amount' => true]);
        $otherSponsor = $this->makeTestOrganization($this->makeIdentity());
        $foreignFund = $this->makeTestFund($otherSponsor, implementation: $implementation);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->createProductForReservation($provider, [$fund, $secondFund, $foreignFund], price: 10);

        $product->getFundProviderProduct($fund)->update(['payment_type' => 'budget', 'limit_per_identity' => 2]);

        $secondApproval = $product->getFundProviderProduct($secondFund);
        $secondApproval->update(['payment_type' => 'subsidy', 'amount' => 3, 'limit_per_identity' => 4]);

        $type->funds()->attach($secondFund);
        $ownPass = $this->makeTestVoucherPass($sponsor, $viewer, $viewer);
        $ownPass->type()->associate($type)->save();

        $overridePass = $this->makeTestVoucherPass($sponsor, $owner, $viewer);
        $overridePass->type()->associate($type)->save();
        $overridePass->explicit_funds()->attach([$fund->id, $foreignFund->id]);

        $own = $this->makeTestVoucher($fund, $viewer);
        $shared = $this->makeTestVoucher($fund, $owner, amount: 30);
        $second = $this->makeTestVoucher($secondFund, $owner, amount: 20);
        $foreign = $this->makeTestVoucher($foreignFund, $owner);
        $headers = $this->makeWebshopHeaders($viewer, $fund);

        $options = $this->apiGetReservationOptionsRequest($product->id, $headers)->assertOk()->json('data');

        $this->assertSame([$own->id], $options['direct_voucher_ids']);

        $this->assertEqualsCanonicalizing(
            [$own->id, $shared->id, $second->id],
            array_column($options['vouchers'], 'id'),
        );

        $this->assertCount(3, $options['passes']);

        $passes = array_column($options['passes'], 'voucher_ids', 'id');
        $this->assertSame([$own->id], $passes[$ownPass->id]);
        $this->assertEqualsCanonicalizing([$shared->id, $second->id], $passes[$sharedPass->id]);
        $this->assertSame([$shared->id], $passes[$overridePass->id]);

        $vouchers = array_column($options['vouchers'], null, 'id');
        $firstOption = $vouchers[$shared->id];
        $secondOption = $vouchers[$second->id];

        $this->assertSame(currency_format_locale(30), $firstOption['amount_locale']);
        $this->assertSame(2, $firstOption['remaining_uses']);
        $this->assertSame('10.00', $firstOption['quote']['price_user']);
        $this->assertSame('10.00', $firstOption['quote']['amount_voucher']);

        $this->assertArrayHasKey('amount_locale', $secondOption);
        $this->assertNull($secondOption['amount_locale']);
        $this->assertArrayNotHasKey('amount', $secondOption);
        $this->assertArrayNotHasKey('balance', $secondOption);
        $this->assertSame(4, $secondOption['remaining_uses']);
        $this->assertSame('7.00', $secondOption['quote']['price_user']);
        $this->assertSame('7.00', $secondOption['quote']['amount_voucher']);

        $selection = [...$this->reservationFields($product, $shared), 'pass_id' => $overridePass->id];
        $this->apiValidateReservationFieldsRequest($selection, $headers)->assertSuccessful();

        foreach ([$own, $second, $foreign] as $voucher) {
            $fields = [...$selection, 'voucher_id' => $voucher->id];
            $this->assertSelectionRejected($voucher, $fields, $firstOption['quote'], $headers, 'voucher_id');
        }

        $fields = [...$this->reservationFields($product, $second), 'pass_id' => $sharedPass->id];
        $this->apiValidateReservationFieldsRequest($fields, $headers)->assertSuccessful();

        $this->assertBookingRejectedOnUnusedVoucher(
            $second,
            [...$fields, 'quote' => $firstOption['quote']],
            $headers,
            'quote',
        );

        $this
            ->apiStoreProductReservationRequest([...$fields, 'quote' => $secondOption['quote']], $headers)
            ->assertSuccessful();

        $reservation = $second->product_reservations()->sole();

        $this->assertSame($secondApproval->id, $reservation->fund_provider_product_id);
        $this->assertSame('7.00', $reservation->amount_voucher);
        $this->assertSame('10.00', currency_format($reservation->amount));
        $this->assertSame('13.00', $second->fresh()->amount_available);
    }

    /**
     * @param Product $product
     * @param array $headers
     * @return void
     */
    private function assertEmptyOptions(Product $product, array $headers): void
    {
        $this
            ->apiGetReservationOptionsRequest($product->id, $headers)
            ->assertOk()
            ->assertExactJson(['data' => ['vouchers' => [], 'direct_voucher_ids' => [], 'passes' => []]]);
    }
}
