<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        $passId = DB::table('voucher_pass_type_links')
            ->groupBy('voucher_pass_id')
            ->havingRaw('COUNT(*) > 1')
            ->value('voucher_pass_id');

        if ($passId !== null) {
            throw new RuntimeException("Voucher pass $passId has multiple pass types.");
        }

        Schema::table('voucher_passes', function (Blueprint $table) {
            $table->unsignedBigInteger('voucher_pass_type_id')->nullable()->after('organization_id');
            $table->foreign('voucher_pass_type_id')->references('id')->on('voucher_pass_types')->restrictOnDelete();
        });

        DB::table('voucher_passes')->update([
            'voucher_pass_type_id' => DB::table('voucher_pass_type_links')
                ->select('voucher_pass_type_id')
                ->whereColumn('voucher_pass_id', 'voucher_passes.id'),
        ]);

        Schema::drop('voucher_pass_type_links');
    }

    public function down(): void
    {
        Schema::create('voucher_pass_type_links', function (Blueprint $table) {
            $table->unsignedBigInteger('voucher_pass_id');
            $table->unsignedBigInteger('voucher_pass_type_id');
            $table->primary(['voucher_pass_id', 'voucher_pass_type_id'], 'voucher_pass_type_links_primary');

            $table->foreign('voucher_pass_id', 'voucher_pass_type_links_pass_fk')
                ->references('id')->on('voucher_passes')->restrictOnDelete();
            $table->foreign('voucher_pass_type_id', 'voucher_pass_type_links_type_fk')
                ->references('id')->on('voucher_pass_types')->restrictOnDelete();
        });

        DB::table('voucher_pass_type_links')->insertUsing(
            ['voucher_pass_id', 'voucher_pass_type_id'],
            DB::table('voucher_passes')->select('id', 'voucher_pass_type_id')->whereNotNull('voucher_pass_type_id'),
        );

        Schema::table('voucher_passes', function (Blueprint $table) {
            $table->dropForeign(['voucher_pass_type_id']);
            $table->dropColumn('voucher_pass_type_id');
        });
    }
};
