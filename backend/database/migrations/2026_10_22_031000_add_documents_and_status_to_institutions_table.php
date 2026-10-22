<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->string('document_path')->nullable()->after('is_approved');
            $table->string('document_original_name')->nullable()->after('document_path');
            $table->string('status', 30)->default('pending')->index()->after('document_original_name');
            $table->text('rejection_reason')->nullable()->after('status');
            $table->timestamp('rejected_at')->nullable()->after('rejection_reason');
            $table->text('appeal_notes')->nullable()->after('rejected_at');
            $table->string('appeal_document_path')->nullable()->after('appeal_notes');
            $table->string('appeal_document_original_name')->nullable()->after('appeal_document_path');
            $table->timestamp('appealed_at')->nullable()->after('appeal_document_original_name');
            $table->timestamps();
        });

        // Backfill status for existing institutions
        DB::table('institutions')->where('is_approved', true)->update([
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('institutions')->where('is_approved', false)->update([
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn([
                'document_path',
                'document_original_name',
                'status',
                'rejection_reason',
                'rejected_at',
                'appeal_notes',
                'appeal_document_path',
                'appeal_document_original_name',
                'appealed_at',
                'created_at',
                'updated_at',
            ]);
        });
    }
};
