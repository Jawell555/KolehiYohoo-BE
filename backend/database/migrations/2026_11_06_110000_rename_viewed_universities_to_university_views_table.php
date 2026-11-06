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
        if (Schema::hasTable('viewed_universities') && ! Schema::hasTable('university_views')) {
            Schema::rename('viewed_universities', 'university_views');
        } elseif (! Schema::hasTable('university_views')) {
            Schema::create('university_views', function (Blueprint $table) {
                $table->unsignedBigInteger('student_id');
                $table->unsignedBigInteger('university_id');
                $table->timestamp('created_at')->useCurrent();

                $table->primary(['student_id', 'university_id']);

                $table->foreign('student_id')->references('student_id')->on('students')->cascadeOnDelete();
                $table->foreign('university_id')->references('university_id')->on('universities')->cascadeOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('university_views') && ! Schema::hasTable('viewed_universities')) {
            Schema::rename('university_views', 'viewed_universities');
        }
    }
};

