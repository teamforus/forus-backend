<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->enum('pass_reservation_name_mode', ['prefill', 'locked'])
                ->default('prefill')->after('webshop_wallet_mode');
        });
    }

    public function down(): void
    {
        Schema::table('implementations', function (Blueprint $table) {
            $table->dropColumn('pass_reservation_name_mode');
        });
    }
};
