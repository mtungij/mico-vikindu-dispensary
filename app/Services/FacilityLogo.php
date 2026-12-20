<?php

namespace App\Services;

use App\Models\Facility;
use Illuminate\Support\Facades\Storage;

class FacilityLogo
{
    /** @return array{path: string, mime: string, width: int, height: int}|null */
    public function image(?Facility $facility): ?array
    {
        if (blank($facility?->logo_path)) {
            return null;
        }

        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($facility->logo_path));

        if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return null;
        }

        $image = @getimagesize($path);
        $mime = $image['mime'] ?? null;

        return in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)
            ? ['path' => $path, 'mime' => $mime, 'width' => $image[0], 'height' => $image[1]]
            : null;
    }
}
