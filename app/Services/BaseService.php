<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

abstract class BaseService {
    protected function handleImageUpload($image, string $folder, ?string $oldImagePath = null): string {
        /** @var UploadedFile $image */
        if ($oldImagePath) {
            Storage::disk('r2')->deleteDirectory(dirname($oldImagePath));
        }

        try {
            $storedPath = $image->store($folder . '/' . Str::random(10), 'r2');

            if ($storedPath === false) {
                throw new RuntimeException('R2 upload returned false.');
            }

            return $storedPath;
        } catch (Throwable $exception) {
            Log::error('Asset upload failed', [
                'disk' => 'r2',
                'folder' => $folder,
                'old_image_path' => $oldImagePath,
                'original_name' => $image->getClientOriginalName(),
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    protected function formatDate(?string $date): ?string {
        return $date ? Carbon::parse($date)->setTimezone('UTC') : null;
    }

    protected function getBasicFilters(array $filters): array {
        return [
            'sort_field' => $filters['sort_field'] ?? 'created_at',
            'sort_direction' => in_array(strtolower($filters['sort_direction'] ?? ''), ['asc', 'desc'])
              ? strtolower($filters['sort_direction'])
              : 'desc',
            'per_page' => (int) ($filters['per_page'] ?? 10),
            'page' => (int) ($filters['page'] ?? 1),
        ];
    }

    protected function applySorting($query, ?string $sortField, ?string $sortDirection, string $table) {
        if ($sortField) {
            $direction = strtolower($sortDirection) === 'asc' ? 'asc' : 'desc';
            $query->orderBy("$table.$sortField", $direction);
        }

        return $query;
    }

    protected function paginateAndSort($query, array $filters, string $table) {
        $perPage = (int) ($filters['per_page'] ?? 10);
        $page = (int) ($filters['page'] ?? 1);

        // Apply sorting before pagination
        if (isset($filters['sortField'])) {
            // Clone the query to maintain the original query state
            $sortQuery = clone $query;

            if (str_contains($filters['sortField'], '.')) {
                // Handle relation sorting
                [$relation, $field] = explode('.', $filters['sortField']);
                $sortQuery->join($relation, "$table.{$relation}_id", '=', "$relation.id")
                    ->orderBy("$relation.$field", $filters['sortDirection'] ?? 'desc')
                    ->select("$table.*");
            } else {
                // Regular column sorting
                $sortQuery->orderBy(
                    "$table.{$filters['sortField']}",
                    $filters['sortDirection'] ?? 'desc'
                );
            }

            return $sortQuery->paginate($perPage, ['*'], 'page', $page);
        }

        // Default sorting by updated_at
        return $query->orderBy("$table.updated_at", 'desc')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    protected function paginateQuery($query, $perPage = 10) {
        return $query->paginate($perPage)->withQueryString();
    }
}
