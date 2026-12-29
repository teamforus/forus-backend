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
        $source = DB::selectOne("
            SELECT CHARACTER_MAXIMUM_LENGTH AS size, CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation_name
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'voucher_tokens' AND COLUMN_NAME = 'address'
        ");

        Schema::table('vouchers', static function (Blueprint $table) use ($source) {
            foreach (['address', 'address_with_confirmation'] as $column) {
                $table->string($column, (int) $source->size)
                    ->charset($source->charset)
                    ->collation($source->collation_name)
                    ->nullable()
                    ->unique();
            }
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('vouchers', static function (Blueprint $table) {
            $table->dropColumn(['address', 'address_with_confirmation']);
        });
    }
};
