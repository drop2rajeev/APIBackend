<?php

declare(strict_types=1);

namespace App\Traits;

use App\Exceptions\ApiException;
use Illuminate\Http\UploadedFile;

/**
 * @author  Rajeev Gupta
 *
 * @purpose An uploaded image re-encoded as a smaller WebP: only our own bytes are ever stored or served, never the upload itself.
 */
trait CompressesImages
{
    /** WebP bytes no larger than $maxSide on the long edge. */
    protected function webpFrom(UploadedFile $file, int $maxSide, int $quality = 85): string
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($image === false) {
            throw new ApiException('That file is not a readable image.', 422);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxSide / max($width, $height));

        $scaled = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagesavealpha($scaled, true);

        ob_start();
        imagewebp($scaled, null, $quality);

        return (string) ob_get_clean();
    }
}
