<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Voucher;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Testing\TestResponse;
use Throwable;

trait MakesProviderPassCheckout
{
    use MakesProviderCheckout;
    use MakesTestVoucherPasses;

    /**
     * @throws Throwable
     * @return array{
     *     pass: VoucherPass, fund: Fund, owner: Identity, provider: Organization, fundProvider: FundProvider,
     *     voucher: Voucher,
     * }
     */
    protected function makePassCheckout(): array
    {
        ['sharedPass' => $pass, 'fund' => $fund, 'owner' => $owner] = $this->makeRequesterPassFixture();

        return [...$this->makeCheckoutModels($fund, $owner), 'pass' => $pass, 'fund' => $fund, 'owner' => $owner];
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param array $data
     * @return TestResponse
     */
    protected function payWithPass(VoucherPass $pass, array $headers, array $data): TestResponse
    {
        $this->useNextPaymentIp();

        return $this->apiStoreProviderPassPayment($pass, $headers, $data);
    }

    /**
     * @param VoucherPass $pass
     * @param array $headers
     * @param Voucher $voucher
     * @param array $data
     * @param string|null $field
     * @return void
     */
    protected function assertPaymentRejected(
        VoucherPass $pass,
        array $headers,
        Voucher $voucher,
        array $data,
        ?string $field = null,
    ): void {
        $balance = $voucher->fresh()->amount_available;
        $count = $voucher->transactions()->count();

        $response = $this->payWithPass($pass, $headers, $data);

        if ($field === null) {
            $response->assertNotFound();
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertSame($count, $voucher->transactions()->count());
        $this->assertSame($balance, $voucher->fresh()->amount_available);
    }
}
