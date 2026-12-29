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
            $table->unsignedInteger('product_category_id')->nullable();

            $table->foreign('product_category_id', 'voucher_transactions_product_category_fk')
                ->references('id')
                ->on('product_categories')
                ->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->dropForeign('voucher_transactions_product_category_fk');
            $table->dropColumn('product_category_id');
        });
    }
};
