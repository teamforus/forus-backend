<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('fund_configs', function (Blueprint $table) {
            $table->date('reference_date')->nullable()->after('record_validity_start_date');
        });

        Schema::table('fund_criteria', function (Blueprint $table) {
            $table->boolean('compare_as_completed_years')->default(false)->after('operator');
        });

        Schema::table('fund_criterion_rules', function (Blueprint $table) {
            $table->boolean('compare_as_completed_years')->default(false)->after('operator');
        });

        Schema::table('fund_formula_conditions', function (Blueprint $table) {
            $table->boolean('compare_as_completed_years')->default(false)->after('operator');
        });
    }

    public function down(): void
    {
        Schema::table('fund_formula_conditions', function (Blueprint $table) {
            $table->dropColumn('compare_as_completed_years');
        });

        Schema::table('fund_criterion_rules', function (Blueprint $table) {
            $table->dropColumn('compare_as_completed_years');
        });

        Schema::table('fund_criteria', function (Blueprint $table) {
            $table->dropColumn('compare_as_completed_years');
        });

        Schema::table('fund_configs', function (Blueprint $table) {
            $table->dropColumn('reference_date');
        });
    }
};
