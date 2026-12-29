<?php

use App\Models\Enums\ProductPaymentSource;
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
            $table->enum('payment_source', ['voucher', 'external'])->default(ProductPaymentSource::Voucher->value);
            $table->decimal('amount_external', 10)->nullable();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->dropColumn(['payment_source', 'amount_external']);
        });
    }
};
