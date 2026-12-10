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
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->decimal('price_before_discount', 10)->nullable()->after('amount_extra_cash');
            $table->decimal('price_after_discount', 10)->nullable()->after('price_before_discount');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->dropColumn(['price_before_discount', 'price_after_discount']);
        });
    }
};
