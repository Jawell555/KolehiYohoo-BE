<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_program_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('university_id')->constrained('universities', 'university_id')->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained('institutions', 'institution_id')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('course_name', 200);
            $table->string('category_name', 100)->default('General');
            $table->string('normalized_name', 200);
            $table->string('status', 20)->default('pending');
            $table->foreignId('resolved_course_id')->nullable()->constrained('courses', 'course_id')->nullOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('admin_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['university_id', 'normalized_name', 'status'], 'course_program_requests_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_program_requests');
    }
};
