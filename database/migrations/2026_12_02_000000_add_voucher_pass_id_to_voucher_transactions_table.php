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
            $table->unsignedBigInteger('voucher_pass_id')->nullable()->after('voucher_id');

            $table->foreign('voucher_pass_id', 'voucher_transactions_pass_fk')
                ->references('id')
                ->on('voucher_passes')
                ->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_transactions', function (Blueprint $table) {
            $table->dropForeign('voucher_transactions_pass_fk');
            $table->dropColumn('voucher_pass_id');
        });
    }
};
