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
        Schema::create('mobile_review_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('identity_id');
            $table->enum('app_type', ['requester', 'provider']);
            $table->string('email', 255)->unique();
            $table->string('password_hash', 255);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->foreign('identity_id')->references('id')->on('identities')->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('mobile_review_accounts');
    }
};
