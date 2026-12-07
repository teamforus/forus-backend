<?php

namespace Tests\Feature\AppProvider;

use App\Models\Voucher;
use App\Models\VoucherTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Throwable;

class ProviderPassBudgetPaymentTest extends TestCase
{
    use MakesProviderPassCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRecordsCategoryAndSeparatelyCollectedPayment(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $data = $this->manualCharge($voucher);

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                ...$data,
                'amount_extra' => '3.00',
                'amount_extra_payment_method' => 'card',
                'note' => 'Receipt 1042',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount_extra', '3.00')
            ->assertJsonPath('data.amount_extra_payment_method', 'card')
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('50.00', $voucher->fresh()->amount_available);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('3.00', currency_format($transaction->amount_extra_cash));
        $this->assertSame('card', $transaction->amount_extra_payment_method->value);
        $this->assertSame($data['product_category_id'], $transaction->product_category_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($provider->id, $transaction->organization_id);

        $employee = $provider->findEmployee($provider->identity_address);

        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertTrue($transaction->notes()->where(['group' => 'provider', 'message' => 'Receipt 1042'])->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRejectsAChildCategory(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $data = $this->manualCharge($voucher);
        $data['product_category_id'] = $this->makeProductCategory($data['product_category_id'])->id;

        $this->assertPaymentRejected($pass, $headers, $voucher, [...$providerParams, ...$data], 'product_category_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeRejectsAnAmountAboveAvailableBalance(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$providerParams,
            ...$this->manualCharge($voucher),
            'amount' => '61.00',
            'amount_extra' => '1.00',
            'amount_extra_payment_method' => 'cash',
        ], 'amount');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherRemovedFromPassCannotBeCharged(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher, 'fund' => $fund] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $this
            ->apiGetProviderPassBudgetVouchers($pass, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id);

        $pass->types()->firstOrFail()->funds()->detach($fund->id);

        $this->assertPaymentRejected($pass, $headers, $voucher, [...$providerParams, ...$this->manualCharge($voucher)]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testManualChargeWithoutExtraPaymentDebitsOnlyTheEnteredAmount(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $id = $this
            ->payWithPass($pass, $headers, [...$providerParams, ...$this->manualCharge($voucher)])
            ->assertCreated()
            ->assertJsonPath('data.amount_extra', '0.00')
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('50.00', $voucher->fresh()->amount_available);
        $this->assertNull($transaction->amount_extra_payment_method);
    }

    /**
     * @param array $extra
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidChargeInputs')]
    public function testManualChargeRejectsIncompatiblePaymentInputs(array $extra, string $field): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $data = [...$this->manualCharge($voucher), ...$extra];

        if ($field === 'product_category_id') {
            unset($data['product_category_id']);
        }

        $this->assertPaymentRejected($pass, $headers, $voucher, [...$providerParams, ...$data], $field);
    }

    /**
     * @return array
     */
    public static function invalidChargeInputs(): array
    {
        return [
            'missing category' => [[], 'product_category_id'],
            'product' => [['product_id' => 1], 'product_id'],
            'reservation' => [['reservation_id' => 1], 'reservation_id'],
            'checkout price' => [['checkout_price' => 10], 'checkout_price'],
            'external collection' => [['amount_external' => 2], 'amount_external'],
            'external method' => [['amount_external_payment_method' => 'cash'], 'amount_external_payment_method'],
            'extra without method' => [['amount_extra' => 2], 'amount_extra_payment_method'],
            'method without extra' => [['amount_extra_payment_method' => 'cash'], 'amount_extra_payment_method'],
        ];
    }

    /**
     * @param Voucher $voucher
     * @return array
     */
    private function manualCharge(Voucher $voucher): array
    {
        return [
            'voucher_id' => $voucher->id,
            'amount' => '10.00',
            'product_category_id' => $this->makeProductCategory()->id,
        ];
    }
}
