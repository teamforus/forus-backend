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
            $table->unsignedBigInteger('fund_request_member_id')->nullable();
            $table->unique(['fund_request_member_id', 'voucher_pass_type_id'], 'voucher_passes_member_type_unique');

            $table->foreign('fund_request_member_id', 'voucher_passes_member_fk')
                ->references('id')->on('fund_request_members')->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_passes', function (Blueprint $table) {
            $table->dropForeign('voucher_passes_member_fk');
            $table->dropUnique('voucher_passes_member_type_unique');
            $table->dropColumn('fund_request_member_id');
        });
    }
};
