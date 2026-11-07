<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\UniversityController;
use App\Models\SchoolRoute;
use Tests\TestCase;

class NearbySchoolFinderTest extends TestCase
{
    public function test_haversine_same_coordinates_returns_zero(): void
    {
        $dist = UniversityController::haversineKm(14.5995, 120.9842, 14.5995, 120.9842);
        $this->assertEqualsWithDelta(0.0, $dist, 0.001);
    }

    public function test_haversine_calculates_distance_accurately(): void
    {
        // Manila (14.5995, 120.9842) to Quezon City Hall (14.6488, 121.0509) ~ 9.0 - 9.5 km
        $dist = UniversityController::haversineKm(14.5995, 120.9842, 14.6488, 121.0509);
        $this->assertGreaterThan(8.5, $dist);
        $this->assertLessThan(10.0, $dist);
    }

    public function test_school_route_model_casts_and_api_array(): void
    {
        $route = new SchoolRoute([
            'university_id' => 1,
            'title' => 'Test Jeepney Route',
            'notes' => 'Direct ride',
            'total_fare' => '₱25.00',
            'total_minutes' => 30,
            'legs' => [
                [
                    'mode' => 'jeepney',
                    'from_name' => 'Terminal A',
                    'from_lat' => 14.5995,
                    'from_lng' => 120.9842,
                    'to_name' => 'Campus Gate',
                    'to_lat' => 14.6488,
                    'to_lng' => 121.0509,
                    'minutes' => 30,
                    'fare' => '₱25.00',
                ],
            ],
        ]);

        $this->assertIsArray($route->legs);
        $this->assertCount(1, $route->legs);
        $this->assertSame(30, $route->total_minutes);

        $apiArray = $route->toApiArray();
        $this->assertSame('Test Jeepney Route', $apiArray['title']);
        $this->assertSame('₱25.00', $apiArray['total_fare']);
        $this->assertSame(30, $apiArray['total_minutes']);
        $this->assertCount(1, $apiArray['legs']);
    }
}
