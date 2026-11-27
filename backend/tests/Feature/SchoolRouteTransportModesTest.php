<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\University;
use App\Models\User;
use Tests\TestCase;

class SchoolRouteTransportModesTest extends TestCase
{
    private User $institutionUser;

    private University $university;

    protected function setUp(): void
    {
        parent::setUp();

        $this->institutionUser = User::create([
            'email' => 'inst_route_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2, // institution
            'is_active' => true,
        ]);

        $institution = Institution::create([
            'user_id' => $this->institutionUser->id,
            'institution_name' => 'Route Test Institution',
            'first_name' => 'Test',
            'last_name' => 'Dean',
            'is_approved' => true,
            'status' => 'approved',
        ]);

        $this->university = University::create([
            'institution_id' => $institution->institution_id,
            'name' => 'Far Away University',
            'abbreviation' => 'FAU',
            'institution_type' => 'Public',
            'address' => '1 Long Distance Road',
            'website' => 'https://far-away.edu.ph',
            'is_approved' => true,
            'status' => 'approved',
        ]);
    }

    private function leg(string $mode, array $overrides = []): array
    {
        return array_merge([
            'mode' => $mode,
            'from_name' => 'Origin',
            'from_lat' => 14.5381,
            'from_lng' => 121.0006,
            'to_name' => 'Destination',
            'to_lat' => 14.3369,
            'to_lng' => 121.0806,
        ], $overrides);
    }

    public function test_institution_can_save_a_route_with_train_and_bus_legs(): void
    {
        $payload = [
            'title' => 'LRT-1 then bus to campus',
            'total_fare' => 'PHP 80 total',
            'legs' => [
                $this->leg('train', ['line' => 'LRT-1', 'minutes' => 25, 'fare' => 'PHP 30']),
                $this->leg('bus', ['minutes' => 50, 'fare' => 'PHP 50']),
            ],
        ];

        $response = $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.legs.0.mode', 'train')
            ->assertJsonPath('data.legs.0.line', 'LRT-1')
            ->assertJsonPath('data.legs.1.mode', 'bus')
            ->assertJsonPath('data.legs.1.line', null);
    }

    public function test_saved_train_route_is_returned_by_the_public_listing(): void
    {
        $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", [
                'title' => 'MRT-3 ride',
                'legs' => [$this->leg('train', ['line' => 'MRT-3'])],
            ])->assertStatus(201);

        $this->getJson("/api/universities/{$this->university->university_id}/routes")
            ->assertOk()
            ->assertJsonPath('data.0.legs.0.mode', 'train')
            ->assertJsonPath('data.0.legs.0.line', 'MRT-3');
    }

    public function test_unknown_mode_is_still_rejected(): void
    {
        $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", [
                'title' => 'Teleporter',
                'legs' => [$this->leg('teleport')],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['legs.0.mode']);
    }

    public function test_line_label_is_length_limited(): void
    {
        $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", [
                'title' => 'Too long line label',
                'legs' => [$this->leg('train', ['line' => str_repeat('A', 31)])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['legs.0.line']);
    }

    public function test_long_multi_modal_trips_can_have_up_to_twelve_steps(): void
    {
        $legs = array_fill(0, 12, $this->leg('bus'));

        $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", [
                'title' => 'Twelve steps',
                'legs' => $legs,
            ])->assertStatus(201);

        $this->actingAs($this->institutionUser)
            ->postJson("/api/universities/{$this->university->university_id}/routes", [
                'title' => 'Thirteen steps',
                'legs' => array_fill(0, 13, $this->leg('bus')),
            ])->assertStatus(422)->assertJsonValidationErrors(['legs']);
    }
}
