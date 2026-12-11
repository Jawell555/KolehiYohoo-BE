<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\CourseProgramsAddedMail;
use App\Models\Course;
use App\Models\CourseProgramRequest;
use App\Models\Institution;
use App\Models\University;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CourseProgramRequestTest extends TestCase
{
    private User $adminUser;

    private User $institutionUser;

    private Institution $institution;

    private University $university;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'email' => 'admin_program_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3,
            'is_active' => true,
        ]);

        $this->institutionUser = User::create([
            'email' => 'institution_program_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        $this->institution = Institution::create([
            'user_id' => $this->institutionUser->id,
            'institution_name' => 'Program Request Institution',
            'first_name' => 'Program',
            'last_name' => 'Manager',
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->university = University::create([
            'institution_id' => $this->institution->institution_id,
            'name' => 'Program Request University',
            'is_approved' => true,
            'status' => 'approved',
        ]);
    }

    public function test_institution_program_requests_are_deduplicated(): void
    {
        $payload = [
            'university_id' => $this->university->university_id,
            'programs' => [
                ['course_name' => 'Bachelor of Science in Data Science', 'category_name' => 'Computer Studies'],
                ['course_name' => '  bachelor   of science in data science ', 'category_name' => 'Other'],
            ],
        ];

        $this->actingAs($this->institutionUser, 'sanctum')
            ->postJson('/api/institution/my-school/courses/bulk', $payload)
            ->assertOk()
            ->assertJsonPath('course_requests_created', 1)
            ->assertJsonPath('duplicates_skipped', 1);

        $this->actingAs($this->institutionUser, 'sanctum')
            ->postJson('/api/institution/my-school/courses/bulk', $payload)
            ->assertOk()
            ->assertJsonPath('course_requests_created', 0)
            ->assertJsonPath('duplicates_skipped', 2);

        $this->assertSame(1, CourseProgramRequest::query()->count());
        $this->assertDatabaseHas('course_program_requests', [
            'university_id' => $this->university->university_id,
            'course_name' => 'Bachelor of Science in Data Science',
            'category_name' => 'Computer Studies',
            'status' => 'pending',
        ]);
    }

    public function test_admin_approval_adds_program_to_catalog_and_notifies_institution(): void
    {
        Mail::fake();

        $this->actingAs($this->institutionUser, 'sanctum')
            ->postJson('/api/institution/my-school/courses/bulk', [
                'university_id' => $this->university->university_id,
                'programs' => [
                    ['course_name' => 'Bachelor of Science in Data Science', 'category_name' => 'Computer Studies'],
                ],
            ])
            ->assertOk();

        $programRequest = CourseProgramRequest::query()->sole();

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson("/api/admin/course-program-requests/{$programRequest->id}/approve");

        $response->assertOk()
            ->assertJsonPath('institution_notified', true);

        $course = Course::query()
            ->where('course_name', 'Bachelor of Science in Data Science')
            ->sole();

        $this->assertSame('approved', $programRequest->fresh()->status);
        $this->assertTrue($this->university->courses()->where('courses.course_id', $course->course_id)->exists());
        $this->assertDatabaseHas('course_categories', [
            'category_id' => $course->category_id,
            'category_name' => 'Computer Studies',
        ]);

        Mail::assertSent(CourseProgramsAddedMail::class, function (CourseProgramsAddedMail $mail): bool {
            return $mail->universityName === $this->university->name
                && $mail->programNames === ['Bachelor of Science in Data Science'];
        });
    }
}
