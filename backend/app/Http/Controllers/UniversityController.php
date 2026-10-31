<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\University;
use Illuminate\Http\Request;

class UniversityController extends Controller
{
    public function index(Request $request)
    {
        $query = University::query()
        ->where('is_approved', true)
        ->withCount('courses')->orderBy('name');

        $courseId = $request->integer('course_id');
        $courseText = trim((string) $request->query('course', ''));
        $location = trim((string) $request->query('location', ''));
        $type = strtolower(trim((string) $request->query('type', '')));

        if ($courseId > 0) {
            $query->whereHas('courses', fn ($q) => $q->where('courses.course_id', $courseId));
        } elseif ($courseText !== '') {
            $patterns = Course::searchPatterns($courseText);
            $query->whereHas('courses', function ($q) use ($patterns) {
                $q->where(function ($w) use ($patterns) {
                    foreach ($patterns as $p) {
                        $w->orWhere('courses.course_name', 'ILIKE', '%' . Course::escapeLike($p) . '%');
                    }
                });
            });
        }

        if (in_array($type, ['public', 'private'], true)) {
            $query->where('institution_type', 'ILIKE', $type . '%');
        }

        if ($location !== '') {
            $loc = '%' . Course::escapeLike($this->normalizeText($location)) . '%';
            $query->where(function ($w) use ($loc) {
                $w->whereRaw("translate(lower(coalesce(address, '')), 'ñÑ', 'nn') LIKE ?", [$loc])
                    ->orWhereRaw("translate(lower(name), 'ñÑ', 'nn') LIKE ?", [$loc]);
            });
        }

        $origin = $this->parseOrigin($request);

        if ($request->query('lat') !== null || $request->query('lng') !== null) {
            if ($origin === null) {
                return response()->json(['message' => 'Invalid coordinates. lat must be -90..90 and lng -180..180.'], 422);
            }
        }

        $radius = $request->query('radius_km');
        if ($radius !== null && $radius !== '') {
            if ($origin === null || !is_numeric($radius) || (float) $radius <= 0 || (float) $radius > 20000) {
                return response()->json(['message' => 'radius_km must be a positive number and requires lat and lng.'], 422);
            }
            $radius = (float) $radius;
        } else {
            $radius = null;
        }

        $rows = $query->get()->map(fn (University $u) => $u->toApiArray());

        if ($origin !== null) {
            $rows = $rows->map(function (array $row) use ($origin) {
                $row['distance_km'] = ($row['latitude'] !== null && $row['longitude'] !== null)
                    ? round(self::haversineKm($origin['lat'], $origin['lng'], $row['latitude'], $row['longitude']), 2)
                    : null;
                return $row;
            });

            if ($radius !== null) {
                $rows = $rows->filter(fn (array $r) => $r['distance_km'] !== null && $r['distance_km'] <= $radius);
            }

            $rows = $rows->sort(function (array $a, array $b) {
                if ($a['distance_km'] === null && $b['distance_km'] === null) {
                    return strcasecmp($a['name'], $b['name']);
                }
                if ($a['distance_km'] === null) return 1;
                if ($b['distance_km'] === null) return -1;
                return [$a['distance_km'], strtolower($a['name'])] <=> [$b['distance_km'], strtolower($b['name'])];
            });
        }

        return response()->json(['data' => $rows->values()]);
    }

    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0088;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * asin(min(1.0, sqrt($a)));
    }

    private function parseOrigin(Request $request): ?array
    {
        $lat = $request->query('lat');
        $lng = $request->query('lng');

        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }

        $lat = (float) $lat;
        $lng = (float) $lng;

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    public function show(int $id)
    {
        $university = University::with('courses.category')->withCount('courses')
        ->where('is_approved', true)
        ->find($id);

        if (!$university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        return response()->json(['data' => $university->toApiArray()]);
    }

    private function normalizeText(string $value): string
    {
        return str_replace(['ñ', 'Ñ'], 'n', mb_strtolower($value));
    }
}
