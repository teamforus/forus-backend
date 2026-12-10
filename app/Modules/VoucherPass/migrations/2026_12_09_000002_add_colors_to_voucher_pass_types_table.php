<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('voucher_pass_types', function (Blueprint $table) {
            $table->string('background_color', 7)->nullable()->after('name');
            $table->string('text_color', 7)->nullable()->after('background_color');
            $table->string('label_background_color', 7)->nullable()->after('text_color');
            $table->string('label_text_color', 7)->nullable()->after('label_background_color');
            $table->text('how_it_works')->nullable()->after('label_text_color');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_pass_types', function (Blueprint $table) {
            $table->dropColumn([
                'background_color', 'text_color', 'label_background_color', 'label_text_color', 'how_it_works',
            ]);
        });
    }
};
