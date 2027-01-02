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
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('municipality_code', 200)->nullable();
        });

        Schema::table('fund_request_records', function (Blueprint $table) {
            $table->enum('source', ['brp', 'form', 'sponsor'])->default('form')->change();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        // Existing applications keep the source of their municipality code.
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('municipality_code');
        });
    }
};
