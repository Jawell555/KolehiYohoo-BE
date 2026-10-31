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
        if (! Schema::hasTable('reviews')) {
            Schema::create('reviews', function (Blueprint $table) {
                $table->id('review_id');
                $table->foreignId('university_id')->constrained('universities', 'university_id')->cascadeOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students', 'student_id')->nullOnDelete();
                $table->string('title')->nullable();
                $table->text('content')->nullable();
                $table->string('sentiment', 20)->default('positive');
                $table->string('author_role', 50)->default('Anonymous Student');
                $table->string('academic_program', 120)->nullable();
                $table->string('year_level', 50)->nullable();
                $table->jsonb('tags')->nullable();
                $table->unsignedInteger('helpful_count')->default(0);
                $table->string('source', 50)->default('platform');
                $table->boolean('is_approved')->default(true);
                $table->timestamps();
            });
        } else {
            Schema::table('reviews', function (Blueprint $table) {
                if (! Schema::hasColumn('reviews', 'title')) {
                    $table->string('title')->nullable();
                }
                if (! Schema::hasColumn('reviews', 'content')) {
                    $table->text('content')->nullable();
                }
                if (! Schema::hasColumn('reviews', 'sentiment')) {
                    $table->string('sentiment', 20)->default('positive');
                }
                if (! Schema::hasColumn('reviews', 'author_role')) {
                    $table->string('author_role', 50)->default('Anonymous Student');
                }
                if (! Schema::hasColumn('reviews', 'academic_program')) {
                    $table->string('academic_program', 120)->nullable();
                }
                if (! Schema::hasColumn('reviews', 'year_level')) {
                    $table->string('year_level', 50)->nullable();
                }
                if (! Schema::hasColumn('reviews', 'tags')) {
                    $table->jsonb('tags')->nullable();
                }
                if (! Schema::hasColumn('reviews', 'helpful_count')) {
                    $table->unsignedInteger('helpful_count')->default(0);
                }
                if (! Schema::hasColumn('reviews', 'source')) {
                    $table->string('source', 50)->default('platform');
                }
                if (! Schema::hasColumn('reviews', 'is_approved')) {
                    $table->boolean('is_approved')->default(true);
                }
                if (! Schema::hasColumn('reviews', 'created_at') && ! Schema::hasColumn('reviews', 'updated_at')) {
                    $table->timestamps();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Safe down: do not drop reviews table if it contains data
    }
};
