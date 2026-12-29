<?php

namespace App\Modules\MobileReviewAccount;

use Illuminate\Support\ServiceProvider;

class MobileReviewAccountServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/migrations');
    }
}
