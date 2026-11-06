<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('university_unique_views')) {
            try {
                Schema::table('university_unique_views', function (Blueprint $table) {
                    $table->dropPrimary();
                    $table->primary(['user_id', 'university_id', 'date']);
                });
            } catch (\Throwable) {
                // If already applied or fresh schema
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('university_unique_views')) {
            try {
                Schema::table('university_unique_views', function (Blueprint $table) {
                    $table->dropPrimary();
                    $table->primary(['user_id', 'university_id']);
                });
            } catch (\Throwable) {
                // fallback
            }
        }
    }
};

