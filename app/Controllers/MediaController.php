<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Uploads;

/** Serves public branding assets (logos, favicons, avatars) stored outside the web root. */
final class MediaController extends Controller
{
    public function show(Request $request, string $path): Response
    {
        if (str_contains($path, '..')) {
            throw new HttpException(404);
        }
        $abs = Uploads::absolute($path);
        if (!is_file($abs)) {
            throw new HttpException(404, 'File not found.');
        }
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml'][$ext] ?? null;
        if (!$mime) {
            throw new HttpException(404);
        }
        return Response::file($abs, basename($abs), $mime, true)->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
    }
}
