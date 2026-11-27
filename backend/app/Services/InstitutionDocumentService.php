<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Institution;
use Illuminate\Support\Facades\Storage;

class InstitutionDocumentService
{
    public function __construct(
        protected CloudinaryService $cloudinary
    ) {}

    /**
     * Delete a stored institution or appeal document from Cloudinary or local storage.
     */
    public function deletePath(?string $path): bool
    {
        if (! $path) {
            return true;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $this->cloudinary->deleteByUrl($path);
        }

        if (Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }

        return true;
    }

    /**
     * Collect all unique stored document paths associated with an institution and its appeals.
     *
     * @return array<int, string>
     */
    public function collectInstitutionDocumentPaths(Institution $institution): array
    {
        $paths = [];

        if (! empty($institution->document_path)) {
            $paths[] = $institution->document_path;
        }

        foreach ($institution->appeals as $appeal) {
            if (! empty($appeal->document_path)) {
                $paths[] = $appeal->document_path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Delete a list of stored document paths, ignoring empty entries.
     *
     * @param  iterable<string>  $paths
     */
    public function deletePaths(iterable $paths): void
    {
        foreach ($paths as $path) {
            $this->deletePath($path);
        }
    }
}
