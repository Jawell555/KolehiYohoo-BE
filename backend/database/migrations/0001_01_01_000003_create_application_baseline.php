<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The original application tables were provisioned outside migration history.
    // Restore that baseline for clean installs without altering existing tables.
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->id();
                $table->string('role_name')->unique();
            });
            DB::table('roles')->insert([
                ['id' => 1, 'role_name' => 'student'],
                ['id' => 2, 'role_name' => 'institution'],
                ['id' => 3, 'role_name' => 'admin'],
            ]);
        }
        if (! Schema::hasTable('students')) {
            Schema::create('students', function (Blueprint $table) {
                $table->id('student_id');
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('first_name');
                $table->string('last_name');
                $table->text('address')->nullable();
                $table->string('school_name')->nullable();
                $table->string('contact_no')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
        if (! Schema::hasTable('admins')) {
            Schema::create('admins', function (Blueprint $table) {
                $table->id('admin_id');
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('name')->nullable();
                $table->string('position')->nullable();
            });
        }
        if (! Schema::hasTable('institutions')) {
            Schema::create('institutions', function (Blueprint $table) {
                $table->id('institution_id');
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('institution_name');
                $table->string('first_name')->nullable();
                $table->string('last_name')->nullable();
                $table->text('address')->nullable();
                $table->string('contact_no')->nullable();
                $table->boolean('is_approved')->default(false);
            });
        }
        if (! Schema::hasTable('universities')) {
            Schema::create('universities', function (Blueprint $table) {
                $table->id('university_id');
                $table->foreignId('institution_id')->nullable()->constrained('institutions', 'institution_id')->nullOnDelete();
                $table->string('name');
                $table->string('abbreviation')->nullable();
                $table->string('institution_type')->nullable();
                $table->text('address')->nullable();
                $table->string('website')->nullable();
                $table->text('graduate_programs')->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
            });
        }
        if (! Schema::hasTable('course_categories')) {
            Schema::create('course_categories', function (Blueprint $table) {
                $table->id('category_id');
                $table->string('category_name');
                $table->text('description')->nullable();
            });
        }
        if (! Schema::hasTable('courses')) {
            Schema::create('courses', function (Blueprint $table) {
                $table->id('course_id');
                $table->string('course_name');
                $table->unsignedSmallInteger('completion_year')->nullable();
                $table->foreignId('category_id')->nullable()->constrained('course_categories', 'category_id')->nullOnDelete();
            });
        }
        if (! Schema::hasTable('course_offerings')) {
            Schema::create('course_offerings', function (Blueprint $table) {
                $table->foreignId('university_id')->constrained('universities', 'university_id')->cascadeOnDelete();
                $table->foreignId('course_id')->constrained('courses', 'course_id')->cascadeOnDelete();
                $table->primary(['university_id', 'course_id']);
            });
        }
        if (! Schema::hasTable('saved_universities')) {
            Schema::create('saved_universities', function (Blueprint $table) {
                $table->foreignId('student_id')->constrained('students', 'student_id')->cascadeOnDelete();
                $table->foreignId('university_id')->constrained('universities', 'university_id')->cascadeOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->primary(['student_id', 'university_id']);
            });
        }
        if (! Schema::hasTable('reviews')) {
            Schema::create('reviews', function (Blueprint $table) {
                $table->id('review_id');
                $table->foreignId('university_id')->constrained('universities', 'university_id')->cascadeOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students', 'student_id')->nullOnDelete();
                $table->text('source_url')->nullable();
            });
        }
        if (! Schema::hasTable('review_helpful_votes')) {
            Schema::create('review_helpful_votes', function (Blueprint $table) {
                $table->foreignId('review_id')->constrained('reviews', 'review_id')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->primary(['review_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        // Never drop baseline tables: they may predate this migration and contain data.
    }
};
