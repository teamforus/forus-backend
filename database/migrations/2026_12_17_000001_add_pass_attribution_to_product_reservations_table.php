<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->unsignedBigInteger('voucher_pass_id')->nullable()->after('voucher_id');
            $table->unsignedInteger('created_by_identity_id')->nullable()->after('voucher_pass_id');

            $table->index('voucher_pass_id');
            $table->index('created_by_identity_id');

            $table->foreign('voucher_pass_id', 'product_reservations_voucher_pass_fk')
                ->references('id')->on('voucher_passes')->restrictOnDelete();

            $table->foreign('created_by_identity_id', 'product_reservations_created_by_identity_fk')
                ->references('id')->on('identities')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->dropForeign('product_reservations_voucher_pass_fk');
            $table->dropForeign('product_reservations_created_by_identity_fk');
            $table->dropColumn(['voucher_pass_id', 'created_by_identity_id']);
        });
    }
};
