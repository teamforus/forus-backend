<?php

namespace Tests\Traits;

use App\Models\Employee;
use App\Models\FundProvider;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Testing\TestResponse;
use Throwable;

trait MakesProviderVoucherCheckout
{
    use MakesProviderCheckout;
    use MakesTestFunds;

    /**
     * @throws Throwable
     * @return array{provider: Organization, fundProvider: FundProvider, voucher: Voucher, employee: Employee}
     */
    protected function makeVoucherCheckout(): array
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['voucher_amount_visible' => true]);
        $fixture = $this->makeCheckoutModels($fund, $this->makeIdentity());
        $employee = $this->makeTestEmployeeWithPermissions($fixture['provider'], [Permission::SCAN_VOUCHERS]);

        return [...$fixture, 'employee' => $employee];
    }

    /**
     * @param Voucher $voucher
     * @return string
     */
    protected function linkPhysicalCard(Voucher $voucher): string
    {
        $voucher->fund->fund_config->update(['allow_physical_cards' => true]);

        $code = $this->faker->unique()->numerify('############');
        $voucher->physical_cards()->create(['code' => $code]);

        return $code;
    }

    /**
     * @return array
     */
    protected function manualCharge(): array
    {
        return ['amount' => '10.00', 'product_category_id' => $this->makeProductCategory()->id];
    }

    /**
     * @param string $credential
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function payWithVoucher(string $credential, array $headers, array $data): TestResponse
    {
        $this->useNextPaymentIp();

        return $this->apiStoreProviderVoucherPayment($credential, $headers, $data);
    }

    /**
     * @param Voucher $voucher
     * @return array{string, int}
     */
    protected function paymentState(Voucher $voucher): array
    {
        return [$voucher->fresh()->amount_available, $voucher->transactions()->count()];
    }

    /**
     * @param Voucher $scannedVoucher
     * @param array $headers
     * @param array $data
     * @param Voucher ...$related
     * @return TestResponse
     */
    protected function rejectedPayment(
        Voucher $scannedVoucher,
        array $headers,
        array $data,
        Voucher ...$related,
    ): TestResponse {
        $vouchers = [$scannedVoucher, ...$related];
        $before = array_map($this->paymentState(...), $vouchers);

        $response = $this->payWithVoucher($scannedVoucher->address, $headers, $data);

        $this->assertSame($before, array_map($this->paymentState(...), $vouchers));

        return $response;
    }

    /**
     * @param TestResponse $response
     * @param Voucher $payingVoucher
     * @param Employee $employee
     * @param Product|null $product
     * @return VoucherTransaction
     */
    protected function assertRecordedPayment(
        TestResponse $response,
        Voucher $payingVoucher,
        Employee $employee,
        ?Product $product = null,
    ): VoucherTransaction {
        $transaction = VoucherTransaction::findOrFail($response->assertCreated()->json('data.id'));

        $this->assertSame($payingVoucher->id, $transaction->voucher_id);
        $this->assertSame($employee->organization_id, $transaction->organization_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame($product?->id, $transaction->product_id);
        $this->assertSame(VoucherTransaction::TARGET_PROVIDER, $transaction->target);
        $this->assertNull($transaction->voucher_pass_id);

        $response
            ->assertJsonPath('data.organization_id', $employee->organization_id)
            ->assertJsonPath('data.product_id', $product?->id)
            ->assertJsonPath('data.amount', currency_format($transaction->amount))
            ->assertJsonPath('data.amount_extra', currency_format($transaction->amount_extra_cash))
            ->assertJsonPath('data.amount_external', $transaction->amount_external)
            ->assertJsonPath('data.payment_source', $transaction->payment_source->value)
            ->assertJsonPath('data.amount_extra_payment_method', $transaction->amount_extra_payment_method?->value)
            ->assertJsonPath(
                'data.amount_external_payment_method',
                $transaction->amount_external_payment_method?->value,
            );

        return $transaction;
    }
}
