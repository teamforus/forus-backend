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
        Schema::table('voucher_pass_type_funds', function (Blueprint $table) {
            $table->boolean('auto_allocate')->default(false);
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('voucher_pass_type_funds', function (Blueprint $table) {
            $table->dropColumn('auto_allocate');
        });
    }
};
