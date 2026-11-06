<?php

declare(strict_types=1);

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
        DB::statement('ALTER TABLE saved_courses RENAME COLUMN created_at TO date');
        DB::statement('ALTER TABLE saved_courses ALTER COLUMN date TYPE DATE USING date::DATE');
        DB::statement('ALTER TABLE saved_courses ALTER COLUMN date SET DEFAULT CURRENT_DATE');

        Schema::table('saved_courses', function (Blueprint $table) {
            $table->index(['university_id', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saved_courses', function (Blueprint $table) {
            $table->dropIndex(['university_id', 'date']);
        });

        DB::statement('ALTER TABLE saved_courses ALTER COLUMN date TYPE TIMESTAMP USING date::TIMESTAMP');
        DB::statement('ALTER TABLE saved_courses ALTER COLUMN date SET DEFAULT CURRENT_TIMESTAMP');
        DB::statement('ALTER TABLE saved_courses RENAME COLUMN date TO created_at');
    }
};

