<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Institution;
use App\Models\University;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CourseAcronymApprovalTest extends TestCase
{
    private User $adminUser;

    private User $institutionUser;

    private Institution $institution;

    private University $university;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('requirements')) {
            Schema::create('requirements', function (Blueprint $table) {
                $table->id('req_id');
                $table->unsignedBigInteger('university_id');
                $table->unsignedBigInteger('req_type_id');
            });
        }

        $this->adminUser = User::create([
            'email' => 'admin_acronym_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3,
            'is_active' => true,
        ]);
        $this->institutionUser = User::create([
            'email' => 'institution_acronym_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);
        $this->institution = Institution::create([
            'user_id' => $this->institutionUser->id,
            'institution_name' => 'Acronym Test Institution',
            'first_name' => 'Acronym',
            'last_name' => 'Tester',
            'is_approved' => true,
            'status' => 'approved',
        ]);
        $this->university = University::create([
            'institution_id' => $this->institution->institution_id,
            'name' => 'Acronym Test University',
            'institution_type' => 'Private',
            'is_approved' => true,
            'status' => 'approved',
        ]);
        $this->course = Course::create([
            'course_name' => 'Bachelor of Science in Computer Science',
            'completion_year' => 4,
        ]);
        $this->university->courses()->attach($this->course->course_id);
    }

    public function test_institution_acronym_change_requires_admin_approval(): void
    {
        $this->actingAs($this->institutionUser, 'sanctum')
            ->putJson('/api/institution/my-school', [
                'university_id' => $this->university->university_id,
                'course_acronyms' => [$this->course->course_id => 'BSCS'],
            ])
            ->assertOk()
            ->assertJsonPath('university.edit_status', 'pending');

        $this->assertSame(
            'BSCS',
            $this->university->fresh()->pending_edit['course_acronyms'][$this->course->course_id],
        );
        $this->assertNull($this->university->courses()->first()->pivot->acronym);

        $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson("/api/admin/universities/{$this->university->university_id}/approve")
            ->assertOk();

        $this->assertSame('BSCS', $this->university->fresh('courses')->courses->first()->code);
    }

    public function test_admin_can_update_an_offering_acronym_directly(): void
    {
        $otherUniversity = University::create([
            'name' => 'Other Acronym Test University',
            'institution_type' => 'Public',
            'is_approved' => true,
            'status' => 'approved',
        ]);
        $otherUniversity->courses()->attach($this->course->course_id);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/admin/universities/{$this->university->university_id}", [
                'name' => $this->university->name,
                'institution_type' => 'Private',
                'course_ids' => [$this->course->course_id],
                'course_acronyms' => [$this->course->course_id => 'BSCS'],
            ])
            ->assertOk();

        $this->assertSame('BSCS', $this->university->fresh('courses')->courses->first()->code);
        $this->assertNull($otherUniversity->fresh('courses')->courses->first()->pivot->acronym);
    }
}
