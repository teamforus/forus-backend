<?php

namespace Tests\Feature\AppProvider;

use App\Models\FundProductLimit;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Tests\Traits\MakesTestFundProductLimits;
use Throwable;

class ProviderPassProductPaymentTest extends TestCase
{
    use MakesProviderPassCheckout;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testDiscountPurchaseRespectsRemainingAmountLimit(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $other = $this->makeTestProduct($provider, 10);
        $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'voucher',
            'limit_per_identity' => 3,
        ]);

        $this->approveCheckoutOffer($fundProvider, $other);
        $this->makeFundProductLimit($voucher->fund, limit: 40, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $choices = fn (string $price) => $this->apiGetProviderPassProductVoucherChoices(
            $pass,
            $headers,
            [...$params, 'checkout_price' => $price],
            $product,
        )->assertOk();

        $quote = $choices('50.00')
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.quote.amount_voucher', '40.00')
            ->json('data.0.quote');

        $voucher->reserveProduct($other);
        $this->assertSame('50.00', $voucher->fresh()->amount_available);

        $choices('50.00')->assertJsonPath('data', []);

        $payment = [...$params, ...$this->purchase($voucher, $product)];
        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$payment,
            'checkout_price' => '50.00',
            'quote' => $quote,
        ]);

        $quote = $choices('25.00')->assertJsonPath('data.0.quote.amount_voucher', '20.00')->json('data.0.quote');
        $this
            ->payWithPass($pass, $headers, [...$payment, 'checkout_price' => '25.00', 'quote' => $quote])
            ->assertCreated();

        $this->assertSame('30.00', $voucher->fresh()->amount_available);

        $choices('12.50')->assertJsonPath('data.0.quote.amount_voucher', '10.00');
        $choices('12.51')->assertJsonPath('data', []);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testHiddenBalanceStillQuotesAndRecordsTheSubsidizedShortfall(): void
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

        $fund->fund_config->update(['voucher_amount_visible' => false]);
        $product = $this->makeTestProduct($provider, 100);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_type' => 'subsidy', 'amount' => 30]);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonStructure(['data' => [['balance', 'balance_locale']]])
            ->assertJsonPath('data.0.balance', null)
            ->assertJsonPath('data.0.balance_locale', null)
            ->assertJsonPath('data.0.user_price', '70.00')
            ->assertJsonPath('data.0.amount_voucher', '60.00')
            ->assertJsonPath('data.0.amount_extra', '10.00')
            ->json('data.0.quote');

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                ...$this->purchase($voucher, $product),
                'quote' => $quote,
                'amount_extra_payment_method' => 'card',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', '90.00')
            ->assertJsonPath('data.amount_extra', '10.00')
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('90.00', currency_format($transaction->amount));
        $this->assertSame('100.00', $transaction->product_price);
        $this->assertSame('60.00', $transaction->amount_voucher);
        $this->assertSame('10.00', currency_format($transaction->amount_extra_cash));
        $this->assertSame('card', $transaction->amount_extra_payment_method->value);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCheckoutUsesTheLatestApprovalForTheSelectedFundAndProvider(): void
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

        $product = $this->makeTestProduct($provider, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $first = $this->approveCheckoutOffer($fundProvider, $product);
        $latest = $first->replicate();

        $latest->forceFill(['payment_source' => 'external', 'created_at' => $first->created_at])->save();

        $outside = $this->makeTestFund($fund->organization);
        $otherApproval = $this->makeTestFundProvider($provider, $outside);

        $first
            ->replicate()
            ->forceFill(['fund_provider_id' => $otherApproval->id, 'created_at' => now()->addMinute()])
            ->save();

        $fund->update(['external_payment_min_voucher_balance' => 61]);

        $this
            ->apiGetProviderPassProductVoucherChoices(
                $pass,
                $headers,
                [...$providerParams, 'checkout_price' => 40],
                $product,
            )
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$providerParams,
            ...$this->purchase($voucher, $product),
            'checkout_price' => 40,
            'quote' => [
                'payment_source' => 'external',
                'user_price' => '32.00',
                'amount_voucher' => '0.00',
                'amount_extra' => '0.00',
                'amount_external' => '32.00',
            ],
            'amount_external_payment_method' => 'cash',
        ]);

        $fund->update(['external_payment_min_voucher_balance' => 60]);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices(
                $pass,
                $headers,
                [...$providerParams, 'checkout_price' => 40],
                $product,
            )
            ->assertOk()
            ->assertJsonPath('data.0.payment_source', 'external')
            ->assertJsonPath('data.0.amount_external', '32.00')
            ->json('data.0.quote');

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                ...$this->purchase($voucher, $product),
                'checkout_price' => 40,
                'quote' => $quote,
                'amount_external_payment_method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment_source', 'external')
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame($latest->id, $transaction->fund_provider_product_id);
        $this->assertSame('40.00', $transaction->price_before_discount);
        $this->assertSame('32.00', $transaction->price_after_discount);
        $this->assertSame('32.00', $transaction->amount_external);
        $this->assertSame('cash', $transaction->amount_external_payment_method->value);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductPurchaseRejectsAChangedVoucherShortfall(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 70);
        $this->approveCheckoutOffer($fundProvider, $product);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.0.amount_extra', '10.00')
            ->json('data.0.quote');

        $voucher->update(['amount' => 55]);

        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$providerParams,
            ...$this->purchase($voucher, $product),
            'quote' => $quote,
            'amount_extra_payment_method' => 'cash',
        ], 'quote');

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductPurchaseRejectsAChangedExternalAmount(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 70);

        $approval = $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
            'payment_type' => 'subsidy',
            'amount' => 10,
        ]);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.0.amount_external', '60.00')
            ->json('data.0.quote');

        $approval->update(['amount' => 20]);

        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$providerParams,
            ...$this->purchase($voucher, $product),
            'quote' => $quote,
            'amount_external_payment_method' => 'cash',
        ], 'quote');

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIssuedProductVoucherPaysItsIssuedValue(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 25);

        $this->approveCheckoutOffer($fundProvider, $product);

        $issued = $this->makeTestProductVoucher($fund, $owner, productId: $product->id, price: 25);

        $product->update(['price' => 30]);

        $choices = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data');

        $choice = collect($choices)->firstWhere('id', $issued->id);
        $this->assertSame('25.00', $choice['amount_voucher']);

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                'voucher_id' => $issued->id,
                'product_id' => $product->id,
                'quote' => $choice['quote'],
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame($issued->id, $transaction->voucher_id);
        $this->assertSame('25.00', $transaction->product_price);
        $this->assertSame('25.00', currency_format($transaction->amount));
        $this->assertSame('25.00', $transaction->amount_voucher);
        $this->assertSame(1, $issued->transactions()->count());

        $availableChoices = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data');

        $this->assertNotContains($issued->id, array_column($availableChoices, 'id'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFullySubsidizedExternalPurchaseCollectsNothing(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 30);

        $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
            'payment_type' => 'subsidy',
            'amount' => 30,
        ]);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.0.amount_external', '0.00')
            ->json('data.0.quote');

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                ...$this->purchase($voucher, $product),
                'quote' => $quote,
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('30.00', currency_format($transaction->amount));
        $this->assertSame('30.00', $transaction->product_price);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFullySubsidizedPurchaseRejectsAnExternalQuoteAfterSwitchToVoucher(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;
        $product = $this->makeTestProduct($provider, 30);
        $offer = ['id' => $product->id, 'payment_type' => 'subsidy', 'amount' => 30];

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[...$offer, 'payment_source' => 'external']],
        ], $sponsor->identity);

        $original = $product->getFundProviderProduct($voucher->fund);

        $externalQuote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.quote.payment_source', 'external')
            ->assertJsonPath('data.0.quote.user_price', '0.00')
            ->assertJsonPath('data.0.quote.amount_voucher', '0.00')
            ->assertJsonPath('data.0.quote.amount_extra', '0.00')
            ->assertJsonPath('data.0.quote.amount_external', '0.00')
            ->json('data.0.quote');

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[...$offer, 'payment_source' => 'voucher']],
        ], $sponsor->identity);

        $replacement = $product->getFundProviderProduct($voucher->fund);
        $payment = [...$params, ...$this->purchase($voucher, $product)];

        $this->assertSoftDeleted($original);
        $this->assertNotSame($original->id, $replacement->id);

        $this->assertPaymentRejected($pass, $headers, $voucher, [...$payment, 'quote' => $externalQuote], 'quote');

        $this->assertSame(0, $product->countSold());

        $voucherQuote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.0.id', $voucher->id)
            ->assertJsonPath('data.0.quote.payment_source', 'voucher')
            ->assertJsonPath('data.0.quote.user_price', '0.00')
            ->assertJsonPath('data.0.quote.amount_voucher', '0.00')
            ->assertJsonPath('data.0.quote.amount_extra', '0.00')
            ->assertJsonPath('data.0.quote.amount_external', null)
            ->json('data.0.quote');

        $id = $this
            ->payWithPass($pass, $headers, [...$payment, 'quote' => $voucherQuote])
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $provider->id)
            ->assertJsonPath('data.product_id', $product->id)
            ->json('data.id');

        $transaction = $voucher->transactions()->sole();
        $employee = $provider->findEmployee($provider->identity_address);

        $this->assertSame($id, $transaction->id);
        $this->assertSame($replacement->id, $transaction->fund_provider_product_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($voucher->id, $transaction->voucher_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('30.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
        $this->assertSame(1, $product->countSold());
        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testInformationalPurchaseDebitsOnlyTheUnsubsidizedPrice(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_INFORMATIONAL,
            'unlimited_stock' => true,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'subsidy',
                'payment_source' => 'voucher',
                'amount' => 10,
            ]],
        ], $sponsor->identity);

        $approval = $product->getFundProviderProduct($voucher->fund);

        $this
            ->apiGetProviderPassProducts($pass, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.checkout_price_required', true);

        $params['checkout_price'] = '45.00';

        $choices = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $params, $product)
            ->assertOk()
            ->json('data');

        $choice = collect($choices)->sole('id', $voucher->id);

        $this->assertSame('voucher', $choice['quote']['payment_source']);
        $this->assertSame('35.00', $choice['quote']['user_price']);
        $this->assertSame('35.00', $choice['quote']['amount_voucher']);
        $this->assertSame('0.00', $choice['quote']['amount_extra']);
        $this->assertNull($choice['quote']['amount_external']);

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$params,
                ...$this->purchase($voucher, $product),
                'quote' => $choice['quote'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $provider->id)
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.amount', '45.00')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->json('data.id');

        $transaction = $voucher->transactions()->sole();
        $employee = $provider->findEmployee($provider->identity_address);

        $this->assertSame($id, $transaction->id);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($voucher->id, $transaction->voucher_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('45.00', $transaction->price_before_discount);
        $this->assertSame('45.00', $transaction->price_after_discount);
        $this->assertSame('45.00', $transaction->product_price);
        $this->assertSame('45.00', currency_format($transaction->amount));
        $this->assertSame('35.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame('25.00', $voucher->fresh()->amount_available);
        $this->assertSame(1, $product->countSold());
        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalOfferOnlyListsVouchersFromFundsAllowingExternalPayments(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $eligible,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $disabledFund = $this->makeTestFund($fund->organization);
        $pass->type()->firstOrFail()->funds()->attach($disabledFund->id);
        $this->addProductToFund($disabledFund, $product, false);
        $product->getFundProviderProduct($disabledFund)->update(['payment_source' => 'external']);
        $blocked = $this->makeTestVoucher($disabledFund, $owner, amount: 60);

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];

        $choices = $this->apiGetProviderPassProductVoucherChoices($pass, $headers, $params, $product);

        $this->assertListIds($choices, [$eligible->id]);
        $choices->assertJsonPath('data.0.payment_source', 'external');

        $this->assertPaymentRejected($pass, $headers, $blocked, [
            ...$params,
            ...$this->purchase($blocked, $product),
            'quote' => $choices->json('data.0.quote'),
            'amount_external_payment_method' => 'cash',
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductPurchaseRejectsAVoucherThatCannotBuyTheSelectedOffer(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'voucher' => $voucher,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);
        $other = $this->makeTestFund($fund->organization);

        $pass->type()->firstOrFail()->funds()->attach($other->id);
        $this->addProductToFund($other, $product, false);

        $eligible = $this->makeTestVoucher($other, $owner, amount: 60);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $eligible->id)
            ->json('data.0.quote');

        $this->assertPaymentRejected($pass, $headers, $voucher, [
            ...$providerParams,
            ...$this->purchase($voucher, $product),
            'quote' => $quote,
        ]);
        $this->assertSame('60.00', $eligible->fresh()->amount_available);
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @param bool $external
     * @param array $fields
     * @param string $error
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidPurchaseInputs')]
    public function testProductPurchaseRejectsIncompatiblePaymentInputs(
        bool $external,
        array $fields,
        string $error,
    ): void {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, $external ? 10 : 70);

        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => $external ? 'external' : 'voucher']);

        $quote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data.0.quote');

        $this->assertPaymentRejected(
            $pass,
            $headers,
            $voucher,
            [...$providerParams, ...$this->purchase($voucher, $product), 'quote' => $quote, ...$fields],
            $error,
        );
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function invalidPurchaseInputs(): array
    {
        return [
            'external amount on voucher' => [false, ['amount_external' => 10], 'amount_external'],
            'extra on external' => [true, ['amount_extra' => 2], 'amount_extra'],
            'both amounts' => [true, ['amount_external' => 10, 'amount_extra' => 2], 'amount_external'],
            'external without method' => [true, [], 'amount_external_payment_method'],
            'extra without method' => [false, [], 'amount_extra_payment_method'],
            'external method on voucher purchase' => [
                false,
                ['amount_extra_payment_method' => 'cash', 'amount_external_payment_method' => 'cash'],
                'amount_external_payment_method',
            ],
            'forged source' => [false, ['payment_source' => 'external'], 'payment_source'],
            'manual amount' => [false, ['amount' => 10], 'amount'],
            'manual category' => [false, ['product_category_id' => 1], 'product_category_id'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductPurchaseValidatesCheckoutPriceByOfferType(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $fixed = $this->makeTestProduct($provider);

        $discount = $this->makeTestProduct($provider, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
        ]);

        $this->approveCheckoutOffer($fundProvider, $fixed);
        $this->approveCheckoutOffer($fundProvider, $discount);

        $discountQuote = $this
            ->apiGetProviderPassProductVoucherChoices(
                $pass,
                $headers,
                [...$providerParams, 'checkout_price' => 40],
                $discount,
            )
            ->assertOk()
            ->json('data.0.quote');

        $this->assertPaymentRejected(
            $pass,
            $headers,
            $voucher,
            [...$providerParams, ...$this->purchase($voucher, $discount), 'quote' => $discountQuote],
            'checkout_price',
        );

        $fixedQuote = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $fixed)
            ->assertOk()
            ->json('data.0.quote');

        $this->assertPaymentRejected(
            $pass,
            $headers,
            $voucher,
            [...$providerParams, ...$this->purchase($voucher, $fixed), 'quote' => $fixedQuote, 'checkout_price' => 20],
            'checkout_price',
        );

        $this->assertSame(0, $fixed->countSold());
        $this->assertSame(0, $discount->countSold());
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @return array
     */
    private function purchase(Voucher $voucher, Product $product): array
    {
        return ['voucher_id' => $voucher->id, 'product_id' => $product->id];
    }
}
