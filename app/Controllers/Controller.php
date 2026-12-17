<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;

abstract class Controller
{
    protected string $layout = 'layouts/app';

    protected function view(string $template, array $data = [], ?string $layout = null): Response
    {
        return Response::html(View::render($template, $data, $layout ?? $this->layout));
    }

    protected function validate(Request $request, array $rules, array $labels = []): array
    {
        return Validator::validate($request->all(), $rules, $labels);
    }

    protected function redirect(string $to, ?string $message = null, string $type = 'success'): Response
    {
        if ($message) {
            flash($type, $message);
        }
        return Response::redirect($to);
    }

    protected function back(Request $request, ?string $message = null, string $type = 'success', string $fallback = '/'): Response
    {
        if ($message) {
            flash($type, $message);
        }
        $ref = $request->header('Referer');
        if ($ref && is_own_url($ref)) {
            return new Response('', 302, ['Location' => $ref]);
        }
        return Response::redirect($fallback);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    /** Respond with JSON for AJAX calls or redirect back with a flash for form posts. */
    protected function done(Request $request, string $message, string $redirect, array $extra = []): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'message' => $message] + $extra);
        }
        return $this->redirect($redirect, $message);
    }
}
