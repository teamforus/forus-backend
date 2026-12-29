<?php

namespace Tests\Feature\AppProvider;

use App\Models\FundProvider;
use App\Models\Voucher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Throwable;

class ProviderVoucherCheckoutTest extends TestCase
{
    use MakesProviderVoucherCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanResolvesBothAddressesAndTheEnabledPhysicalCardToTheSameVoucher(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];
        $cardCode = $this->linkPhysicalCard($voucher);

        foreach ([$voucher->address, $voucher->address_with_confirmation, $cardCode] as $credential) {
            $this
                ->apiGetProviderVoucherScan($credential, $headers, $providerParams)
                ->assertOk()
                ->assertJsonPath('data.id', $voucher->id)
                ->assertJsonPath('data.fund.id', $voucher->fund->id)
                ->assertJsonPath('data.type', 'regular')
                ->assertJsonPath('data.balance', '60.00')
                ->assertJsonPath('data.balance_locale', currency_format_locale(60))
                ->assertJsonPath('data.can_charge_amount', true);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDisabledPhysicalCardCannotBeUsedForDirectCheckout(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $cardCode = $this->linkPhysicalCard($voucher);
        $voucher->fund->fund_config->update(['allow_physical_cards' => false]);
        $before = $this->paymentState($voucher);

        $this->apiGetProviderVoucherScan($cardCode, $headers, $providerParams)->assertNotFound();
        $this->payWithVoucher($cardCode, $headers, [...$providerParams, ...$this->manualCharge()])->assertNotFound();
        $this->assertSame($before, $this->paymentState($voucher));
        $this->apiGetProviderVoucherScan($voucher->address, $headers, $providerParams)->assertOk();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCheckoutRequiresScanPermissionForTheSelectedOrganization(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $otherProvider = $this->makeTestProviderOrganization($this->makeIdentity());
        $offer = $this->makeTestProduct($otherProvider);
        $this->addProductToFund($voucher->fund, $offer, false);
        $otherProviderParams = ['organization_id' => $otherProvider->id];
        $address = $voucher->address;
        $before = $this->paymentState($voucher);

        $this->apiGetProviderVoucherScan($address, $headers, $otherProviderParams)->assertNotFound();
        $this->apiGetProviderVoucherProducts($address, $headers, $otherProviderParams)->assertNotFound();
        $this->apiGetProviderVoucherReservations($address, $headers, $otherProviderParams)->assertNotFound();
        $this->apiGetProviderVoucherProductQuote($address, $headers, $otherProviderParams, $offer)->assertNotFound();
        $this->payWithVoucher($address, $headers, [...$otherProviderParams, ...$this->manualCharge()])->assertNotFound();

        $this->assertSame($before, $this->paymentState($voucher));

        $this->apiGetProviderVoucherScan($address, $headers, $providerParams)->assertOk();
    }

    /**
     * @param string|null $state
     * @param string $error
     * @throws Throwable
     * @return void
     */
    #[DataProvider('providerStates')]
    public function testNoActionsReportsTheSelectedProvidersFundApplicationState(?string $state, string $error): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        if ($state === null) {
            $fundProvider->delete();
        } else {
            $fundProvider->update(['state' => $state, 'allow_budget' => false]);
        }

        $address = $voucher->address;

        foreach ([
            $this->apiGetProviderVoucherScan($address, $headers, $providerParams),
            $this->apiGetProviderVoucherProducts($address, $headers, $providerParams),
            $this->apiGetProviderVoucherReservations($address, $headers, $providerParams),
            $this->rejectedPayment($voucher, $headers, [...$providerParams, ...$this->manualCharge()]),
        ] as $response) {
            $response->assertForbidden()->assertJsonPath('error', $error);
            $this->assertNotEmpty($response->json('message'));
        }
    }

    /**
     * @return array
     */
    public static function providerStates(): array
    {
        return [
            'no application' => [null, 'provider_not_applied'],
            'pending' => [FundProvider::STATE_PENDING, 'provider_pending'],
            'rejected' => [FundProvider::STATE_REJECTED, 'provider_declined'],
            'unsubscribed' => [FundProvider::STATE_UNSUBSCRIBED, 'provider_unsubscribed'],
            'accepted without actions' => [FundProvider::STATE_ACCEPTED, 'no_available_actions'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDeactivatedVoucherCannotBeChargedAfterASuccessfulScan(): void
    {
        ['voucher' => $voucher, 'employee' => $employee] = $this->makeVoucherCheckout();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $this
            ->apiGetProviderVoucherScan($voucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.can_charge_amount', true);

        $voucher->update(['state' => Voucher::STATE_DEACTIVATED]);

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, ...$this->manualCharge()])
            ->assertForbidden()
            ->assertJsonPath('error', 'voucher_inactive')
            ->assertJsonPath('message', __('vouchers.checkout.voucher_inactive'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanCountsMatchOnlyTheProductsAndReservationsAvailableOnTheScannedVoucher(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $bike = $this->makeTestProduct($employee->organization, attributes: ['name' => 'Bicycle']);
        $lock = $this->makeTestProduct($employee->organization, attributes: ['name' => 'Lock']);

        $this->approveCheckoutOffer($fundProvider, $bike, ['limit_per_identity' => 2]);
        $this->approveCheckoutOffer($fundProvider, $lock, ['limit_per_identity' => 2]);

        $reservation = $voucher->reserveProduct($bike);

        $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 60)->reserveProduct($lock);

        $otherProviderProduct = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->addProductToFund($voucher->fund, $otherProviderProduct, false);
        $voucher->reserveProduct($otherProviderProduct);

        $otherFund = $this->makeTestFund($voucher->fund->organization);
        $this->addProductToFund($otherFund, $this->makeTestProduct($employee->organization), false);

        $address = $voucher->address;

        $this
            ->apiGetProviderVoucherScan($address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.can_charge_amount', true)
            ->assertJsonPath('data.purchasable_products_count', 2)
            ->assertJsonPath('data.redeemable_reservations_count', 1);

        $reservations = $this->apiGetProviderVoucherReservations($address, $headers, $providerParams);

        $this->assertListIds($reservations, [$reservation->id]);

        $reservations
            ->assertJsonPath('data.0.code', $reservation->code)
            ->assertJsonPath('data.0.product_name', $bike->name)
            ->assertJsonPath('data.0.fund_organization_name', $voucher->fund->organization->name);

        $products = $this->apiGetProviderVoucherProducts($address, $headers, $providerParams);

        $this->assertListIds($products, [$bike->id, $lock->id]);

        foreach ([1 => $bike, 2 => $lock] as $page => $product) {
            $params = [...$providerParams, 'page' => $page, 'per_page' => 1];

            $this
                ->apiGetProviderVoucherProducts($address, $headers, $params)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.id', $product->id);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductOnlyApprovalAllowsScanWithAnEmptyReservationList(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];
        $offer = $this->makeTestProduct($employee->organization);

        $this->approveCheckoutOffer($fundProvider, $offer);
        $fundProvider->update(['allow_budget' => false, 'allow_products' => false]);

        $address = $voucher->address;

        $this
            ->apiGetProviderVoucherScan($address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.balance', null)
            ->assertJsonPath('data.balance_locale', null)
            ->assertJsonPath('data.can_charge_amount', false)
            ->assertJsonPath('data.purchasable_products_count', 1)
            ->assertJsonPath('data.redeemable_reservations_count', 0);

        $products = $this->apiGetProviderVoucherProducts($address, $headers, $providerParams);

        $this->assertListIds($products, [$offer->id]);
        $this->assertListIds($this->apiGetProviderVoucherReservations($address, $headers, $providerParams), []);
    }
}
