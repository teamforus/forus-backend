<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->enum('webshop_wallet_mode', [
                'vouchers_only', 'passes_only', 'both_vouchers_primary', 'both_passes_primary',
            ])->default('vouchers_only')->after('key');
        });
    }

    public function down(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->dropColumn('webshop_wallet_mode');
        });
    }
};
