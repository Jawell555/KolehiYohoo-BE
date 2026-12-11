<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreRequirementTypeRequest;
use App\Http\Requests\UpdateRequirementTypeRequest;
use App\Http\Resources\RequirementTypeResource;
use App\Models\RequirementType;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class RequirementTypeController extends Controller
{
    /**
     * Admin view: return all requirement types ordered alphabetically.
     */
    public function adminIndex(): JsonResponse
    {
        $items = RequirementType::query()
            ->orderBy('requirement')
            ->get();

        return response()->json([
            'data' => RequirementTypeResource::collection($items),
        ]);
    }

    /**
     * Admin creates a new requirement type.
     */
    public function store(StoreRequirementTypeRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $item = DB::transaction(function () use ($validated) {
            $nextId = ((int) RequirementType::query()->max('req_type_id')) + 1;

            return RequirementType::create([
                'req_type_id' => $nextId,
                'requirement' => trim($validated['name']),
            ]);
        });

        return response()->json([
            'message' => 'Requirement type created successfully.',
            'data' => (new RequirementTypeResource($item))->resolve(),
        ], 201);
    }

    /**
     * Admin updates an existing requirement type.
     */
    public function update(UpdateRequirementTypeRequest $request, int $id): JsonResponse
    {
        $item = RequirementType::findOrFail($id);
        $validated = $request->validated();

        $item->update([
            'requirement' => trim($validated['name']),
        ]);

        return response()->json([
            'message' => 'Requirement type updated successfully.',
            'data' => (new RequirementTypeResource($item))->resolve(),
        ]);
    }

    /**
     * Admin deletes a requirement type.
     */
    public function destroy(int $id): JsonResponse
    {
        $item = RequirementType::findOrFail($id);

        try {
            $item->delete();
        } catch (QueryException) {
            return response()->json([
                'message' => 'Cannot delete a requirement type that is currently in use by universities.',
            ], 422);
        }

        return response()->json([
            'message' => 'Requirement type deleted successfully.',
        ]);
    }
}
