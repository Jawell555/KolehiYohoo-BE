<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\SchoolRoute;
use App\Models\University;
use App\Models\User;
use Tests\TestCase;

class SchoolRouteManagementTest extends TestCase
{
    private User $adminUser;

    private User $institutionUser;

    private User $otherInstitutionUser;

    private User $studentUser;

    private University $university;

    private SchoolRoute $route;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'email' => 'admin_route_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3,
            'is_active' => true,
        ]);

        $this->institutionUser = User::create([
            'email' => 'inst_route_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        $institution = Institution::create([
            'user_id' => $this->institutionUser->id,
            'institution_name' => 'Route Owner Academy',
            'first_name' => 'Route',
            'last_name' => 'Admin',
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->otherInstitutionUser = User::create([
            'email' => 'other_inst_route_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        Institution::create([
            'user_id' => $this->otherInstitutionUser->id,
            'institution_name' => 'Other Academy',
            'first_name' => 'Other',
            'last_name' => 'Admin',
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->studentUser = User::create([
            'email' => 'student_route_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 1,
            'is_active' => true,
        ]);

        $this->university = University::create([
            'institution_id' => $institution->institution_id,
            'name' => 'PUP Biñan Campus',
            'abbreviation' => 'PUPB',
            'institution_type' => 'Public',
            'address' => 'Biñan, Laguna',
            'latitude' => 14.3369,
            'longitude' => 121.0806,
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->route = SchoolRoute::create([
            'university_id' => $this->university->university_id,
            'title' => 'Central Mall Biñan to PUP Biñan Campus',
            'notes' => 'Original notes',
            'total_fare' => '₱27',
            'total_minutes' => 30,
            'legs' => [
                [
                    'mode' => 'jeepney',
                    'from_name' => 'Central Mall Biñan',
                    'from_lat' => 14.331,
                    'from_lng' => 121.084,
                    'to_name' => 'Biñan Crossing',
                    'to_lat' => 14.335,
                    'to_lng' => 121.082,
                    'minutes' => 15,
                    'fare' => '₱13',
                    'instructions' => null,
                ],
                [
                    'mode' => 'tricycle',
                    'from_name' => 'Biñan Crossing',
                    'from_lat' => 14.335,
                    'from_lng' => 121.082,
                    'to_name' => 'PUP Biñan Campus',
                    'to_lat' => 14.3369,
                    'to_lng' => 121.0806,
                    'minutes' => 15,
                    'fare' => '₱14',
                    'instructions' => null,
                ],
            ],
            'created_by' => $this->adminUser->id,
        ]);
    }

    public function test_admin_can_update_verified_route_and_clear_optional_fields(): void
    {
        $payload = [
            'title' => 'Central Mall Biñan to PUP Biñan (Updated)',
            'notes' => null,
            'total_fare' => '₱30',
            'total_minutes' => null,
            'legs' => [
                [
                    'mode' => 'bus',
                    'from_name' => 'Central Mall Terminal',
                    'from_lat' => 14.3315,
                    'from_lng' => 121.0845,
                    'to_name' => 'PUP Biñan Campus',
                    'to_lat' => 14.3369,
                    'to_lng' => 121.0806,
                    'minutes' => 20,
                    'fare' => '₱30',
                ],
            ],
        ];

        $response = $this->actingAs($this->adminUser)
            ->putJson("/api/school-routes/{$this->route->id}", $payload);

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $this->route->id)
            ->assertJsonPath('data.title', 'Central Mall Biñan to PUP Biñan (Updated)')
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.total_fare', '₱30')
            ->assertJsonPath('data.total_minutes', null)
            ->assertJsonCount(1, 'data.legs')
            ->assertJsonPath('data.legs.0.mode', 'bus')
            ->assertJsonPath('data.legs.0.from_name', 'Central Mall Terminal');

        $this->route->refresh();
        $this->assertSame('Central Mall Biñan to PUP Biñan (Updated)', $this->route->title);
        $this->assertNull($this->route->notes);
        $this->assertNull($this->route->total_minutes);
        $this->assertCount(1, $this->route->legs);
    }

    public function test_owning_institution_can_update_verified_route(): void
    {
        $payload = [
            'title' => 'Updated by Institution',
            'notes' => 'Drop off at main gate',
            'total_fare' => '₱25',
            'total_minutes' => 25,
            'legs' => [
                [
                    'mode' => 'train',
                    'from_name' => 'Station A',
                    'from_lat' => 14.33,
                    'from_lng' => 121.08,
                    'to_name' => 'PUP Biñan Campus',
                    'to_lat' => 14.3369,
                    'to_lng' => 121.0806,
                    'minutes' => 25,
                    'fare' => '₱25',
                ],
            ],
        ];

        $response = $this->actingAs($this->institutionUser)
            ->putJson("/api/school-routes/{$this->route->id}", $payload);

        $response->assertStatus(200)
            ->assertJsonPath('data.title', 'Updated by Institution')
            ->assertJsonPath('data.legs.0.mode', 'train');
    }

    public function test_other_institution_and_student_cannot_update_route(): void
    {
        $payload = [
            'title' => 'Unauthorized Edit',
            'legs' => [
                [
                    'mode' => 'jeepney',
                    'from_name' => 'Stop A',
                    'from_lat' => 14.33,
                    'from_lng' => 121.08,
                    'to_name' => 'PUP Biñan Campus',
                    'to_lat' => 14.3369,
                    'to_lng' => 121.0806,
                ],
            ],
        ];

        $this->actingAs($this->otherInstitutionUser)
            ->putJson("/api/school-routes/{$this->route->id}", $payload)
            ->assertStatus(403);

        $this->actingAs($this->studentUser)
            ->putJson("/api/school-routes/{$this->route->id}", $payload)
            ->assertStatus(403);
    }

    public function test_updating_missing_route_returns_404(): void
    {
        $this->actingAs($this->adminUser)
            ->putJson('/api/school-routes/999999', [
                'title' => 'Missing',
                'legs' => [
                    [
                        'mode' => 'walk',
                        'from_name' => 'A',
                        'from_lat' => 14.33,
                        'from_lng' => 121.08,
                        'to_name' => 'B',
                        'to_lat' => 14.3369,
                        'to_lng' => 121.0806,
                    ],
                ],
            ])
            ->assertStatus(404);
    }
}
