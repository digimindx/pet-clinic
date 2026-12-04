<?php
declare(strict_types=1);

namespace Clinic\Core;

use ErrorException;
use Throwable;

/**
 * Turns exceptions into a friendly Arabic page and writes the details to the log with a short reference ID.
 * Users see the reference, never a stack trace, SQL or a file path (unless config debug=true).
 */
final class ErrorHandler
{
    private const TITLES = [
        400 => ['طلب غير صالح', 'الطلب غير مفهوم. ارجع إلى الصفحة الرئيسية وحاول مرة أخرى.'],
        403 => ['غير مسموح', 'ليست لديك صلاحية لهذه الصفحة. إذا احتجتها تواصل مع مدير النظام.'],
        404 => ['الصفحة غير موجودة', 'الرابط غير صحيح أو تم نقل الصفحة.'],
        405 => ['الطريقة غير مسموحة', 'هذه الصفحة لا تقبل هذا الطلب.'],
        419 => ['انتهت صلاحية الصفحة', 'الصفحة قديمة أو الطلب جاء من مصدر غير موثوق. ارجع وحدّث الصفحة وحاول مرة أخرى.'],
        429 => ['طلبات كتير', 'انتظر قليلًا ثم حاول مرة أخرى.'],
        500 => ['حصل خطأ غير متوقع', 'تم تسجيل الخطأ. إذا تكرر أرسل رقم المرجع لمسؤول النظام.'],
        503 => ['النظام غير جاهز', 'التثبيت لم يكتمل بعد. افتح install.php أولًا.'],
    ];

    public function __construct(private View $view, private Logger $log, private Config $config)
    {
    }

    /** Make PHP warnings and notices throw, so nothing fails silently. */
    public static function register(Logger $log): void
    {
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            throw new ErrorException($str, 0, $no, $file, $line);
        });
        register_shutdown_function(static function () use ($log): void {
            $e = error_get_last();
            if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $log->error('fatal: ' . $e['message'], ['at' => basename($e['file']) . ':' . $e['line']]);
            }
        });
    }

    public function handle(Throwable $e, ?Request $req = null): Response
    {
        if ($e instanceof HttpException) {
            $res = $this->page($e->status, null, null, $e->getMessage() === 'csrf' ? 419 : $e->status);
            foreach ($e->headers as $k => $v) {
                $res->header($k, $v);
            }
            if ($e->status >= 500) {
                $this->log->error($e->getMessage(), ['status' => $e->status]);
            }
            return $res;
        }
        $ref = bin2hex(random_bytes(4));
        $this->log->exception($e, $ref, ['path' => $req?->path, 'method' => $req?->method]);
        $debug = $this->config->get('debug') === true ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() : null;
        return $this->page(500, $ref, $debug);
    }

    private function page(int $status, ?string $ref, ?string $debug, ?int $copy = null): Response
    {
        [$title, $text] = self::TITLES[$copy ?? $status] ?? self::TITLES[500];
        try {
            $html = $this->view->render('errors/error', ['title' => $title, 'text' => $text, 'status' => $copy === 419 ? 403 : $status, 'ref' => $ref, 'debug' => $debug], 'plain');
        } catch (Throwable) {
            $html = '<!doctype html><meta charset="utf-8"><title>' . e($title) . '</title><p>' . e($title) . ($ref ? ' (' . e($ref) . ')' : '') . '</p>';
        }
        return Response::html($html, $status);
    }
}
