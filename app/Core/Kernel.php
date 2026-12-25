<?php
declare(strict_types=1);

namespace App\Core;

use App\Middleware\Middleware;

/** HTTP kernel: routing, middleware pipeline, controller dispatch and error rendering. */
final class Kernel
{
    public Router $router;

    public function __construct()
    {
        $this->router = new Router();
        $GLOBALS['router'] = $this->router;
        $router = $this->router;
        require BASE_PATH . '/routes/web.php';
        require BASE_PATH . '/routes/api.php';
    }

    public function handle(Request $request): Response
    {
        $GLOBALS['request'] = $request;
        try {
            if (!Config::get('app.installed') && Env::get('APP_URL') === null) {
                // No .env yet: build links, form actions and redirects from the current request, not "http://localhost".
                Config::set('app.url', \App\Controllers\InstallController::detectBaseUrl($request));
            }
            Session::start($request);
            Session::ageFlash();
            if (!Config::get('app.installed') && !str_starts_with($request->path, '/install')) {
                return Response::redirect('/install');
            }
            $matched = $this->router->match($request);
            if (!$matched) {
                throw new HttpException(404, 'Page not found.');
            }
            [$route, $params] = $matched;
            $request->attributes['route'] = $route;
            $pipeline = array_reduce(
                array_reverse($route['middleware']),
                fn (\Closure $next, string $mw) => fn (Request $r) => Middleware::run($mw, $r, $next),
                fn (Request $r) => $this->dispatch($route['handler'], $r, $params)
            );
            $response = $pipeline($request);
        } catch (ValidationException $e) {
            $response = $this->validationResponse($request, $e);
        } catch (HttpException $e) {
            $response = $this->errorResponse($request, $e->status, $e->getMessage());
            foreach ($e->headers as $k => $v) {
                $response->withHeader($k, $v);
            }
        } catch (\Throwable $e) {
            Logger::exception($e);
            $msg = Config::get('app.debug') ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() : 'Something went wrong. The error has been logged.';
            $response = $this->errorResponse($request, 500, $msg);
        }
        return $this->secureHeaders($response, $request);
    }

    private function dispatch(array|\Closure $handler, Request $request, array $params): Response
    {
        if ($handler instanceof \Closure) {
            $result = $handler($request, ...array_values($params));
        } else {
            [$class, $method] = $handler;
            $controller = new $class();
            $args = array_map(fn ($v) => ctype_digit((string) $v) ? (int) $v : $v, array_values($params));
            $result = $controller->$method($request, ...$args);
        }
        if ($result instanceof Response) {
            return $result;
        }
        if (is_array($result)) {
            return Response::json($result);
        }
        return Response::html((string) $result);
    }

    private function validationResponse(Request $request, ValidationException $e): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['message' => 'Validation failed.', 'errors' => $e->errors], 422);
        }
        $old = $e->old;
        unset($old['_token'], $old['password'], $old['password_confirmation']);
        Session::flash('_errors', $e->errors);
        Session::flash('_old', $old);
        $errs = $e->errors;
        flash('error', reset($errs) ?: 'Please correct the highlighted fields.');
        $back = $request->header('Referer');
        return $back && is_own_url($back) ? new Response('', 302, ['Location' => $back]) : Response::redirect($request->path);
    }

    private function errorResponse(Request $request, int $status, string $message): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['message' => $message], $status);
        }
        if ($status === 401) {
            return Response::redirect(str_starts_with($request->path, '/admin') ? '/admin/login' : '/login');
        }
        if ($status === 419) {
            flash('error', 'Your session expired. Please try again.');
            $back = $request->header('Referer');
            return $back && is_own_url($back) ? new Response('', 302, ['Location' => $back]) : Response::redirect('/login');
        }
        try {
            $html = View::render('errors/error', ['status' => $status, 'message' => $message, 'title' => (string) $status]);
        } catch (\Throwable) {
            $html = '<h1>' . $status . '</h1><p>' . e($message) . '</p>';
        }
        return Response::html($html, $status);
    }

    private function secureHeaders(Response $response, Request $request): Response
    {
        $response->headers += [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        if ($request->isSecure()) {
            $response->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        // HTML pages get the app-wide CSP unless the controller already set a stricter one (media, previews).
        $hasCsp = false;
        foreach (array_keys($response->headers) as $h) {
            $hasCsp = $hasCsp || strcasecmp((string) $h, 'Content-Security-Policy') === 0;
        }
        if (!$hasCsp && str_contains(strtolower((string) ($response->headers['Content-Type'] ?? '')), 'text/html')) {
            $response->headers['Content-Security-Policy'] = self::CSP;
        }
        return $response;
    }

    /**
     * Content-Security-Policy for HTML responses. Works with the app as built: inline <script> blocks and
     * style attributes ('unsafe-inline'), Chart.js / Lucide served locally, Google Fonts, data:/blob: images
     * (signature pads, generated favicons), Razorpay Checkout on public invoice pages and the Stripe Checkout
     * redirect after a form post. It still blocks plugins, foreign <base>, framing by other sites, posting
     * forms to other origins and loading scripts from any other host.
     */
    public const CSP = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://checkout.razorpay.com; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        . "font-src 'self' https://fonts.gstatic.com data:; "
        . "img-src 'self' data: blob: https:; "
        . "connect-src 'self' https://api.razorpay.com https://lumberjack.razorpay.com; "
        . "frame-src 'self' https://api.razorpay.com https://checkout.razorpay.com; "
        . "frame-ancestors 'self'; base-uri 'self'; object-src 'none'; "
        . "form-action 'self' https://checkout.stripe.com https://api.razorpay.com";
}
