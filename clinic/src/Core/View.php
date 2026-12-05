<?php
declare(strict_types=1);

namespace Clinic\Core;

use RuntimeException;

/**
 * Plain PHP templates from templates/. A template is a .php file that prints with <?= e($x) ?>.
 * render('login', [...]) renders templates/login.php, then wraps it in templates/layouts/<layout>.php
 * ($content is the inner HTML). Template names are whitelisted, so a name can never point outside templates/.
 */
final class View
{
    public function __construct(private string $dir)
    {
    }

    /** @param array<string,mixed> $vars */
    public function render(string $name, array $vars = [], string $layout = 'app'): string
    {
        $inner = $this->capture($name, $vars);
        if ($layout === '') {
            return $inner;
        }
        return $this->capture('layouts/' . $layout, $vars + ['content' => new Html($inner)]);
    }

    /** @param array<string,mixed> $vars */
    private function capture(string $name, array $vars): string
    {
        if (!preg_match('~^[a-z0-9_]+(/[a-z0-9_]+)*$~', $name)) {
            throw new RuntimeException('Bad template name');
        }
        $file = $this->dir . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('Template not found: ' . $name);
        }
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars);
            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }
}
