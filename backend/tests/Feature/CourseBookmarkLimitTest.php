<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Student;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CourseBookmarkLimitTest extends TestCase
{
    use DatabaseTransactions;

    private User $studentUser;

    private Student $student;

    private University $university;

    /** @var array<int, int> */
    private array $courseIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->studentUser = User::create([
            'email' => 'student_limit_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 1,
            'is_active' => true,
        ]);

        $this->student = Student::create([
            'user_id' => $this->studentUser->id,
            'first_name' => 'Limit',
            'last_name' => 'Tester',
            'created_at' => now(),
        ]);

        $this->university = University::create([
            'name' => 'Limit Test University '.uniqid(),
            'is_approved' => true,
        ]);

        // Create 6 course offerings for this university
        for ($i = 1; $i <= 6; $i++) {
            $course = Course::create([
                'course_name' => 'Program '.$i.' '.uniqid(),
                'completion_year' => 4,
            ]);

            DB::table('course_offerings')->insert([
                'university_id' => $this->university->university_id,
                'course_id' => $course->course_id,
            ]);

            $this->courseIds[] = (int) $course->course_id;
        }
    }

    public function test_student_can_bookmark_up_to_five_courses(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $response = $this->actingAs($this->studentUser, 'sanctum')
                ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[$i]}/interest", [
                    'interested' => true,
                ]);

            $response->assertOk()
                ->assertJsonPath('save_count', 1);

            $this->assertDatabaseHas('saved_courses', [
                'student_id' => $this->student->student_id,
                'university_id' => $this->university->university_id,
                'course_id' => $this->courseIds[$i],
                'date' => now()->toDateString(),
            ]);
        }

        $studentSavedCount = DB::table('saved_courses')
            ->where('student_id', $this->student->student_id)
            ->where('university_id', $this->university->university_id)
            ->count();
        $this->assertSame(5, $studentSavedCount);
    }

    public function test_student_cannot_bookmark_sixth_course_for_same_university(): void
    {
        // Bookmark 5 courses
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->studentUser, 'sanctum')
                ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[$i]}/interest", [
                    'interested' => true,
                ])
                ->assertOk();
        }

        // Attempting to bookmark 6th course must return 422
        $response = $this->actingAs($this->studentUser, 'sanctum')
            ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[5]}/interest", [
                'interested' => true,
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'You can bookmark a maximum of 5 programs per university.')
            ->assertJsonPath('max_limit', 5);

        // Sixth course should not be in saved_courses
        $this->assertDatabaseMissing('saved_courses', [
            'student_id' => $this->student->student_id,
            'university_id' => $this->university->university_id,
            'course_id' => $this->courseIds[5],
        ]);
    }

    public function test_student_can_unbookmark_and_save_another_when_at_limit(): void
    {
        // Bookmark 5 courses
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->studentUser, 'sanctum')
                ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[$i]}/interest", [
                    'interested' => true,
                ])
                ->assertOk();
        }

        // Unbookmark the first course
        $unbookmarkResponse = $this->actingAs($this->studentUser, 'sanctum')
            ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[0]}/interest", [
                'interested' => false,
            ]);

        $unbookmarkResponse->assertOk();

        // Now bookmarking the 6th course should succeed
        $response = $this->actingAs($this->studentUser, 'sanctum')
            ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[5]}/interest", [
                'interested' => true,
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('saved_courses', [
            'student_id' => $this->student->student_id,
            'university_id' => $this->university->university_id,
            'course_id' => $this->courseIds[5],
        ]);
    }

    public function test_institution_or_admin_cannot_bookmark_courses(): void
    {
        $institutionUser = User::create([
            'email' => 'inst_bookmark_test_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        $response = $this->actingAs($institutionUser, 'sanctum')
            ->postJson("/api/universities/{$this->university->university_id}/courses/{$this->courseIds[0]}/interest", [
                'interested' => true,
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Only student accounts can bookmark courses.');

        $this->assertDatabaseMissing('saved_courses', [
            'university_id' => $this->university->university_id,
            'course_id' => $this->courseIds[0],
        ]);
    }
}
