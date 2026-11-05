<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UniversityEditApprovalTest extends TestCase
{
    use DatabaseTransactions;

    private User $adminUser;

    private User $institutionUser;

    private Institution $institution;

    private University $university;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'email' => 'admin_test_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3, // admin
            'is_active' => true,
        ]);

        $this->institutionUser = User::create([
            'email' => 'inst_test_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2, // institution
            'is_active' => true,
        ]);

        $this->institution = Institution::create([
            'user_id' => $this->institutionUser->id,
            'institution_name' => 'Test Institution Academy',
            'first_name' => 'Test',
            'last_name' => 'Dean',
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->university = University::create([
            'institution_id' => $this->institution->institution_id,
            'name' => 'Original University Name',
            'abbreviation' => 'OUN',
            'institution_type' => 'Public',
            'address' => '123 Manila Way',
            'website' => 'https://original-uni.edu.ph',
            'is_approved' => true,
            'status' => 'approved',
        ]);
    }

    public function test_institution_can_submit_edit_which_queues_for_admin_approval(): void
    {
        $payload = [
            'university_id' => $this->university->university_id,
            'name' => 'Updated University Name',
            'abbreviation' => 'UUN',
            'address' => '456 Quezon Blvd',
            'website' => 'https://updated-uni.edu.ph',
            'institution_type' => 'Private',
        ];

        $response = $this->actingAs($this->institutionUser)
            ->putJson('/api/institution/my-school', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'University edit request submitted successfully and queued for administrator approval.',
            ]);

        $this->university->refresh();

        // Live fields remain unchanged while pending
        $this->assertSame('Original University Name', $this->university->name);
        $this->assertSame('123 Manila Way', $this->university->address);
        $this->assertTrue($this->university->is_approved);

        // Pending edit fields are captured
        $this->assertSame('pending', $this->university->edit_status);
        $this->assertNotNull($this->university->pending_edit);
        $this->assertSame('Updated University Name', $this->university->pending_edit['name']);
        $this->assertSame('456 Quezon Blvd', $this->university->pending_edit['address']);
        // Institution type was updated immediately on the live model
        $this->assertSame('Private', $this->university->institution_type);
    }

    public function test_institution_updating_only_institution_type_updates_immediately_without_admin_approval(): void
    {
        $payload = [
            'name' => 'Original University Name',
            'abbreviation' => 'OUN',
            'address' => '123 Manila Way',
            'website' => 'https://original-uni.edu.ph',
            'institution_type' => 'Private',
        ];

        $response = $this->actingAs($this->institutionUser)
            ->putJson('/api/institution/my-school', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'School profile updated successfully.',
            ]);

        $this->university->refresh();

        $this->assertSame('Private', $this->university->institution_type);
        $this->assertNull($this->university->pending_edit);
        $this->assertNull($this->university->edit_status);
    }

    public function test_admin_pending_universities_includes_edit_requests_with_distinct_label(): void
    {
        // Put the university into pending edit state
        $this->university->update([
            'pending_edit' => [
                'name' => 'Updated University Name',
                'abbreviation' => 'UUN',
                'address' => '456 Quezon Blvd',
            ],
            'edit_status' => 'pending',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/admin/pending-universities');

        $response->assertStatus(200);

        $data = $response->json('data');
        $item = collect($data)->firstWhere('id', $this->university->university_id);

        $this->assertNotNull($item);
        $this->assertSame('edit', $item['request_type']);
        $this->assertSame('Edit University', $item['request_type_label']);
        $this->assertSame('Updated University Name', $item['pending_edit']['name']);
    }

    public function test_admin_can_approve_university_edit_request(): void
    {
        $this->university->update([
            'pending_edit' => [
                'name' => 'Newly Approved University Name',
                'abbreviation' => 'NAUN',
                'address' => '789 Makati Ave',
            ],
            'edit_status' => 'pending',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->patchJson("/api/admin/universities/{$this->university->university_id}/approve");

        $response->assertStatus(200);

        $this->university->refresh();

        // Live fields are updated
        $this->assertSame('Newly Approved University Name', $this->university->name);
        $this->assertSame('NAUN', $this->university->abbreviation);
        $this->assertSame('789 Makati Ave', $this->university->address);

        // Edit state is cleared/approved
        $this->assertNull($this->university->pending_edit);
        $this->assertSame('approved', $this->university->edit_status);
        $this->assertTrue($this->university->is_approved);
    }

    public function test_admin_can_reject_university_edit_request(): void
    {
        $this->university->update([
            'pending_edit' => [
                'name' => 'Rejected University Name',
                'address' => '000 Fake St',
            ],
            'edit_status' => 'pending',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->patchJson("/api/admin/universities/{$this->university->university_id}/reject", [
                'reason' => 'Address could not be verified by document check.',
            ]);

        $response->assertStatus(200);

        $this->university->refresh();

        // Live fields remain original
        $this->assertSame('Original University Name', $this->university->name);
        $this->assertSame('123 Manila Way', $this->university->address);

        // Remains approved and live for students
        $this->assertTrue($this->university->is_approved);
        $this->assertSame('approved', $this->university->status);

        // Edit status is rejected with reason
        $this->assertNull($this->university->pending_edit);
        $this->assertSame('rejected', $this->university->edit_status);
        $this->assertSame('Address could not be verified by document check.', $this->university->edit_rejection_reason);
    }
}
