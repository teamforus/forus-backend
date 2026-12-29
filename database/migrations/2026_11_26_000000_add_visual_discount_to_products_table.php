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
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('price_discounted')->default(false)->after('price');
            $table->decimal('price_original', 10)->nullable()->after('price');
            $table->enum('price_discount_display', ['amount', 'percentage'])->default('amount')->after('price_original');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['price_discounted', 'price_original', 'price_discount_display']);
        });
    }
};
