<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Plain-PHP templates in app/Views. Escape everything with e().
 * Templates can push into named stacks (e.g. 'scripts') via View::push()/View::endPush().
 */
final class View
{
    private static array $stacks = [];
    private static array $pushing = [];
    private static array $shared = [];

    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
    }

    public static function render(string $template, array $data = [], ?string $layout = null): string
    {
        $content = self::partial($template, $data);
        if ($layout) {
            $content = self::partial($layout, array_merge($data, ['content' => $content]));
        }
        return $content;
    }

    public static function partial(string $template, array $data = []): string
    {
        $file = BASE_PATH . '/app/Views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("View [$template] not found.");
        }
        $data = array_merge(self::$shared, $data);
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__data): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })($file, $data);
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
        return (string) ob_get_clean();
    }

    public static function push(string $stack): void
    {
        self::$pushing[] = $stack;
        ob_start();
    }

    public static function endPush(): void
    {
        $stack = array_pop(self::$pushing);
        self::$stacks[$stack][] = ob_get_clean();
    }

    public static function stack(string $stack): string
    {
        return implode("\n", self::$stacks[$stack] ?? []);
    }

    public static function reset(): void
    {
        self::$stacks = [];
        self::$shared = [];
    }
}
