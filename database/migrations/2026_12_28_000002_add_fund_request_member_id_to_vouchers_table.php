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
        Schema::table('vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('fund_request_member_id')->nullable();
            $table->index('fund_request_member_id');
            $table->foreign('fund_request_member_id')->references('id')->on('fund_request_members')->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropForeign(['fund_request_member_id']);
            $table->dropIndex(['fund_request_member_id']);
            $table->dropColumn('fund_request_member_id');
        });
    }
};
