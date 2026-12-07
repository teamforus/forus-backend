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
            $methods = ['cash', 'card', 'other'];

            $table->enum('amount_extra_payment_method', $methods)->nullable()->after('amount_extra_cash');
            $table->enum('amount_external_payment_method', $methods)->nullable()->after('amount_external');
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->dropColumn(['amount_extra_payment_method', 'amount_external_payment_method']);
        });
    }
};
