<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::table('fund_provider_products', function (Blueprint $table) {
            $table->enum('payment_source', ['voucher', 'external'])->default('voucher')->after('payment_type');
        });

        DB::table('fund_provider_products')
            ->join('products', 'products.id', 'fund_provider_products.product_id')
            ->whereIn('products.price_type', ['discount_fixed', 'discount_percentage', 'informational'])
            ->update(['fund_provider_products.payment_source' => 'external']);
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('fund_provider_products', function (Blueprint $table) {
            $table->dropColumn('payment_source');
        });
    }
};
