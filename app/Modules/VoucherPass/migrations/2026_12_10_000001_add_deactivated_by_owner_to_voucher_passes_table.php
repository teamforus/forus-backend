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
        Schema::table('voucher_passes', function (Blueprint $table) {
            $table->boolean('deactivated_by_owner')->default(false)->after('state');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_passes', function (Blueprint $table) {
            $table->dropColumn('deactivated_by_owner');
        });
    }
};
