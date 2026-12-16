<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\FundProviderProduct;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Testing\TestResponse;
use Throwable;

trait MakesProviderCheckout
{
    use DatabaseTransactions;
    use MakesTestVouchers;

    private int $paymentAttempt = 0;

    /**
     * @param Voucher $voucher
     * @param FundProviderProduct $approval
     * @param string $type
     * @param string $discount
     * @throws Throwable
     * @return ProductReservation
     */
    protected function makeUnpricedReservation(
        Voucher $voucher,
        FundProviderProduct $approval,
        string $type,
        string $discount,
    ): ProductReservation {
        $reservation = $voucher->product_reservations()->create([
            'code' => ProductReservation::makeCode(),
            'fund_provider_product_id' => $approval->id,
            'product_id' => $approval->product_id,
            'payment_source' => 'external',
            'price_type' => $type,
            'price_discount' => $discount,
            'price' => 0,
            'amount' => 0,
            'amount_voucher' => 0,
            'amount_extra' => 0,
            'state' => ProductReservation::STATE_PENDING,
        ]);

        $reservation->makeVoucher();

        return $reservation;
    }

    /**
     * @param Fund $fund
     * @param Identity $owner
     * @throws Throwable
     * @return array{provider: Organization, fundProvider: FundProvider, voucher: Voucher}
     */
    protected function makeCheckoutModels(Fund $fund, Identity $owner): array
    {
        $fund->fund_config->forceFill(['show_payment_source' => true])->save();

        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $fundProvider = $this->makeTestFundProvider($provider, $fund);
        $fundProvider->update(['allow_products' => false]);
        $voucher = $this->makeTestVoucher($fund, $owner, amount: 60);

        Config::set('forus.transactions.max_amount_extra_cash', 100);

        return compact('provider', 'fundProvider', 'voucher');
    }

    /**
     * @param FundProvider $fundProvider
     * @param Product $product
     * @param array $attributes
     * @throws Throwable
     * @return FundProviderProduct
     */
    protected function approveCheckoutOffer(
        FundProvider $fundProvider,
        Product $product,
        array $attributes = [],
    ): FundProviderProduct {
        $this->addProductToFund($fundProvider->fund, $product, false);
        $productApproval = $product
            ->fund_provider_products()
            ->where('fund_provider_id', $fundProvider->id)
            ->firstOrFail();

        $productApproval->update($attributes);

        return $productApproval;
    }

    /**
     * @param Voucher $voucher
     * @param Organization $provider
     * @param array $headers
     * @param string $amount
     * @return void
     */
    protected function spendFromFundingVoucher(
        Voucher $voucher,
        Organization $provider,
        array $headers,
        string $amount,
    ): void {
        $this->useNextPaymentIp();

        $id = $this
            ->apiStoreProviderVoucherPayment($voucher->address, $headers, [
                'organization_id' => $provider->id,
                'product_category_id' => $this->makeProductCategory()->id,
                'amount' => $amount,
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', $amount)
            ->json('data.id');

        $this->assertTrue($voucher->transactions()->whereKey($id)->exists());
    }

    /**
     * @param TestResponse $response
     * @param int[] $expected
     * @return void
     */
    protected function assertListIds(TestResponse $response, array $expected): void
    {
        $response->assertOk()->assertJsonPath('meta.total', count($expected));

        $this->assertEqualsCanonicalizing($expected, array_column($response->json('data'), 'id'));
    }

    /**
     * @return void
     */
    protected function useNextPaymentIp(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.' . ++$this->paymentAttempt]);
    }
}
