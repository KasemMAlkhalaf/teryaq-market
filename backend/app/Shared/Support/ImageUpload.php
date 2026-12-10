<?php

namespace App\Shared\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores a public image (product photos, logos, category images) after
 * checking what it really is and how big it is. Returns where it went.
 */
final class ImageUpload
{
    public const DISK = 'media';

    /**
     * @return array{path: string, width: int, height: int}
     *
     * @throws ValidationException
     */
    public static function store(UploadedFile $file, string $directory, string $field = 'image', int $minSide = 0): array
    {
        [, $extension] = FileSniffer::assert($file, FileSniffer::IMAGES, $field, 'الصورة يجب أن تكون JPG أو PNG أو WEBP.');

        $size = @getimagesize($file->getRealPath());
        if ($size === false) {
            throw ValidationException::withMessages([$field => 'تعذّرت قراءة الصورة.']);
        }
        [$width, $height] = $size;
        if ($minSide > 0 && min($width, $height) < $minSide) {
            throw ValidationException::withMessages([$field => "الصورة صغيرة؛ أقل ضلع يجب أن يكون {$minSide} بكسل على الأقل."]);
        }

        $path = trim($directory, '/').'/'.Str::uuid()->toString().'.'.$extension;
        Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'public']);

        return ['path' => $path, 'width' => $width, 'height' => $height];
    }

    public static function url(?string $path): ?string
    {
        return $path ? Storage::disk(self::DISK)->url($path) : null;
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
