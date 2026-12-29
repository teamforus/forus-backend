<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->enum('webshop_reservation_mode', [
                'vouchers_only', 'passes_only', 'both_vouchers_primary', 'both_passes_primary',
            ])->default('vouchers_only')->after('webshop_wallet_mode');

            $table->renameColumn('pass_reservation_name_mode', 'pass_reservation_profile_mode');
        });
    }

    public function down(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->renameColumn('pass_reservation_profile_mode', 'pass_reservation_name_mode');
            $table->dropColumn('webshop_reservation_mode');
        });
    }
};
