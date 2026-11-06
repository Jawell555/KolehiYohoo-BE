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
        if (Schema::hasColumn('course_offerings', 'save_count')) {
            Schema::table('course_offerings', function (Blueprint $table) {
                $table->dropColumn('save_count');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('course_offerings', 'save_count')) {
            Schema::table('course_offerings', function (Blueprint $table) {
                $table->unsignedInteger('save_count')->default(0);
            });
        }
    }
};

