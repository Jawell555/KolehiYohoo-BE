<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseCategory;
use Illuminate\Support\Collection;

class CourseCatalogService
{
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * @return Collection<string, Course>
     */
    public function coursesByNormalizedName(): Collection
    {
        return Course::query()
            ->with('category')
            ->orderBy('course_id')
            ->get()
            ->groupBy(fn (Course $course) => self::normalizeName($course->course_name))
            ->map(fn (Collection $matches) => $matches->first());
    }

    public function findOrCreateCourse(string $name, string $categoryName, Collection $catalog): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $normalizedName = self::normalizeName($name);

        if ($catalog->has($normalizedName)) {
            return [$catalog->get($normalizedName), false];
        }

        $category = $this->findOrCreateCategory($categoryName);
        $course = Course::create([
            'course_name' => $name,
            'category_id' => $category->category_id,
            'completion_year' => 4,
        ]);
        $course->setRelation('category', $category);
        $catalog->put($normalizedName, $course);

        return [$course, true];
    }

    public function findOrCreateCategory(string $name): CourseCategory
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name)) ?: 'General';
        $normalizedName = self::normalizeName($name);

        $category = CourseCategory::query()
            ->orderBy('category_id')
            ->get()
            ->first(fn (CourseCategory $item) => self::normalizeName($item->category_name) === $normalizedName);

        return $category ?: CourseCategory::create(['category_name' => $name]);
    }
}
