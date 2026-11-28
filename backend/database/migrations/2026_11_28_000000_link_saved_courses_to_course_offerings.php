<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('saved_courses') || ! Schema::hasTable('course_offerings')) {
            return;
        }

        // 1. Remove any orphaned saved_courses rows whose course offering no longer exists
        DB::table('saved_courses')
            ->whereNotExists(function ($query) {
                $query->selectRaw(1)
                    ->from('course_offerings')
                    ->whereColumn('course_offerings.university_id', 'saved_courses.university_id')
                    ->whereColumn('course_offerings.course_id', 'saved_courses.course_id');
            })
            ->delete();

        // 2. Ensure course_offerings has a unique constraint on (university_id, course_id)
        $hasCompositeUnique = collect(Schema::getIndexes('course_offerings'))
            ->contains(fn (array $idx): bool => ($idx['unique'] ?? false) && $idx['columns'] === ['university_id', 'course_id']);

        if (! $hasCompositeUnique) {
            Schema::table('course_offerings', function (Blueprint $table) {
                $table->unique(['university_id', 'course_id'], 'course_offerings_uni_course_unique');
            });
        }

        // 3. Drop old standalone university_id / course_id FKs and add composite FK to course_offerings
        $existingFks = collect(Schema::getForeignKeys('saved_courses'))
            ->pluck('name')
            ->all();

        Schema::table('saved_courses', function (Blueprint $table) use ($existingFks) {
            if (in_array('saved_courses_university_id_foreign', $existingFks, true)) {
                $table->dropForeign('saved_courses_university_id_foreign');
            }
            if (in_array('saved_courses_course_id_foreign', $existingFks, true)) {
                $table->dropForeign('saved_courses_course_id_foreign');
            }

            if (! in_array('saved_courses_offering_foreign', $existingFks, true)) {
                $table->foreign(['university_id', 'course_id'], 'saved_courses_offering_foreign')
                    ->references(['university_id', 'course_id'])
                    ->on('course_offerings')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('saved_courses')) {
            return;
        }

        $existingFks = collect(Schema::getForeignKeys('saved_courses'))
            ->pluck('name')
            ->all();

        Schema::table('saved_courses', function (Blueprint $table) use ($existingFks) {
            if (in_array('saved_courses_offering_foreign', $existingFks, true)) {
                $table->dropForeign('saved_courses_offering_foreign');
            }

            if (! in_array('saved_courses_university_id_foreign', $existingFks, true)) {
                $table->foreign('university_id', 'saved_courses_university_id_foreign')
                    ->references('university_id')
                    ->on('universities')
                    ->cascadeOnDelete();
            }

            if (! in_array('saved_courses_course_id_foreign', $existingFks, true)) {
                $table->foreign('course_id', 'saved_courses_course_id_foreign')
                    ->references('course_id')
                    ->on('courses')
                    ->cascadeOnDelete();
            }
        });
    }
};
