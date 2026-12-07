<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::create('identity_pin_locks', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });

        DB::table('identity_pin_locks')->insert(['id' => 1]);
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('identity_pin_locks');
    }
};
