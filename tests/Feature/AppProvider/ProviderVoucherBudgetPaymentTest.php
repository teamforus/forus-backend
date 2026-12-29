<?php

namespace Tests\Feature\AppProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Throwable;

class ProviderVoucherBudgetPaymentTest extends TestCase
{
    use MakesProviderVoucherCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeDebitsTheVoucherIdentifiedByThePhysicalCard(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $cardCode = $this->linkPhysicalCard($voucher);
        $otherVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 80);
        $before = $this->paymentState($otherVoucher);
        $data = $this->manualCharge();

        $response = $this->payWithVoucher($cardCode, $headers, [...$providerParams, ...$data]);
        $transaction = $this->assertRecordedPayment($response, $voucher, $employee);

        $this->assertSame($data['product_category_id'], $transaction->product_category_id);
        $this->assertNull($transaction->product_price);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('0.00', currency_format($transaction->amount_extra_cash));
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame(['50.00', 1], $this->paymentState($voucher));
        $this->assertSame($before, $this->paymentState($otherVoucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRecordsExtraPaymentSeparatelyFromTheVoucherDebit(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            ...$this->manualCharge(),
            'amount_extra' => '3.00',
            'amount_extra_payment_method' => 'card',
            'note' => 'Order 1042',
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee);

        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('10.00', currency_format($transaction->amount_voucher ?? $transaction->amount));
        $this->assertSame('3.00', currency_format($transaction->amount_extra_cash));
        $this->assertSame('card', $transaction->amount_extra_payment_method->value);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertTrue($transaction->notes()->where(['group' => 'provider', 'message' => 'Order 1042'])->exists());
        $this->assertSame(['50.00', 1], $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentCannotCoverAnExcessiveManualVoucherDebit(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$providerParams,
                ...$this->manualCharge(),
                'amount' => '61.00',
                'amount_extra' => '1.00',
                'amount_extra_payment_method' => 'cash',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
    }

    /**
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('requiredManualChargeFields')]
    public function testManualChargeRequiresField(string $field): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $data = ['organization_id' => $employee->organization_id, ...$this->manualCharge()];

        unset($data[$field]);

        $this
            ->rejectedPayment($voucher, $headers, $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    /**
     * @return array
     */
    public static function requiredManualChargeFields(): array
    {
        return [
            'category' => ['product_category_id'],
            'organization' => ['organization_id'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRejectsAChildCategory(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $data = ['organization_id' => $employee->organization_id, ...$this->manualCharge()];

        $data['product_category_id'] = $this->makeProductCategory($data['product_category_id'])->id;

        $this
            ->rejectedPayment($voucher, $headers, $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_category_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRejectsAVoucherOverride(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $otherVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 40);

        $data = [
            'organization_id' => $employee->organization_id,
            ...$this->manualCharge(),
            'voucher_id' => $otherVoucher->id,
        ];

        $this
            ->rejectedPayment($voucher, $headers, $data, $otherVoucher)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRejectsAnExternalAmount(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);

        $data = [
            'organization_id' => $employee->organization_id,
            ...$this->manualCharge(),
            'amount_external' => 10,
        ];

        $this
            ->rejectedPayment($voucher, $headers, $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount_external');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIssuedProductVoucherCannotBeChargedAsAManualAmount(): void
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

        $issuedProductVoucher = $this->makeTestProductVoucher(
            $voucher->fund,
            $voucher->identity,
            productId: $product->id,
        );

        $this
            ->apiGetProviderVoucherScan($issuedProductVoucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.can_charge_amount', false)
            ->assertJsonPath('data.purchasable_products_count', 1);

        $this
            ->rejectedPayment($issuedProductVoucher, $headers, [...$providerParams, ...$this->manualCharge()])
            ->assertNotFound();

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRemovingBudgetPermissionAfterScanPreventsTheCharge(): void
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

        $this
            ->apiGetProviderVoucherScan($voucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.can_charge_amount', true);

        $fundProvider->update(['allow_budget' => false]);

        $this->rejectedPayment($voucher, $headers, [...$providerParams, ...$this->manualCharge()])->assertNotFound();

        $products = $this->apiGetProviderVoucherProducts($voucher->address, $headers, $providerParams);

        $this->assertListIds($products, [$product->id]);
    }
}
