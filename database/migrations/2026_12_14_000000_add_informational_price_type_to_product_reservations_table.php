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
        Schema::table('product_reservations', function (Blueprint $table) {
            $table->enum('price_type', [
                'free', 'regular', 'discount_percentage', 'discount_fixed', 'informational',
            ])->change();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
    }
};
