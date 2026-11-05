<?php

declare(strict_types=1);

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
        Schema::table('universities', function (Blueprint $table) {
            $table->jsonb('pending_edit')->nullable()->after('rejection_reason');
            $table->string('edit_status', 20)->nullable()->after('pending_edit');
            $table->text('edit_rejection_reason')->nullable()->after('edit_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('universities', function (Blueprint $table) {
            $table->dropColumn(['pending_edit', 'edit_status', 'edit_rejection_reason']);
        });
    }
};
