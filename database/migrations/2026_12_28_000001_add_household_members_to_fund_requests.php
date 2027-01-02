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
        Schema::table('fund_requests', function (Blueprint $table) {
            $table->boolean('is_household')->default(false);
        });

        Schema::create('fund_request_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('fund_request_id');
            $table->string('slot', 40);
            $table->char('subject_ref', 64);
            $table->unsignedBigInteger('profile_id')->nullable();
            $table->json('outcomes')->nullable();
            $table->timestamps();

            $table->unique(['fund_request_id', 'slot']);
            $table->unique(['fund_request_id', 'subject_ref']);
            $table->index(['subject_ref', 'fund_request_id']);

            $table->foreign('fund_request_id')->references('id')->on('fund_requests')->restrictOnDelete();
            $table->foreign('profile_id')->references('id')->on('profiles')->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('fund_request_members');

        Schema::table('fund_requests', function (Blueprint $table) {
            $table->dropColumn('is_household');
        });
    }
};
