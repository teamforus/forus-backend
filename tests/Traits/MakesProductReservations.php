<?php

namespace Tests\Traits;

use App\Models\Fund;
use App\Models\FundProvider;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\ReservationExtraPayment;
use App\Models\ReservationField;
use App\Models\Traits\HasDbTokens;
use App\Models\Voucher;
use App\Scopes\Builders\FundProviderQuery;
use App\Scopes\Builders\ProductQuery;
use App\Services\MollieService\Interfaces\MollieServiceInterface;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

trait MakesProductReservations
{
    use WithFaker;
    use HasDbTokens;
    use MakesTestVouchers;
    use MakesTestProducts;
    use TestsReservations;

    /**
     * @var array
     */
    protected array $productReservationResourceStructure = [
        'id',
        'state',
        'state_locale',
        'amount',
        'code',
        'first_name',
        'last_name',
        'user_note',
        'created_at',
        'created_at_locale',
        'accepted_at',
        'accepted_at_locale',
        'rejected_at',
        'rejected_at_locale',
        'canceled_at',
        'canceled_at_locale',
        'expire_at',
        'expire_at_locale',
        'expired',
        'product',
        'fund',
        'voucher_transaction',
        'price',
        'price_locale',
    ];

    /**
     * @param Voucher $voucher
     * @throws Exception
     * @return Product
     */
    public function findProductForReservation(Voucher $voucher): Product
    {
        $product = ProductQuery::whereAvailableForVoucher(Product::query(), $voucher)->first();

        if (!$product) {
            return $this->createProductForReservation($voucher->fund->organization, [$voucher->fund]);
        }

        return $product;
    }

    /**
     * @param Organization $organization
     * @throws Throwable
     * @return ProductReservation
     */
    public function makeBudgetReservationInDb(Organization $organization): ProductReservation
    {
        $voucher = $this->makeTestVoucher($organization->funds[0]);
        $product = $this->findProductForReservation($voucher);

        $reservation = $voucher->reserveProduct(product: $product, extraData: [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'user_note' => '',
        ]);

        if ($reservation->product->autoAcceptsReservations()) {
            $reservation->acceptProvider();
        }

        return $reservation;
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param array $fields
     * @return ProductReservation
     */
    public function makeReservation(Voucher $voucher, Product $product, array $fields = []): ProductReservation
    {
        $response = $this->makeReservationStoreRequest($voucher, $product, [
            'first_name' => '',
            'last_name' => '',
            'user_note' => [],
        ]);

        $response->assertJsonValidationErrors([
            'first_name',
            'last_name',
            'user_note',
        ]);

        $response = $this->makeReservationStoreRequest($voucher, $product, $fields);
        $response->assertSuccessful();
        $response->assertJsonStructure(['data' => $this->productReservationResourceStructure]);

        $reservation = ProductReservation::find($response->json('data.id'));
        $this->assertNotNull($reservation);

        return $reservation;
    }

    /**
     * @param ProductReservation $reservation
     * @param Voucher $voucher
     * @param Product $product
     * @return void
     */
    protected function assertAcceptedProviderReservation(
        ProductReservation $reservation,
        Voucher $voucher,
        Product $product,
    ): void {
        $this->assertSame(ProductReservation::STATE_ACCEPTED, $reservation->state);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame($product->id, $reservation->product_id);
        $this->assertNotNull($reservation->voucher_transaction);
        $this->assertNotNull($reservation->product_voucher);
        $this->assertSame($voucher->id, $reservation->product_voucher->parent_id);
        $this->assertSame($reservation->product_voucher->id, $reservation->voucher_transaction->voucher_id);
        $this->assertSame($product->organization_id, $reservation->voucher_transaction->organization_id);
        $this->assertSame($reservation->price, $reservation->voucher_transaction->product_price);
        $this->assertEquals($product->price, $reservation->voucher_transaction->amount);
    }

    /**
     * @param Product $product
     * @param Voucher $voucher
     * @return array
     */
    protected function reservationFields(Product $product, Voucher $voucher): array
    {
        return [
            'product_id' => $product->id,
            'voucher_id' => $voucher->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ];
    }

    /**
     * Use a voucher with no prior reservations, child vouchers or transactions.
     *
     * @param Voucher $voucher
     * @param array $fields
     * @param array $quote
     * @param array $headers
     * @param string $error
     * @return void
     */
    protected function assertSelectionRejected(
        Voucher $voucher,
        array $fields,
        array $quote,
        array $headers,
        string $error,
    ): void {
        $this
            ->apiValidateReservationFieldsRequest($fields, $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($error);

        $this->assertBookingRejectedOnUnusedVoucher($voucher, [...$fields, 'quote' => $quote], $headers, $error);
    }

    /**
     * @param Voucher $voucher
     * @param array $data
     * @param array $headers
     * @param string $error
     * @return void
     */
    protected function assertBookingRejectedOnUnusedVoucher(
        Voucher $voucher,
        array $data,
        array $headers,
        string $error,
    ): void {
        $balance = $voucher->amount_available;
        $payments = ReservationExtraPayment::withTrashed()->count();

        $this
            ->apiStoreProductReservationRequest($data, $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($error);

        $this->assertDatabaseMissing('product_reservations', ['voucher_id' => $voucher->id]);
        $this->assertDatabaseMissing('vouchers', ['parent_id' => $voucher->id]);
        $this->assertDatabaseMissing('voucher_transactions', ['voucher_id' => $voucher->id]);
        $this->assertSame($payments, ReservationExtraPayment::withTrashed()->count());
        $this->assertSame($balance, $voucher->refresh()->amount_available);
    }

    /**
     * @param bool $withReservation
     * @throws Throwable
     * @return array{
     *     fund: Fund,
     *     product: Product,
     *     provider: Organization,
     *     reservation: ProductReservation|null,
     *     voucher: Voucher,
     * }
     */
    protected function makeReservationContext(bool $withReservation = true): array
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $fund = $this->makeTestFund($sponsor);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity($this->makeUniqueEmail('provider_')));
        $product = $this->createProductForReservation($provider, [$fund]);
        $voucher = $this->makeTestVoucher($fund, identity: $this->makeIdentity($this->makeUniqueEmail()));

        $product->update([
            'reservation_fields_enabled' => true,
            'reservation_fields_config' => Product::CUSTOM_RESERVATION_FIELDS_GLOBAL,
        ]);

        return [
            'fund' => $fund,
            'provider' => $provider,
            'product' => $product,
            'voucher' => $voucher,
            'reservation' => $withReservation ? $this->makeReservation($voucher, $product) : null,
        ];
    }

    /**
     * @param Organization $provider
     * @param string $label
     * @param string $fillableBy
     * @param bool $required
     * @return ReservationField
     */
    protected function makeReservationFileField(
        Organization $provider,
        string $label,
        string $fillableBy = ReservationField::FILLABLE_BY_PROVIDER,
        bool $required = false,
    ): ReservationField {
        return $provider->reservation_fields()->create([
            'label' => $label,
            'type' => ReservationField::TYPE_FILE,
            'description' => "$label description",
            'required' => $required,
            'fillable_by' => $fillableBy,
            'order' => 1,
        ]);
    }

    /**
     * @param Organization $organization
     * @param Collection|Fund[] $funds
     * @param float $price
     * @return Product
     */
    protected function createProductForReservation(
        Organization $organization,
        Collection|array $funds,
        float $price = 10
    ): Product {
        $product = $this->makeTestProduct($organization, $price);

        foreach ($funds as $fund) {
            $product->fund_providers()->firstOrCreate([
                'organization_id' => $organization->id,
                'fund_id' => $fund->id,
                'state' => FundProvider::STATE_ACCEPTED,
                'allow_budget' => true,
                'allow_products' => true,
            ]);
        }

        /** @var \Illuminate\Database\Eloquent\Collection|FundProvider[] $fund_providers */
        $fund_providers = FundProviderQuery::whereApprovedForFundsFilter(
            FundProvider::query(),
            collect($funds)->pluck('id')->toArray(),
        )->get();

        foreach ($fund_providers as $fund_provider) {
            $product->fund_provider_products()->create([
                'amount' => $product->price,
                'limit_total' => $product->unlimited_stock ? 1000 : $product->stock_amount,
                'fund_provider_id' => $fund_provider->id,
                'limit_per_identity' => $product->unlimited_stock ? 25 : ceil(max($product->stock_amount / 10, 1)),
            ]);
        }

        return $product;
    }

    /**
     * @param ProductReservation $reservation
     * @param string $status
     * @param float $amount
     * @param array $fields
     * @return ReservationExtraPayment|Model
     */
    protected function makeTestExtraPayment(
        ProductReservation $reservation,
        string $status = ReservationExtraPayment::STATE_PENDING,
        float $amount = 10,
        array $fields = []
    ): Model|ReservationExtraPayment {
        return $reservation->extra_payment()->create([
            'type' => ReservationExtraPayment::TYPE_MOLLIE,
            'state' => $status,
            'amount' => $amount,
            'currency' => 'EUR',
            'method' => MollieServiceInterface::PAYMENT_METHOD_IDEAL,
            'expires_at' => Carbon::now()->addDays(5)->format('Y-m-d H:i:s'),
            'payment_id' => Str::random(),
            ...$fields,
        ]);
    }
}
