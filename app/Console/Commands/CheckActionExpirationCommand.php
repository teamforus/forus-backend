<?php

namespace App\Console\Commands;

use App\Models\FundProvider;
use App\Scopes\Builders\FundProviderProductQuery;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class CheckActionExpirationCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'forus.action.expiration:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check and stop expired actions.';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @throws Throwable
     * @return void
     */
    public function handle(): void
    {
        $providerIds = FundProvider::whereHas('fund_provider_products', function (Builder $query) {
            FundProviderProductQuery::whereExpired($query);
        })->pluck('id');

        foreach ($providerIds as $providerId) {
            DB::transaction(function () use ($providerId) {
                $provider = FundProvider::query()->lockForUpdate()->find($providerId);

                if (!$provider) {
                    return;
                }

                $products = $provider->fund_provider_products();
                $productIds = FundProviderProductQuery::whereExpired($products)->pluck('product_id');

                if ($productIds->isNotEmpty()) {
                    $provider->declineProducts($productIds->all());
                }
            });
        }
    }
}
