<?php

namespace Tests\Feature\AppProvider;

use App\Models\Employee;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Throwable;

class ProviderVoucherReservationRedemptionTest extends TestCase
{
    use MakesProviderVoucherCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testQuotesAndRedeemsFixedDiscountThroughScannedVoucher(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();
        $provider = $employee->organization;
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $provider->id];
        $product = $this->makeTestProduct($provider);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
        ]);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_fixed', '5');

        $this
            ->apiGetProviderVoucherReservations($voucher->address, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.amount_external', null)
            ->assertJsonPath('data.0.amount_external_locale', null);

        $params['checkout_price'] = '12.00';

        $this
            ->apiQuoteProviderVoucherReservation($voucher->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertExactJson(['data' => ['price_after_discount' => '7.00', 'amount_external' => '7.00']]);

        $id = $this
            ->payWithVoucher($voucher->address, $headers, [
                ...$params,
                'reservation_id' => $reservation->id,
                'amount_external' => '7.00',
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame('7.00', $reservation->amount_external);
        $this->assertSame($reservation->amount_external, $transaction->amount_external);
        $this->assertSame('12.00', $transaction->price_before_discount);
        $this->assertSame('7.00', $transaction->price_after_discount);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
    }

    /**
     * @param array $pricing
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidDiscountRedemptions')]
    public function testInvalidDiscountRedemptionPreservesReservation(array $pricing, string $field): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();
        $product = $this->makeTestProduct($employee->organization);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_fixed', '5');

        $this->assertInvalidRedemption($employee, $reservation, $voucher, [
            'reservation_id' => $reservation->id,
            ...$pricing,
        ], $field);

        $this->assertSame('0.00', $reservation->refresh()->amount_external);
        $this->assertSame('0.00', currency_format($reservation->amount));
        $this->assertSame(0, $reservation->product_voucher->transactions()->count());
    }

    /**
     * @return array
     */
    public static function invalidDiscountRedemptions(): array
    {
        return [
            'missing till price' => [['amount_external' => 7], 'checkout_price'],
            'missing confirmation' => [['checkout_price' => 12], 'amount_external'],
            'incorrect confirmation' => [['checkout_price' => 12, 'amount_external' => 6], 'amount_external'],
            'missing payment method' => [
                ['checkout_price' => 12, 'amount_external' => 7],
                'amount_external_payment_method',
            ],
            'method for zero collection' => [
                ['checkout_price' => 5, 'amount_external' => 0, 'amount_external_payment_method' => 'cash'],
                'amount_external_payment_method',
            ],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDiscountCoveringCheckoutPriceNeedsNoPaymentMethod(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();
        $provider = $employee->organization;
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $product = $this->makeTestProduct($provider);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_fixed', '10');

        $id = $this
            ->payWithVoucher($voucher->address, $headers, [
                'organization_id' => $provider->id,
                'reservation_id' => $reservation->id,
                'checkout_price' => 6,
                'amount_external' => 0,
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame('0.00', $transaction->price_after_discount);
        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRedeemsItsReservationUsingTheSavedExternalAmount(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, 25, attributes: ['total_amount' => 1]);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $voucher->fund->fund_config->forceFill(['show_payment_source' => false])->save();
        $product->update(['price' => 30]);

        $before = $this->paymentState($voucher);

        $reservations = $this->apiGetProviderVoucherReservations($voucher->address, $headers, $providerParams);

        $this->assertListIds($reservations, [$reservation->id]);

        $reservations->assertJsonPath('data.0.amount_external', '25.00');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'reservation_id' => $reservation->id,
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $reservation->product_voucher, $employee, $product);

        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('25.00', $transaction->amount_external);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame($transaction->id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame(1, $product->countSold());
        $this->assertSame($before, $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationChildScanListsAndRedeemsOnlyItsOwnReservation(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);
        $selectedReservation = $voucher->reserveProduct($product);
        $siblingReservation = $voucher->reserveProduct($product);
        $reservationVoucher = $selectedReservation->product_voucher;
        $before = $this->paymentState($voucher);

        $this
            ->apiGetProviderVoucherScan($reservationVoucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonPath('data.reservation_id', $selectedReservation->id)
            ->assertJsonPath('data.can_charge_amount', false)
            ->assertJsonPath('data.redeemable_reservations_count', 1)
            ->assertJsonPath('data.purchasable_products_count', 0);

        $reservations = $this->apiGetProviderVoucherReservations(
            $reservationVoucher->address,
            $headers,
            $providerParams,
        );
        $this->assertListIds($reservations, [$selectedReservation->id]);

        $products = $this->apiGetProviderVoucherProducts($reservationVoucher->address, $headers, $providerParams);

        $this->assertListIds($products, []);

        $response = $this->payWithVoucher($reservationVoucher->address, $headers, [
            ...$providerParams,
            'reservation_id' => $selectedReservation->id,
        ]);

        $transaction = $this->assertRecordedPayment($response, $reservationVoucher, $employee, $product);

        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame($selectedReservation->amount_voucher, $transaction->amount_voucher);
        $this->assertSame('10.00', currency_format($transaction->amount_voucher ?? $transaction->amount));
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame($transaction->id, $selectedReservation->refresh()->voucher_transaction_id);
        $this->assertTrue($selectedReservation->isAccepted());
        $this->assertSame(1, $product->countSold());

        $this->assertTrue($siblingReservation->refresh()->isPending());
        $this->assertNull($siblingReservation->voucher_transaction_id);
        $this->assertSame(0, $siblingReservation->product_voucher->transactions()->count());
        $this->assertSame($before, $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRejectsAReservationFromAnotherVoucherOfTheSameOwner(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $otherVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 60);
        $ownReservation = $voucher->reserveProduct($product);
        $otherReservation = $otherVoucher->reserveProduct($product);

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id, 'checkout_price' => '10.00'];

        $this
            ->apiQuoteProviderVoucherReservation($voucher->address, $otherReservation->id, $headers, $params)
            ->assertNotFound();

        $this->assertReservationUnavailable($employee, $voucher, $otherReservation, $ownReservation);
        $this->assertSame(2, $product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationChildScanRejectsItsSiblingReservation(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $selectedReservation = $voucher->reserveProduct($product);
        $siblingReservation = $voucher->reserveProduct($product);

        $this->assertReservationUnavailable(
            $employee,
            $selectedReservation->product_voucher,
            $siblingReservation,
            $selectedReservation,
        );

        $this->assertSame(2, $product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRejectsAReservationWithAnotherProvider(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $otherProvider = $this->makeTestProviderOrganization($this->makeIdentity());
        $otherProduct = $this->makeTestProduct($otherProvider);
        $this->addProductToFund($voucher->fund, $otherProduct, false);

        $ownReservation = $voucher->reserveProduct($product);
        $otherReservation = $voucher->reserveProduct($otherProduct);

        $this->assertReservationUnavailable($employee, $voucher, $otherReservation, $ownReservation);
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(1, $otherProduct->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentAndChildCredentialsCannotRedeemTheSameReservationTwice(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);
        $reservation = $voucher->reserveProduct($product);
        $reservationVoucher = $reservation->product_voucher;
        $data = ['reservation_id' => $reservation->id];

        $response = $this->payWithVoucher($voucher->address, $headers, [...$providerParams, ...$data]);

        $transaction = $this->assertRecordedPayment($response, $reservationVoucher, $employee, $product);

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $this
            ->rejectedPayment($reservationVoucher, $headers, [...$providerParams, ...$data], $voucher)
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $this->assertSame($transaction->id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame([$transaction->id], $reservationVoucher->transactions()->pluck('id')->all());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('redemptionOverrides')]
    public function testReservationRedemptionRejectsOverridesOfSavedDetails(string $field): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);
        $reservation = $voucher->reserveProduct($product);
        $data = ['reservation_id' => $reservation->id, $field => $field === 'product_id' ? $product->id : 2];

        $this->assertInvalidRedemption($employee, $reservation, $voucher, $data, $field);
    }

    /**
     * @return array
     */
    public static function redemptionOverrides(): array
    {
        return [
            'product selection' => ['product_id'],
            'external amount override' => ['amount_external'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAReservationId(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);
        $reservation = $voucher->reserveProduct($product);

        $this->assertInvalidRedemption($employee, $reservation, $voucher, [], 'reservation_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAPaymentMethodForSavedExternalPayment(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertInvalidRedemption(
            $employee,
            $reservation,
            $voucher,
            ['reservation_id' => $reservation->id],
            'amount_external_payment_method',
        );
    }

    /**
     * @param Employee $employee
     * @param ProductReservation $reservation
     * @param Voucher $parentVoucher
     * @param array $data
     * @param string $field
     * @return void
     */
    private function assertInvalidRedemption(
        Employee $employee,
        ProductReservation $reservation,
        Voucher $parentVoucher,
        array $data,
        string $field,
    ): void {
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $data = ['organization_id' => $employee->organization_id, ...$data];

        $this
            ->rejectedPayment($reservation->product_voucher, $headers, $data, $parentVoucher)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertSame(1, $reservation->product->countReserved());
        $this->assertSame(0, $reservation->product->countSold());
    }

    /**
     * @param Employee $employee
     * @param Voucher $scannedVoucher
     * @param ProductReservation $unavailableReservation
     * @param ProductReservation $eligibleReservation
     * @return void
     */
    private function assertReservationUnavailable(
        Employee $employee,
        Voucher $scannedVoucher,
        ProductReservation $unavailableReservation,
        ProductReservation $eligibleReservation,
    ): void {
        $this
            ->rejectedPayment(
                $scannedVoucher,
                $this->makeProviderAppHeaders($employee->identity),
                ['organization_id' => $employee->organization_id, 'reservation_id' => $unavailableReservation->id],
                $unavailableReservation->product_voucher,
                $eligibleReservation->product_voucher,
            )
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $this->assertTrue($unavailableReservation->refresh()->isPending());
        $this->assertNull($unavailableReservation->voucher_transaction_id);

        $this->assertTrue($eligibleReservation->refresh()->isPending());
        $this->assertNull($eligibleReservation->voucher_transaction_id);
    }
}
