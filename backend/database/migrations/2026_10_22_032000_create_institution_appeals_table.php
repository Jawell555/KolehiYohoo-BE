<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('institution_appeals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('institution_id');
            $table->text('appeal_reason');
            $table->string('document_path');
            $table->string('document_original_name')->nullable();
            $table->string('status', 30)->default('pending')->index(); // 'pending', 'approved', 'rejected'
            $table->text('admin_notes')->nullable();
            $table->timestamps();

            $table->foreign('institution_id')
                ->references('institution_id')
                ->on('institutions')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('institution_appeals');
    }
};
