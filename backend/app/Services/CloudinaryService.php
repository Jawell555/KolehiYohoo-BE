<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CloudinaryService
{
    private ?string $cloudName;

    private ?string $apiKey;

    private ?string $apiSecret;

    public function __construct()
    {
        $this->cloudName = (string) config('services.cloudinary.cloud_name');
        $this->apiKey = (string) config('services.cloudinary.api_key');
        $this->apiSecret = (string) config('services.cloudinary.api_secret');

        $cloudinaryUrl = config('services.cloudinary.url');

        if ((empty($this->cloudName) || empty($this->apiKey) || empty($this->apiSecret)) && ! empty($cloudinaryUrl)) {
            $parsed = parse_url((string) $cloudinaryUrl);
            if (is_array($parsed)) {
                $this->cloudName = $this->cloudName ?: ($parsed['host'] ?? null);
                $this->apiKey = $this->apiKey ?: ($parsed['user'] ?? null);
                $this->apiSecret = $this->apiSecret ?: ($parsed['pass'] ?? null);
            }
        }
    }

    /**
     * Determine whether Cloudinary API credentials are fully configured.
     */
    public function isConfigured(): bool
    {
        return ! empty($this->cloudName) && ! empty($this->apiKey) && ! empty($this->apiSecret);
    }

    /**
     * Mark an uploaded asset as confirmed by removing the temporary upload tag.
     */
    public function confirmAsset(string $publicId): bool
    {
        return $this->removeTag('temp_upload', [$publicId]);
    }

    /**
     * Remove a tag from specified public IDs.
     *
     * @param  array<int, string>  $publicIds
     */
    public function removeTag(string $tag, array $publicIds): bool
    {
        if (! $this->isConfigured() || empty($publicIds)) {
            return false;
        }

        try {
            $response = Http::withBasicAuth((string) $this->apiKey, (string) $this->apiSecret)
                ->timeout(15)
                ->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/image/tags", [
                    'tag' => $tag,
                    'public_ids' => array_values($publicIds),
                    'command' => 'remove',
                ]);

            if (! $response->successful()) {
                Log::warning('Cloudinary removeTag failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'tag' => $tag,
                    'public_ids' => $publicIds,
                ]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::error('Cloudinary removeTag error: '.$e->getMessage(), [
                'tag' => $tag,
                'public_ids' => $publicIds,
            ]);

            return false;
        }
    }

    /**
     * Delete an asset from Cloudinary by its public ID.
     */
    public function deleteAsset(string $publicId, string $resourceType = 'image'): bool
    {
        if (! $this->isConfigured() || empty($publicId)) {
            return false;
        }

        $normalizedType = in_array($resourceType, ['image', 'raw', 'video'], true) ? $resourceType : 'image';

        try {
            $response = Http::withBasicAuth((string) $this->apiKey, (string) $this->apiSecret)
                ->timeout(15)
                ->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/{$normalizedType}/destroy", [
                    'public_id' => $publicId,
                    'invalidate' => true,
                ]);

            if (! $response->successful()) {
                Log::warning('Cloudinary deleteAsset failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'public_id' => $publicId,
                    'resource_type' => $normalizedType,
                ]);

                return false;
            }

            $result = $response->json('result');

            return $result === 'ok' || $result === 'not found';
        } catch (Throwable $e) {
            Log::error('Cloudinary deleteAsset error: '.$e->getMessage(), [
                'public_id' => $publicId,
                'resource_type' => $normalizedType,
            ]);

            return false;
        }
    }

    /**
     * Delete multiple assets by public IDs using the Admin API.
     *
     * @param  array<int, string>  $publicIds
     * @return array<string, string>
     */
    public function deleteAssets(array $publicIds): array
    {
        if (! $this->isConfigured() || empty($publicIds)) {
            return [];
        }

        try {
            $response = Http::withBasicAuth((string) $this->apiKey, (string) $this->apiSecret)
                ->timeout(30)
                ->delete("https://api.cloudinary.com/v1_1/{$this->cloudName}/resources/image/upload", [
                    'public_ids' => array_values($publicIds),
                    'invalidate' => true,
                ]);

            if (! $response->successful()) {
                Log::warning('Cloudinary deleteAssets failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [];
            }

            return (array) ($response->json('deleted') ?? []);
        } catch (Throwable $e) {
            Log::error('Cloudinary deleteAssets error: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Delete an asset from Cloudinary using its full URL.
     */
    public function deleteByUrl(string $url): bool
    {
        $resourceType = $this->extractResourceType($url);
        $publicId = $this->extractPublicId($url, $resourceType !== 'raw');
        if (! $publicId) {
            return false;
        }

        return $this->deleteAsset($publicId, $resourceType);
    }

    /**
     * Determine the Cloudinary resource type ("image", "raw", or "video") from an asset URL.
     */
    public function extractResourceType(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! $path) {
            return 'image';
        }

        if (preg_match('~/(image|raw|video)/upload/~', $path, $matches)) {
            return $matches[1];
        }

        return 'image';
    }

    /**
     * Search for assets tagged with a temporary tag older than a given relative age.
     *
     * @return array<int, string> List of public IDs
     */
    public function getOrphanedAssets(string $tag = 'temp_upload', string $olderThan = '1d', int $maxResults = 100): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        try {
            $response = Http::withBasicAuth((string) $this->apiKey, (string) $this->apiSecret)
                ->timeout(20)
                ->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/resources/search", [
                    'expression' => "tags:{$tag} AND created_at < {$olderThan}",
                    'max_results' => $maxResults,
                ]);

            if (! $response->successful()) {
                Log::warning('Cloudinary search orphaned assets failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [];
            }

            $resources = $response->json('resources') ?? [];
            $publicIds = [];

            foreach ($resources as $res) {
                if (! empty($res['public_id'])) {
                    $publicIds[] = (string) $res['public_id'];
                }
            }

            return $publicIds;
        } catch (Throwable $e) {
            Log::error('Cloudinary search orphaned assets error: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Safely extract the Cloudinary public ID from a standard or transformed Cloudinary asset URL.
     */
    public function extractPublicId(string $url, ?bool $stripExtension = null): ?string
    {
        if (! str_contains($url, 'cloudinary.com')) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! $path) {
            return null;
        }

        $pos = strpos($path, '/upload/');
        if ($pos === false) {
            return null;
        }

        $afterUpload = substr($path, $pos + strlen('/upload/'));
        $segments = explode('/', $afterUpload);

        $publicIdSegments = [];
        $foundVersion = false;

        foreach ($segments as $segment) {
            if (! $foundVersion && preg_match('/^v\d+$/', $segment)) {
                $foundVersion = true;

                continue;
            }

            // Skip image transformations like "c_fill,w_600,h_240" or "f_auto,q_auto" before version
            if (! $foundVersion && preg_match('/^[a-z]{1,3}_[a-z0-9_-]+(?:,[a-z]{1,3}_[a-z0-9_-]+)*$/i', $segment)) {
                continue;
            }

            $publicIdSegments[] = $segment;
        }

        if (empty($publicIdSegments)) {
            return null;
        }

        $fullPathWithExtension = implode('/', $publicIdSegments);
        $shouldStripExtension = $stripExtension ?? ($this->extractResourceType($url) !== 'raw');

        return $shouldStripExtension
            ? preg_replace('/\.[^.]+$/', '', $fullPathWithExtension)
            : $fullPathWithExtension;
    }

    public function uploadDocument(UploadedFile $file, string $folder = 'kolehiyohoo/institution_documents'): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $timestamp = time();
        $paramToSign = [
            'folder' => $folder,
            'timestamp' => $timestamp,
        ];
        ksort($paramToSign);

        $signaturePayLoad = collect($paramToSign)
            ->map(fn ($value, $key) => "{$key}={$value}")
            ->implode('&').$this->apiSecret;

        $signature = sha1($signaturePayLoad);

        $stream = fopen($file->getRealPath(), 'r');
        if ($stream === false) {
            Log::error('Cloudinary uploadDocument failed: Unable to open uploaded file stream.');

            return null;
        }

        try {
            $response = Http::timeout(30)
                ->attach('file', $stream, $file->getClientOriginalName())
                ->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/auto/upload", [
                    'api_key' => $this->apiKey,
                    'timestamp' => $timestamp,
                    'folder' => $folder,
                    'signature' => $signature,
                ]);

            if (! $response->successful()) {
                Log::warning('Cloudinary uploadDocument failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return null;
            }

            return [
                'url' => $response->json('secure_url'),
                'public_id' => $response->json('public_id'),
                'resource_type' => $response->json('resource_type'),
            ];
        } catch (Throwable $e) {
            Log::error('Cloudinary uploadDocument error: '.$e->getMessage(), [
                'folder' => $folder,
            ]);

            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
