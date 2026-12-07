<?php

namespace Tests\Feature\AppProvider;

use App\Models\VoucherTransaction;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Throwable;

class ProviderPassReservationRedemptionTest extends TestCase
{
    use MakesProviderPassCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedeemsPercentageDiscountUsingOriginalApprovalAndReservedTerms(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $product = $this->makeTestProduct($provider);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
            'payment_type' => 'subsidy',
            'amount' => 10,
        ]);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_percentage', '20');

        $product->update(['price_type' => 'discount_percentage', 'price_discount' => 50]);
        $fundProvider->approveProducts([['id' => $product->id, 'payment_type' => 'budget', 'amount' => 10]]);

        $currentApproval = $fundProvider->fund_provider_products()->where('product_id', $product->id)->sole();
        $this->assertSame('budget', $currentApproval->payment_type);

        $this
            ->apiGetProviderPassReservations($pass, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.price_type', 'discount_percentage')
            ->assertJsonPath('data.0.price_discount', '20.00')
            ->assertJsonPath('data.0.amount_external', null)
            ->assertJsonPath('data.0.amount_external_locale', null);

        $params['checkout_price'] = '100.00';

        $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertExactJson(['data' => ['price_after_discount' => '80.00', 'amount_external' => '70.00']]);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertNull($reservation->voucher_transaction_id);

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$params,
                'reservation_id' => $reservation->id,
                'amount_external' => '70.00',
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame('70.00', $reservation->amount_external);
        $this->assertSame($reservation->amount_external, $transaction->amount_external);
        $this->assertSame('100.00', $transaction->price_before_discount);
        $this->assertSame('80.00', $transaction->price_after_discount);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($provider->findEmployee($provider->identity_address)->id, $transaction->employee_id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionUsesTheHeldUnitAndSavedExternalPayment(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 25, attributes: ['total_amount' => 1]);

        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);
        $issued = $this->makeTestProductVoucher($fund, $owner, productId: $product->id);

        $product->update(['price' => 30]);

        $this
            ->apiGetProviderPassReservations($pass, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.0.id', $reservation->id);

        $availableChoices = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data');

        $this->assertNotContains($issued->id, array_column($availableChoices, 'id'));

        $balance = $voucher->fresh()->amount_available;

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                'reservation_id' => $reservation->id,
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame($reservation->product_voucher->id, $transaction->voucher_id);
        $this->assertSame($id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame('25.00', $transaction->amount_external);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);

        $employee = $provider->findEmployee($provider->identity_address);

        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame(1, $product->countSold());
        $this->assertSame($balance, $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAcceptedReservationCannotBeRedeemedAgain(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $reservation = $voucher->reserveProduct($product);

        $payload = ['reservation_id' => $reservation->id];

        $id = $this->payWithPass($pass, $headers, [...$providerParams, ...$payload])->assertCreated()->json('data.id');

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();
        $this->assertPaymentRejected($pass, $headers, $reservation->product_voucher, [...$providerParams, ...$payload]);
        $this->assertSame($id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame([$id], $reservation->product_voucher->transactions()->pluck('id')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRejectsAnotherProvidersReservation(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'fund' => $fund,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $own = $voucher->reserveProduct($product);
        $otherProduct = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->addProductToFund($fund, $otherProduct, false);

        $other = $voucher->reserveProduct($otherProduct);

        $this->assertPaymentRejected($pass, $headers, $other->product_voucher, [
            ...$providerParams,
            'reservation_id' => $other->id,
        ]);

        $this->assertTrue($own->refresh()->isPending());
        $this->assertNull($own->voucher_transaction_id);
        $this->assertSame(0, $own->product_voucher->transactions()->count());
        $this->assertSame(1, $own->product->countReserved());

        $this->assertTrue($other->refresh()->isPending());
        $this->assertNull($other->voucher_transaction_id);
        $this->assertSame(0, $other->product_voucher->transactions()->count());
        $this->assertSame(1, $other->product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRejectsOverridesOfStoredPaymentDetails(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $reservation = $voucher->reserveProduct($product);

        foreach ([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'amount' => 10,
            'product_category_id' => $product->product_category_id,
            'checkout_price' => 10,
            'amount_extra' => 1,
            'amount_extra_payment_method' => 'cash',
            'amount_external' => 10,
        ] as $field => $value) {
            $this->assertPaymentRejected(
                $pass,
                $headers,
                $reservation->product_voucher,
                [...$providerParams, 'reservation_id' => $reservation->id, $field => $value],
                $field,
            );

            $this->assertTrue($reservation->refresh()->isPending());
            $this->assertNull($reservation->voucher_transaction_id);
            $this->assertSame(1, $product->countReserved());
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAPaymentMethodForAPositiveExternalAmount(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertPaymentRejected(
            $pass,
            $headers,
            $reservation->product_voucher,
            [...$providerParams, 'reservation_id' => $reservation->id],
            'amount_external_payment_method',
        );

        $this->assertTrue($reservation->fresh()->isPending());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFullySubsidizedReservationIsRedeemedWithoutAnExternalPaymentMethod(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
            'payment_type' => 'subsidy',
            'amount' => $product->price,
        ]);

        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertSame('0.00', currency_format($reservation->amount_external));

        $this->assertPaymentRejected($pass, $headers, $reservation->product_voucher, [
            ...$providerParams,
            'reservation_id' => $reservation->id,
            'amount_external_payment_method' => 'cash',
        ], 'amount_external_payment_method');

        $this->assertTrue($reservation->fresh()->isPending());

        $id = $this
            ->payWithPass($pass, $headers, [...$providerParams, 'reservation_id' => $reservation->id])
            ->assertCreated()
            ->json('data.id');
        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
    }
}
