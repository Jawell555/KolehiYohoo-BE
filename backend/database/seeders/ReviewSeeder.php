<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Review;
use App\Models\University;
use Illuminate\Database\Seeder;

class ReviewSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $universities = University::where('is_approved', true)->get();

        if ($universities->isEmpty()) {
            return;
        }

        $reviewTemplates = [
            [
                'role' => 'Anonymous Student',
                'program' => 'BS Information Technology',
                'year_level' => '4th Year',
                'sentiment' => 'positive',
                'title' => 'Strong hands-on curriculum and approachable professors',
                'content' => 'The computing and IT curriculum is well-paced and emphasizes practical projects. Most professors have actual industry experience and are willing to mentor outside regular consultation hours. Facilities and computer laboratories have been updated with capable workstations.',
                'tags' => ['Academics', 'Faculty', 'Facilities'],
                'helpful_count' => 24,
            ],
            [
                'role' => 'Anonymous Student',
                'program' => 'BS Computer Engineering',
                'year_level' => '3rd Year',
                'sentiment' => 'constructive',
                'title' => 'Solid technical background, but prepare for heavy workloads',
                'content' => 'You will definitely learn a lot, especially in hardware programming and network fundamentals. However, the schedule during midterm and finals week can be overwhelming with overlapping machine problems. Time management is crucial.',
                'tags' => ['Academics', 'Workload'],
                'helpful_count' => 18,
            ],
            [
                'role' => 'Anonymous Alumnus',
                'program' => 'BS Business Administration',
                'year_level' => 'Batch 2024',
                'sentiment' => 'positive',
                'title' => 'Great community and active student organizations',
                'content' => 'Campus life is vibrant thanks to student-led organizations and annual university summits. It gave me valuable leadership experience before entering the corporate world. Supportive environment for students who want to build soft skills.',
                'tags' => ['Campus Life', 'Organizations'],
                'helpful_count' => 15,
            ],
            [
                'role' => 'Anonymous Student',
                'program' => 'BS Computer Science',
                'year_level' => '2nd Year',
                'sentiment' => 'constructive',
                'title' => 'Good faculty, but administrative processes need streamlining',
                'content' => 'Academically, the professors are competent and supportive. The major bottleneck is administrative coordination during enrollment and payment clearance. If you plan your schedule early and prepare your documents, it gets much smoother.',
                'tags' => ['Administration', 'Enrollment'],
                'helpful_count' => 31,
            ],
            [
                'role' => 'Anonymous Student',
                'program' => 'BS Architecture',
                'year_level' => '4th Year',
                'sentiment' => 'positive',
                'title' => 'Well-lit drafting studios and collaborative environment',
                'content' => 'The dedicated design and drafting rooms provide ample space for scale models and drafting tables. Fellow students in higher batches often help lower years with critiques and portfolio building.',
                'tags' => ['Facilities', 'Campus Life'],
                'helpful_count' => 12,
            ],
            [
                'role' => 'Anonymous Student',
                'program' => 'BS Nursing',
                'year_level' => '3rd Year',
                'sentiment' => 'constructive',
                'title' => 'Clinical rotations are top-tier, but hospital commute can be tough',
                'content' => 'The clinical training and simulation labs prepare you thoroughly for hospital duty. That said, affiliated hospital assignments are spread across different districts, so budget extra travel time during rotation weeks.',
                'tags' => ['Academics', 'Facilities'],
                'helpful_count' => 20,
            ],
        ];

        foreach ($universities as $university) {
            $existingCount = Review::where('university_id', $university->university_id)->count();
            if ($existingCount > 0) {
                continue;
            }

            foreach ($reviewTemplates as $template) {
                Review::create([
                    'university_id' => $university->university_id,
                    'title' => $template['title'],
                    'content' => $template['content'],
                    'sentiment' => $template['sentiment'],
                    'author_role' => $template['role'],
                    'academic_program' => $template['program'],
                    'year_level' => $template['year_level'],
                    'tags' => $template['tags'],
                    'helpful_count' => $template['helpful_count'],
                    'source' => 'platform',
                    'is_approved' => true,
                ]);
            }
        }
    }
}
