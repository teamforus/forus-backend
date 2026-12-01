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
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->enum('payment_source', ['voucher', 'external'])->default('voucher')->after('amount_extra');
            $table->decimal('amount_external', 10)->default(0)->after('payment_source');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->dropColumn(['payment_source', 'amount_external']);
        });
    }
};
