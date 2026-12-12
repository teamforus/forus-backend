<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->string('house_letter', 1)->nullable()->after('house_nr');
        });

        Schema::table('households', function (Blueprint $table) {
            $table->string('house_letter', 1)->nullable()->after('house_nr');
        });

        Schema::table('physical_card_requests', function (Blueprint $table) {
            $table->string('house_letter', 1)->nullable()->after('house');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->dropColumn('house_letter');
        });

        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn('house_letter');
        });

        Schema::table('physical_card_requests', function (Blueprint $table) {
            $table->dropColumn('house_letter');
        });
    }
};
