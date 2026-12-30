<?php

namespace Tests\Feature\AppProvider;

use App\Models\Permission;
use App\Models\VoucherTransaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class ProviderTransactionHistoryTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestFunds;
    use MakesTestVouchers;

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsOnlyProviderTransactionsMadeByTheEmployeeInTheSelectedOrganization(): void
    {
        $identity = $this->makeIdentity();
        $firstProvider = $this->makeTestOrganization($this->makeIdentity());
        $secondProvider = $this->makeTestOrganization($this->makeIdentity());
        $scanPermission = [Permission::SCAN_VOUCHERS];

        $firstEmployee = $this->makeTestEmployeeWithPermissions($firstProvider, $scanPermission, $identity);
        $secondEmployee = $this->makeTestEmployeeWithPermissions($secondProvider, $scanPermission, $identity);
        $colleague = $this->makeTestEmployeeWithPermissions($firstProvider, $scanPermission);
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), amount: 100);

        $payments = [];

        foreach ([$firstEmployee, $secondEmployee, $colleague] as $index => $employee) {
            $payments[$employee->id] = $voucher->makeTransaction([
                'employee_id' => $employee->id,
                'organization_id' => $employee->organization_id,
                'target' => VoucherTransaction::TARGET_PROVIDER,
                'amount' => 10 + $index,
            ]);
        }

        $voucher->makeTransaction([
            'employee_id' => $firstEmployee->id,
            'organization_id' => $firstProvider->id,
            'target' => VoucherTransaction::TARGET_PROVIDER,
            'initiator' => VoucherTransaction::INITIATOR_SPONSOR,
            'amount' => 13,
        ]);

        $headers = $this->makeProviderAppHeaders($identity);

        foreach ([$firstEmployee, $secondEmployee] as $employee) {
            $transaction = $payments[$employee->id];

            $this
                ->apiGetProviderTransactions($headers, ['organization_id' => $employee->organization_id])
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $transaction->id)
                ->assertJsonPath('data.0.organization_id', $employee->organization_id)
                ->assertJsonPath('data.0.amount', currency_format($transaction->amount));
        }
    }

    /**
     * @param bool $selectUnauthorizedOrganization
     * @return void
     */
    #[DataProvider('invalidOrganizationSelections')]
    public function testTransactionHistoryRequiresAnOrganizationWhereTheEmployeeCanScan(
        bool $selectUnauthorizedOrganization,
    ): void {
        $provider = $this->makeTestOrganization($this->makeIdentity());
        $employee = $this->makeTestEmployeeWithPermissions($provider, [Permission::SCAN_VOUCHERS]);
        $viewOnly = $this->makeTestOrganization($this->makeIdentity());

        $this->makeTestEmployeeWithPermissions($viewOnly, [Permission::VIEW_FUNDS], $employee->identity);

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = $selectUnauthorizedOrganization ? ['organization_id' => $viewOnly->id] : [];

        $this
            ->apiGetProviderTransactions($headers, $params)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization_id');
    }

    /**
     * @return array
     */
    public static function invalidOrganizationSelections(): array
    {
        return [
            'organization omitted' => [false],
            'membership without scan permission' => [true],
        ];
    }
}
