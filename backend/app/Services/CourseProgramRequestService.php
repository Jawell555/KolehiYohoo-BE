<?php

namespace App\Services;

use App\Models\CourseProgramRequest;
use App\Models\User;
use App\Models\University;
use Illuminate\Support\Collection;

class CourseProgramRequestService
{
    public function __construct(private CourseCatalogService $courseCatalog) {}

    /**
     * @param  array<int, array{course_name: string, category_name?: string|null}>  $programs
     * @return array{matched_course_ids: array<int, int>, requests_created: int, duplicates_skipped: int}
     */
    public function queueMissingPrograms(
        University $university,
        User $requester,
        array $programs,
        ?Collection $catalog = null,
    ): array {
        $catalog ??= $this->courseCatalog->coursesByNormalizedName();
        $pendingNames = CourseProgramRequest::query()
            ->where('university_id', $university->university_id)
            ->where('status', 'pending')
            ->pluck('normalized_name')
            ->flip();
        $seenNames = [];
        $matchedCourseIds = [];
        $requestsCreated = 0;
        $duplicatesSkipped = 0;

        foreach ($programs as $program) {
            $name = trim(preg_replace('/\s+/u', ' ', $program['course_name']));
            $normalizedName = CourseCatalogService::normalizeName($name);

            if (isset($seenNames[$normalizedName])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenNames[$normalizedName] = true;

            if ($catalog->has($normalizedName)) {
                $matchedCourseIds[] = (int) $catalog->get($normalizedName)->course_id;
                continue;
            }

            if ($pendingNames->has($normalizedName)) {
                $duplicatesSkipped++;
                continue;
            }

            CourseProgramRequest::create([
                'university_id' => $university->university_id,
                'institution_id' => $university->institution_id,
                'requested_by_user_id' => $requester->id,
                'course_name' => $name,
                'category_name' => trim($program['category_name'] ?? '') ?: 'General',
                'normalized_name' => $normalizedName,
                'status' => 'pending',
            ]);

            $pendingNames->put($normalizedName, true);
            $requestsCreated++;
        }

        return [
            'matched_course_ids' => array_values(array_unique($matchedCourseIds)),
            'requests_created' => $requestsCreated,
            'duplicates_skipped' => $duplicatesSkipped,
        ];
    }
}
