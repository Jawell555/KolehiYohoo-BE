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
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn([
                'appeal_notes',
                'appeal_document_path',
                'appeal_document_original_name',
                'appealed_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->text('appeal_notes')->nullable();
            $table->string('appeal_document_path')->nullable();
            $table->string('appeal_document_original_name')->nullable();
            $table->timestamp('appealed_at')->nullable();
        });
    }
};
