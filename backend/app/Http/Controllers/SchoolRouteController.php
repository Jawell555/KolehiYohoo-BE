<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SchoolRoute;
use App\Models\University;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SchoolRouteController extends Controller
{
    private const MODES = ['jeepney', 'tricycle', 'bus', 'train', 'walk', 'other'];

    public function index(Request $request, int $id): JsonResponse
    {
        $university = University::find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        $user = auth('sanctum')->user() ?? $request->user();
        if (! $university->is_approved && ! $this->canManage($user, $university)) {
            return response()->json(['message' => 'University not found'], 404);
        }

        $routes = SchoolRoute::where('university_id', $university->university_id)
            ->orderBy('title')
            ->get()
            ->map(fn (SchoolRoute $route) => $route->toApiArray())
            ->values();

        return response()->json(['data' => $routes]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $university = University::find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        if (! $this->canManage($request->user(), $university)) {
            return response()->json(['message' => 'You cannot manage routes for this school.'], 403);
        }

        $route = SchoolRoute::create(array_merge($this->validated($request), [
            'university_id' => $university->university_id,
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['data' => $route->toApiArray()], 201);
    }

    public function update(Request $request, int $routeId): JsonResponse
    {
        $route = SchoolRoute::find($routeId);

        if (! $route) {
            return response()->json(['message' => 'Route not found'], 404);
        }

        $university = University::find($route->university_id);

        if (! $university || ! $this->canManage($request->user(), $university)) {
            return response()->json(['message' => 'You cannot manage routes for this school.'], 403);
        }

        $route->update($this->validated($request));

        return response()->json(['data' => $route->fresh()->toApiArray()]);
    }

    public function destroy(Request $request, int $routeId): JsonResponse
    {
        $route = SchoolRoute::find($routeId);

        if (! $route) {
            return response()->json(['message' => 'Route not found'], 404);
        }

        $university = University::find($route->university_id);

        if (! $university || ! $this->canManage($request->user(), $university)) {
            return response()->json(['message' => 'You cannot manage routes for this school.'], 403);
        }

        $route->delete();

        return response()->json(['message' => 'Route deleted.', 'id' => $routeId]);
    }

    private function canManage(?User $user, University $university): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->role_name === 'admin') {
            return true;
        }

        if ($user->role_name === 'institution') {
            $institution = $user->institution;

            return $institution
                && $institution->is_approved
                && (int) $university->institution_id === (int) $institution->institution_id;
        }

        return false;
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'notes' => 'nullable|string|max:1000',
            'total_fare' => 'nullable|string|max:60',
            'total_minutes' => 'nullable|integer|min:1|max:1440',
            'legs' => 'required|array|min:1|max:8',
            'legs.*.mode' => 'required|string|in:'.implode(',', self::MODES),
            'legs.*.from_name' => 'required|string|max:150',
            'legs.*.from_lat' => 'required|numeric|between:-90,90',
            'legs.*.from_lng' => 'required|numeric|between:-180,180',
            'legs.*.to_name' => 'required|string|max:150',
            'legs.*.to_lat' => 'required|numeric|between:-90,90',
            'legs.*.to_lng' => 'required|numeric|between:-180,180',
            'legs.*.minutes' => 'nullable|integer|min:1|max:1440',
            'legs.*.fare' => 'nullable|string|max:40',
            'legs.*.instructions' => 'nullable|string|max:300',
        ]);

        $data['legs'] = array_map(fn (array $leg) => [
            'mode' => $leg['mode'],
            'from_name' => $leg['from_name'],
            'from_lat' => (float) $leg['from_lat'],
            'from_lng' => (float) $leg['from_lng'],
            'to_name' => $leg['to_name'],
            'to_lat' => (float) $leg['to_lat'],
            'to_lng' => (float) $leg['to_lng'],
            'minutes' => isset($leg['minutes']) ? (int) $leg['minutes'] : null,
            'fare' => $leg['fare'] ?? null,
            'instructions' => $leg['instructions'] ?? null,
        ], $data['legs']);

        return $data;
    }
}
