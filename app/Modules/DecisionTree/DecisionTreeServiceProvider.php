<?php

namespace App\Modules\DecisionTree;

use App\Modules\DecisionTree\Commands\SyncDecisionTrees;
use App\Modules\DecisionTree\Commands\ValidateDecisionTrees;
use Illuminate\Support\ServiceProvider;

class DecisionTreeServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
        $this->commands([SyncDecisionTrees::class, ValidateDecisionTrees::class]);
    }

    /**
     * @return void
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/migrations');
    }
}
