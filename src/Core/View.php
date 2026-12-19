<?php
declare(strict_types=1);

namespace App\Core;

/** Plantillas PHP con layouts. Todo dato se imprime con e() (escape HTML). */
final class View
{
    private static array $sections = [];
    private static ?string $layout = null;
    private static array $layoutData = [];

    public static function render(string $template, array $data = []): string
    {
        $file = App::get()->basePath . '/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vista no encontrada: $template");
        }
        self::$layout = null;
        $content = self::capture($file, $data);
        while (self::$layout !== null) {
            $layout = self::$layout;
            self::$layout = null;
            self::$sections['content'] = $content;
            $content = self::capture(App::get()->basePath . '/views/' . $layout . '.php', array_merge($data, self::$layoutData));
        }
        self::$sections = [];
        return $content;
    }

    private static function capture(string $__file, array $__data): string
    {
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    public static function extend(string $layout, array $data = []): void
    {
        self::$layout = $layout;
        self::$layoutData = $data;
    }

    public static function section(string $name): string
    {
        return self::$sections[$name] ?? '';
    }

    public static function partial(string $template, array $data = []): string
    {
        return self::capture(App::get()->basePath . '/views/' . $template . '.php', $data);
    }
}
