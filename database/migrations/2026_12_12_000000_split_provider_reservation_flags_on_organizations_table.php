<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->renameColumn('allow_batch_reservations', 'allow_provider_reservations_batch');
            $table->boolean('allow_provider_reservations_single')->default(false)->after('backoffice_available');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('allow_provider_reservations_single');
            $table->renameColumn('allow_provider_reservations_batch', 'allow_batch_reservations');
        });
    }
};
