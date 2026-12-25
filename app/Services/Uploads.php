<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;

/**
 * Secure file storage under storage/uploads (outside the web root).
 * Validates upload errors, size, extension whitelist and real MIME type (finfo),
 * and stores files under random names. Files are served only through permission-checked routes.
 */
final class Uploads
{
    private const MIME = [
        'pdf' => ['application/pdf'], 'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream', 'application/xml', 'text/xml'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv'],
        'txt' => ['text/plain'], 'zip' => ['application/zip', 'application/x-zip-compressed'],
        'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'ico' => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/ico'],
        // SVG is deliberately absent: it can carry script, so it is never accepted as an upload.
        // Old SVG logos stored before this rule are still served by MediaController under a sandbox CSP.
    ];

    /** Logo / favicon formats (favicons may also be .ico). */
    public const BRANDING_IMAGES = ['png', 'jpg', 'jpeg', 'webp'];

    /**
     * @param array $file   $_FILES entry
     * @param string $dir   sub directory inside storage/uploads (e.g. "org-5/attachments", "branding")
     * @param string[]|null $allowed extensions (defaults to config uploads.allowed)
     * @return array{path:string, original_name:string, mime:string, size:int, ext:string}
     */
    public static function store(array $file, string $dir, ?array $allowed = null, ?int $maxMb = null): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpException(422, match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'The upload failed. Please try again.',
            });
        }
        $maxMb ??= (int) Config::get('app.uploads.max_size_mb', 10);
        $size = (int) $file['size'];
        if ($size <= 0 || $size > $maxMb * 1048576) {
            throw new HttpException(422, "Files must be smaller than {$maxMb} MB.");
        }
        $original = basename(str_replace('\\', '/', (string) $file['name']));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $allowed ??= Config::get('app.uploads.allowed');
        $allowed = array_values(array_filter($allowed, fn ($x) => isset(self::MIME[$x])));
        if (!in_array($ext, $allowed, true)) {
            throw new HttpException(422, ($ext === 'svg' ? 'SVG images are not accepted (they can contain scripts). ' : 'File type .' . $ext . ' is not allowed. ')
                . 'Allowed: ' . implode(', ', $allowed));
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
        if (!in_array($mime, self::MIME[$ext], true)) {
            throw new HttpException(422, 'The file content does not match its extension.');
        }
        $dir = trim(preg_replace('#[^A-Za-z0-9/_-]#', '', $dir), '/');
        $abs = BASE_PATH . '/storage/uploads/' . $dir;
        if (!is_dir($abs) && !mkdir($abs, 0755, true) && !is_dir($abs)) {
            throw new \RuntimeException('Cannot create upload directory.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $target = $abs . '/' . $name;
        $moved = is_uploaded_file($file['tmp_name']) ? move_uploaded_file($file['tmp_name'], $target) : (PHP_SAPI === 'cli' && copy($file['tmp_name'], $target));
        if (!$moved) {
            throw new \RuntimeException('Failed to store the uploaded file.');
        }
        return ['path' => $dir . '/' . $name, 'original_name' => mb_substr($original, 0, 255), 'mime' => $mime, 'size' => $size, 'ext' => $ext];
    }

    public static function absolute(string $path): string
    {
        $path = str_replace(['..', '\\'], ['', '/'], $path);
        return BASE_PATH . '/storage/uploads/' . ltrim($path, '/');
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            $abs = self::absolute($path);
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
    }
}
