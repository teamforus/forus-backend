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
        Schema::table('decision_trees', function (Blueprint $table) {
            $table->string('application_fund_key', 40)->nullable()->after('application_url');
            $table->unique(['slug', 'implementation_id']);
            $table->dropUnique(['slug']);
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('decision_trees', function (Blueprint $table) {
            $table->unique(['slug']);
            $table->dropUnique(['slug', 'implementation_id']);
            $table->dropColumn('application_fund_key');
        });
    }
};
