<?php

namespace Tests\Browser\Traits;

use App\Models\Fund;
use App\Models\Implementation;
use App\Services\DigIdService\Models\DigIdSession;
use Laravel\Dusk\Browser;
use Tests\Traits\MakesTestFunds;
use Throwable;

trait HasTvsWebshop
{
    use MakesTestFunds;
    use RollbackModelsTrait;

    /**
     * @param callable(Browser, Implementation, Fund): void $callback
     * @throws Throwable
     * @return void
     */
    protected function browseWithTvsApplicationFund(callable $callback): void
    {
        $this->browse(function (Browser $browser) use ($callback) {
            $browser->visit(Implementation::byKey('nijmegen')->urlWebshop())->waitFor('@headerTitle');

            $key = $browser->driver->executeScript('return env_data.client_key');
            $implementation = Implementation::where('key', $key)->firstOrFail();
            $organization = $implementation->organization;

            $implementationFields = $implementation->only([
                'digid_connection_type', 'digid_enabled', 'auth_page_login_digid', 'digid_forus_api_url',
                'start_with_decision_tree',
            ]);

            $organizationFields = $organization->only([
                'bsn_enabled', 'tvs_digid_config',
            ]);

            $this->rollbackModels([
                [$implementation, $implementationFields],
                [$organization, $organizationFields],
            ], function () use ($browser, $implementation, $organization, $callback) {
                $implementation->forceFill([
                    'digid_connection_type' => DigIdSession::CONNECTION_TYPE_TVS,
                    'digid_enabled' => true,
                    'auth_page_login_digid' => true,
                ])->save();

                $organization->forceFill([
                    'bsn_enabled' => true,
                    'tvs_digid_config' => $organization->tvs_digid_config ?? $this->makeTestTvsConfig(),
                ])->save();

                $fund = $this->makeTestFund($organization, fundConfigsData: [
                    'allow_prevalidations' => false,
                    'bsn_confirmation_time' => 900,
                    'bsn_confirmation_api_time' => 900,
                ], implementation: $implementation);

                try {
                    $callback($browser, $implementation, $fund);
                } finally {
                    $this->deleteFund($fund);
                }
            });
        });
    }
}
