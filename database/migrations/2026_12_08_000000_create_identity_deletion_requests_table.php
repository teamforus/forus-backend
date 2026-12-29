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
        Schema::create('identity_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('identity_id')->nullable();
            $table->enum('status', ['pending', 'in_progress', 'completed', 'rejected']);
            $table->string('comment', 1000)->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['identity_id', 'created_at']);

            $table->foreign('identity_id')
                ->references('id')
                ->on('identities')
                ->restrictOnDelete();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('identity_deletion_requests');
    }
};
