<?php

use App\Exceptions\ApiException;
use App\Exceptions\ExceptionHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (! function_exists('generateRandomString')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Random letters + digits, cryptographically secure (used for portal passwords).
     */
    function generateRandomString(int $length = 10): string
    {
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $maxIndex = strlen($characters) - 1;
        $randomString = '';

        for ($i = 0; $i < $length; $i++) {
            $randomString .= $characters[random_int(0, $maxIndex)];
        }

        return $randomString;
    }
}

if (! function_exists('log_exception')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Write the exception, with file, line and trace, to the Laravel log, then hand it to ExceptionHandler::reportSystemError().
     */
    function log_exception(Throwable $exception): void
    {
        $context = [
            'exception' => get_class($exception),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
        ];

        try {
            Log::error($exception->getMessage(), $context);
        } catch (Throwable) {
            // Log facade not booted yet; a logging failure must never mask the original exception.
            error_log(sprintf('%s: %s in %s:%d', $context['exception'], $exception->getMessage(), $context['file'], $context['line']));
        }

        try {
            app(ExceptionHandler::class)->reportSystemError(exception: $exception);
        } catch (Throwable) {
            // Container not booted yet; the log above already has the error.
        }
    }
}

if (! function_exists('isValidEmail')) {
    /** @author Rajeev Gupta */
    function isValidEmail(mixed $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

if (! function_exists('isValidPhone')) {
    /** @author Rajeev Gupta */
    function isValidPhone(mixed $phone, int $digit = 10): bool
    {
        return preg_match('/^\d{'.$digit.'}$/', (string) $phone) === 1;
    }
}

if (! function_exists('padWithZeros')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Left-pad with zeros up to the length; a longer value is never truncated.
     */
    function padWithZeros(string $value, int $length = 4): string
    {
        return str_pad($value, max($length, strlen($value)), '0', STR_PAD_LEFT);
    }
}

if (! function_exists('uploadFile')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Store a file on S3 (FILESYSTEM_DISK=s3) or local storage, under public/ or private/; returns the stored path.
     */
    function uploadFile(mixed $file, string $path, ?string $filename = null, bool $isPrivate = true): string
    {
        $onS3 = config('filesystems.default') === 's3';

        // One bucket: public/ is readable through the bucket policy, private/ only through temporaryUrl().
        [$disk, $path] = match (true) {
            $onS3 => ['s3', ($isPrivate ? 'private/' : 'public/').$path],
            $isPrivate => ['local', $path],
            default => ['public', $path],
        };

        // A raw string is image data; an upload keeps its extension unless a web server would run or render it.
        $extension = match (true) {
            is_string($file) => 'png',
            $file instanceof UploadedFile => strtolower($file->getClientOriginalExtension()),
            default => strtolower($file->getExtension()),
        };
        $runnableExtensions = 'php\d?|phtml|phar|pht|phps|html?|xhtml|shtml|svgz?|xml|js|mjs|jsp|aspx?|cgi|pl|py|sh|htaccess|exe';
        $extension = preg_match('/^('.$runnableExtensions.')$/', $extension) === 1 ? 'bin' : $extension;
        $filename ??= Str::uuid().'.'.$extension;

        is_string($file)
            ? Storage::disk($disk)->put("{$path}/{$filename}", $file)
            : Storage::disk($disk)->putFileAs($path, $file, $filename);

        // Local public files are served through the storage/ link; every other path is the disk's own key.
        return $disk === 'public' ? "storage/{$path}/{$filename}" : "{$path}/{$filename}";
    }
}

if (! function_exists('compressImage')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Re-encode an image at the quality, down-scaled to maxWidth; null when it is not an image GD can read (store the original).
     */
    function compressImage(UploadedFile $file, int $quality = 100, ?int $maxWidth = 400): ?array
    {
        $realPath = $file->getRealPath();
        $info = @getimagesize($realPath);

        if ($info === false) {
            return null;
        }

        [$width, $height] = $info;
        $mime = $info['mime'] ?? $file->getClientMimeType();

        $source = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($realPath),
            'image/png' => @imagecreatefrompng($realPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($realPath) : false,
            'image/gif' => @imagecreatefromgif($realPath),
            default => false,
        };

        if (! $source) {
            return null;
        }

        $targetWidth = $width;
        $targetHeight = $height;
        if ($maxWidth !== null && $width > $maxWidth) {
            $targetWidth = $maxWidth;
            $targetHeight = (int) round($height * ($maxWidth / $width));
        }

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

        if (in_array($mime, ['image/png', 'image/gif', 'image/webp'], true)) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };

        ob_start();
        match ($extension) {
            // PNG takes 0 (best) – 9 (worst): 0–100 quality is mapped onto 9–0.
            'png' => imagepng($canvas, null, (int) round((100 - $quality) / 100 * 9)),
            'webp' => imagewebp($canvas, null, $quality),
            'gif' => imagegif($canvas),
            default => imagejpeg($canvas, null, $quality),
        };

        return ['content' => ob_get_clean(), 'extension' => $extension];
    }
}

if (! function_exists('unlinkFile')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Delete a file stored by uploadFile() (path or display URL); false when it is missing or the disk fails.
     */
    function unlinkFile(string $filePath): bool
    {
        if (Str::startsWith($filePath, ['http://', 'https://'])) {
            $filePath = rawurldecode((string) parse_url($filePath, PHP_URL_PATH));
        }

        $filePath = ltrim(str_replace('\\', '/', $filePath), '/');

        // Mirrors uploadFile(): S3 keys as stored, storage/ = local public disk, anything else = local private disk.
        [$disk, $relativePath] = match (true) {
            config('filesystems.default') === 's3' => ['s3', $filePath],
            Str::startsWith($filePath, 'storage/') => ['public', Str::after($filePath, 'storage/')],
            default => ['local', $filePath],
        };

        try {
            return Storage::disk($disk)->exists($relativePath) && Storage::disk($disk)->delete($relativePath);
        } catch (Throwable) {
            // A bucket or credential failure must not break the delete / update flow that called this.
            return false;
        }
    }
}

if (! function_exists('humanFileSize')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Bytes as a readable size: KB below 1 MB (smallest unit), MB below 1 GB, otherwise GB.
     */
    function humanFileSize(int $bytes, int $precision = 2): string
    {
        $kb = 1024;
        $mb = $kb * 1024;
        $gb = $mb * 1024;

        if ($bytes >= $gb) {
            return round($bytes / $gb, $precision).' GB';
        }

        if ($bytes >= $mb) {
            return round($bytes / $mb, $precision).' MB';
        }

        return round($bytes / $kb, $precision).' KB';
    }
}

if (! function_exists('uploadedFileMeta')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Every detail of an uploaded file: human-readable file_size, image_dimension "{width} X {height} px" (null for non-images).
     */
    function uploadedFileMeta(UploadedFile $file, ?object $authUser = null): array
    {
        $meta = [
            'uploaded_at' => date('Y-m-d H:i:s'),
            'uploaded_by' => trim($authUser?->display_name ?? ''),
            'file_name' => $file->getClientOriginalName(),
            'extension' => $file->getClientOriginalExtension(),
            'file_type' => $file->getClientMimeType(),
            'file_size' => humanFileSize((int) $file->getSize()),
            'image_dimension' => null,
        ];

        $dimensions = @getimagesize($file->getRealPath());
        if ($dimensions !== false) {
            $meta['image_dimension'] = sprintf('%d X %d px', $dimensions[0], $dimensions[1]);
        }

        return $meta;
    }
}

if (! function_exists('formatDate')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Any date (Carbon, DateTime, timestamp or string) in the format; null when empty.
     */
    function formatDate(mixed $date, string $format = 'Y-m-d H:i:s'): ?string
    {
        if (empty($date)) {
            return null;
        }

        if ($date instanceof Carbon) {
            return $date->format($format);
        }

        if ($date instanceof DateTimeInterface) {
            return Carbon::instance($date)->format($format);
        }

        if (is_numeric($date)) {
            return Carbon::createFromTimestamp((int) $date)->format($format);
        }

        return Carbon::parse($date)->format($format);
    }
}

if (! function_exists('getFlagUrl')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose flagcdn.com URL for an ISO 3166-1 alpha-2 code; size = a standard width (40) or a 4:3 fixed size ("96x72"), svg has no size.
     */
    function getFlagUrl(string $code = 'gb', string $format = 'png', int|string $size = '80'): string
    {
        $code = strtolower(trim($code));
        if ($code === 'uk') {
            $code = 'gb';
        }

        $format = strtolower($format);
        if (! in_array($format, ['png', 'webp', 'svg'], true)) {
            $format = 'png';
        }

        if ($format === 'svg') {
            return sprintf('https://flagcdn.com/%s.svg', $code);
        }

        $allowedWidths = [20, 40, 80, 160, 320, 640, 1280, 2560];
        $allowedFixed = [
            '16x12', '20x15', '24x18', '28x21', '32x24', '36x27', '40x30', '48x36', '56x42', '60x45', '64x48', '72x54',
            '80x60', '84x63', '96x72', '108x81', '120x90', '128x96', '144x108', '160x120', '192x144', '224x168', '256x192',
        ];

        $size = strtolower((string) $size);
        if (str_contains($size, 'x')) {
            if (! in_array($size, $allowedFixed, true)) {
                $size = '80x60';
            }

            return sprintf('https://flagcdn.com/%s/%s.%s', $size, $code, $format);
        }

        if (! in_array((int) $size, $allowedWidths, true)) {
            $size = '40';
        }

        return sprintf('https://flagcdn.com/w%s/%s.%s', $size, $code, $format);
    }
}

if (! function_exists('getFileSize')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Size of a file under public/ in KB (default) or MB; 0 when it does not exist.
     */
    function getFileSize(string $filePath, string $sizeIn = 'KB'): float|int
    {
        $filePath = public_path($filePath);

        if (! file_exists($filePath)) {
            return 0;
        }

        $fileSize = filesize($filePath);

        return match ($sizeIn) {
            'MB' => round($fileSize / (1024 * 1024), 2),
            default => round($fileSize / 1024, 2),
        };
    }
}

if (! function_exists('geoIpDetails')) {
    /**
     * @author Rajeev Gupta
     *
     * @purpose To get Ip Details
     */
    function geoIpDetails(string $ip): ?object
    {
        // Only a real IP goes into the URL; ip-api.com serves HTTPS on paid keys only, so it stays http.
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new ApiException('Enter Valid IP Address!', 422);
        }

        // Every free field; the default answer leaves out continent, district, currency, AS name, hostname and the mobile / proxy / hosting flags.
        $fields = implode(',', [
            'status', 'message', 'continent', 'country', 'countryCode', 'regionName', 'city', 'district', 'zip', 'lat', 'lon',
            'timezone', 'offset', 'currency', 'isp', 'org', 'as', 'asname', 'reverse', 'mobile', 'proxy', 'hosting', 'query',
        ]);

        // 3-second cap: file_get_contents had none, so a slow lookup held the request for up to 60 s.
        $lookUp = static fn () => json_decode(Http::timeout(3)->get("http://ip-api.com/json/{$ip}", ['fields' => $fields])->body(), false);
        $response = rescue($lookUp, null, false);

        if (! $response || $response->status == 'fail') {
            throw new ApiException('Could not look up this IP address. Try again later.', 422);
        }

        return $response;
    }
}

if (! function_exists('replaceSpecialCharacter')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Replace accented letters and HTML entities with plain ASCII.
     */
    function replaceSpecialCharacter(string $string = ''): string
    {
        // One pass; strtr() always matches the longest key, so an entity is replaced before its '&'.
        return strtr(trim($string), [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'Ae', 'Å' => 'Aa', 'Æ' => 'Ae', 'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I', 'Ð' => 'D', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'Oe', 'Ø' => 'Oe',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'Ue', 'Ý' => 'Y', 'Þ' => 'Th', 'ß' => 'ss',
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'ae', 'å' => 'aa', 'æ' => 'ae', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ð' => 'd', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'oe', 'ø' => 'oe',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'ue', 'ý' => 'y', 'ÿ' => 'y', 'þ' => 'th',
            'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z', 'Œ' => 'Oe',
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ś' => 's', 'ź' => 'z', 'ż' => 'z', 'œ' => 'oe', 'ſ' => 's',
            '×' => 'x', 'º' => ' ', '°' => 'o', 'ª' => '', '(' => '', ')' => '', '`' => '', '&' => 'and',
            '&#260;' => 'A', '&#262;' => 'C', '&#280;' => 'E', '&#321;' => 'L', '&#323;' => 'N', '&#346;' => 'S', '&#377;' => 'Z',
            '&#261;' => 'a', '&#263;' => 'c', '&#281;' => 'e', '&#322;' => 'l', '&#324;' => 'n', '&#347;' => 's', '&#378;' => 'z', '&#380;' => 'z', '&amp;#378;' => 'z',
            '&Aacute;' => 'A', '&agrave;' => 'a', '&aacute;' => 'a', '&auml;' => 'ae', '&aring;' => 'aa', '&aelig;' => 'ae', '&egrave;' => 'e', '&eacute;' => 'e',
            '&ouml;' => 'oe', '&uuml;' => 'ue', '&szlig;' => 'ss', '&ordm;' => 'o ', '&deg;' => 'o', '&quot;' => '', '&#x28;' => '', '&#x29;' => '',
        ]);
    }
}

if (! function_exists('deleteInBatches')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose Delete matching rows in batches, one DELETE … LIMIT per batch, so a big purge never locks the table or selects ids first.
     */
    function deleteInBatches(Builder $query, int $batchSize = 1000): int
    {
        // PostgreSQL / SQLite have no DELETE … LIMIT: each batch targets its rows by the physical row id instead.
        $rowKey = match ($query->getConnection()->getDriverName()) {
            'pgsql' => 'ctid',
            'sqlite' => 'rowid',
            default => null,
        };
        $total = 0;

        do {
            $deleted = $rowKey === null
                ? (clone $query)->limit($batchSize)->delete()
                : $query->getModel()->newQuery()->whereIn($rowKey, (clone $query)->select($rowKey)->limit($batchSize)->toBase())->delete();
            $total += $deleted;
        } while ($deleted === $batchSize);

        return $total;
    }
}

if (! function_exists('waitText')) {
    /**
     * @author  Rajeev Gupta
     *
     * @purpose A Retry-After as the user reads it: 25 → "25 seconds", 60 → "1 minute", 300 → "5 minutes".
     */
    function waitText(int $seconds): string
    {
        $seconds = max(1, $seconds);
        [$count, $unit] = $seconds < 60 ? [$seconds, 'second'] : [(int) ceil($seconds / 60), 'minute'];

        return $count.' '.$unit.($count === 1 ? '' : 's');
    }
}
