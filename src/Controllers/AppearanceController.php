<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Settings;

/**
 * المظهر: وضع فاتح/غامق لكل مستخدم، ولون العيادة وشعارها من إعدادات المالك فقط.
 *
 * - الوضع (theme) صف على users، لكل مستخدم لوحده، بيتغيّر من قائمة المستخدم في الشريط.
 * - اللون (accent) والشعار (logo) إعدادات عيادة: settings.manage، وده المالك بس. المدير مش شايفهم أصلًا
 *   لأن الرابط نفسه محمي بـ perm('settings.manage') زي صفحة الإعدادات.
 *
 * الصورة بتتحقق بالنوع الحقيقي (getimagesize) مش بالامتداد، وبالحجم، وبتتخزن بره public في storage/branding،
 * وبتتقدّم من مسار /logo بيرجّع Content-Type مضبوط — يعني مفيش ملفات مرفوعة بتتنفّذ من جوه المجلد العام.
 */
final class AppearanceController
{
    public const THEMES = ['light' => 'فاتح', 'dark' => 'غامق', 'system' => 'تلقائي'];

    /** اللون المختار => اسمه على الشاشة. نفس الأسماء في app.css تحت html[data-accent="..."] */
    public const PALETTES = [
        'teal' => 'أخضر مزرق',
        'blue' => 'أزرق',
        'violet' => 'بنفسجي',
        'amber' => 'عسلي',
        'rose' => 'وردي',
        'slate' => 'رمادي',
    ];

    private const MAX_LOGO_BYTES = 1048576;   // 1MB
    private const MAX_LOGO_SIDE = 2400;       // px
    private const ALLOWED = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];

    public function __construct(private Db $db, private Audit $audit, private Settings $settings)
    {
    }

    /** POST /theme — the user's own light/dark choice. */
    public function saveTheme(Request $req): Response
    {
        $theme = (string)($this->in($req)['theme'] ?? '');
        $back = $this->back($req);
        if (!isset(self::THEMES[$theme])) {
            Context::$session?->flash('notice', 'المظهر المطلوب غير معروف، فمفيش حاجة اتغيرت.');
            return Response::redirect($req->url($back));
        }
        $cid = (int)Context::$user['clinic_id'];
        $uid = (int)Context::$user['id'];
        $this->db->update('users', ['theme' => $theme, 'updated_at' => \Clinic\Core\Clock::ts()], ['clinic_id' => $cid, 'id' => $uid]);
        $this->audit->log($cid, $uid, 'user.theme_changed', 'user', $uid, ['theme' => $theme], $req->ip());
        Context::$session?->flash('notice', 'اتحفظ المظهر: ' . self::THEMES[$theme] . '.');
        return Response::redirect($req->url($back));
    }

    /** POST /settings/accent — clinic-wide colour, main administrator only. */
    public function saveAccent(Request $req): Response
    {
        $accent = (string)($this->in($req)['accent'] ?? '');
        if (!isset(self::PALETTES[$accent])) {
            Context::$session?->flash('notice', 'اللون المطلوب مش من القائمة.');
            return Response::redirect($req->url('/settings'));
        }
        $cid = (int)Context::$user['clinic_id'];
        $this->settings->set($cid, 'accent', $accent, (int)Context::$user['id']);
        $this->audit->log($cid, (int)Context::$user['id'], 'settings.accent_changed', 'settings', 0, ['accent' => $accent], $req->ip());
        Context::$session?->flash('notice', 'لون العيادة بقى: ' . self::PALETTES[$accent] . '.');
        return Response::redirect($req->url('/settings'));
    }

    /** POST /settings/logo — multipart upload, or remove when the button says so. */
    public function saveLogo(Request $req): Response
    {
        $cid = (int)Context::$user['clinic_id'];
        $uid = (int)Context::$user['id'];
        if ((string)($this->in($req)['logo_action'] ?? '') === 'remove') {
            $this->dropLogo($cid);
            $this->audit->log($cid, $uid, 'settings.logo_removed', 'settings', 0, [], $req->ip());
            Context::$session?->flash('notice', 'اتشال الشعار، واسم العيادة رجع مكانه.');
            return Response::redirect($req->url('/settings'));
        }
        $file = $_FILES['logo'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            Context::$session?->flash('notice', 'مفيش صورة اتاختارت.');
            return Response::redirect($req->url('/settings'));
        }
        $err = (int)$file['error'];
        if ($err !== UPLOAD_ERR_OK) {
            $msg = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
                ? 'الصورة أكبر من الحد المسموح (1 ميجابايت).'
                : 'الرفع فشل. جرّب صورة تانية.';
            Context::$session?->flash('notice', $msg);
            return Response::redirect($req->url('/settings'));
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        // is_uploaded_file is the real gate. The one exception is the test runner, which cannot produce a real
        // upload: it sets CLINIC_TEST_UPLOAD=1 in its own process only. On a server the variable is never set,
        // so this is exactly is_uploaded_file().
        $isUpload = is_uploaded_file($tmp)
            || (getenv('CLINIC_TEST_UPLOAD') === '1' && $tmp !== '' && is_file($tmp));
        if ($tmp === '' || !$isUpload) {
            Context::$session?->flash('notice', 'الملف مش مرفوع بشكل صحيح.');
            return Response::redirect($req->url('/settings'));
        }
        if ((int)$file['size'] > self::MAX_LOGO_BYTES) {
            Context::$session?->flash('notice', 'الصورة أكبر من 1 ميجابايت. صغّرها وجرّب تاني.');
            return Response::redirect($req->url('/settings'));
        }
        $info = @getimagesize($tmp);
        if (!is_array($info)) {
            Context::$session?->flash('notice', 'الملف مش صورة مقروءة.');
            return Response::redirect($req->url('/settings'));
        }
        $type = (int)($info[2] ?? 0);
        if (!isset(self::ALLOWED[$type])) {
            Context::$session?->flash('notice', 'النوع مسموح PNG أو JPG أو WebP بس.');
            return Response::redirect($req->url('/settings'));
        }
        if ((int)$info[0] > self::MAX_LOGO_SIDE || (int)$info[1] > self::MAX_LOGO_SIDE) {
            Context::$session?->flash('notice', 'أقصى عرض وارتفاع ' . self::MAX_LOGO_SIDE . ' بكسل.');
            return Response::redirect($req->url('/settings'));
        }
        $ext = self::ALLOWED[$type];
        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            Context::$session?->flash('notice', 'مجلد الشعارات مش موجود ومش اتعمل. راجع صلاحيات storage.');
            return Response::redirect($req->url('/settings'));
        }
        $name = 'logo-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dir . '/' . $name) : @rename($tmp, $dir . '/' . $name);
        if (!$moved) {
            Context::$session?->flash('notice', 'تعذر حفظ الصورة على السيرفر.');
            return Response::redirect($req->url('/settings'));
        }
        $this->dropLogo($cid, false);
        $this->settings->set($cid, 'logo_file', $name, $uid);
        $this->settings->set($cid, 'logo_mime', $this->mime($type), $uid);
        $this->audit->log($cid, $uid, 'settings.logo_changed', 'settings', 0, ['file' => $name, 'type' => $ext, 'bytes' => (int)$file['size']], $req->ip());
        Context::$session?->flash('notice', 'اتحفظ الشعار.');
        return Response::redirect($req->url('/settings'));
    }

    /** GET /logo — the stored image, served with the type we detected at upload. */
    public function logo(Request $req): Response
    {
        $cid = (int)Context::$user['clinic_id'];
        $file = (string)$this->settings->get($cid, 'logo_file', '');
        if (preg_match('/^logo-[a-f0-9]{16}\.(png|jpg|webp)$/', $file) !== 1) {
            return new Response(404, '');
        }
        $path = $this->dir() . '/' . $file;
        if (!is_file($path)) {
            return new Response(404, '');
        }
        $mime = (string)$this->settings->get($cid, 'logo_mime', 'image/png');
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $mime = 'image/png';
        }
        $r = new Response(200, (string)file_get_contents($path));
        $r->headers['Content-Type'] = $mime;
        $r->headers['Content-Length'] = (string)filesize($path);
        // the file name changes on every upload, so a long cache is safe
        $r->headers['Cache-Control'] = 'private, max-age=86400';
        return $r;
    }

    private function dropLogo(int $cid, bool $unsetSetting = true): void
    {
        $file = (string)$this->settings->get($cid, 'logo_file', '');
        if (preg_match('/^logo-[a-f0-9]{16}\.(png|jpg|webp)$/', $file) === 1) {
            $path = $this->dir() . '/' . $file;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        if ($unsetSetting) {
            $this->settings->set($cid, 'logo_file', null, (int)Context::$user['id']);
            $this->settings->set($cid, 'logo_mime', null, (int)Context::$user['id']);
        }
    }

    private function dir(): string
    {
        return dirname(__DIR__, 2) . '/storage/branding';
    }

    private function mime(int $type): string
    {
        return match ($type) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_WEBP => 'image/webp',
            default => 'image/png',
        };
    }

    /**
     * The parsed body. Routes with ->validate() get it as attrs['input']; these three are plain posts with no
     * rules, so the raw body is the source. Both are the same array for a normal form.
     * @return array<string,mixed>
     */
    private function in(Request $req): array
    {
        $in = $req->attrs['input'] ?? [];
        return $in === [] ? $req->post : $in;
    }

    /** Only a local app path may be returned to, so the form cannot bounce anyone off-site. */
    private function back(Request $req): string
    {
        $back = (string)($this->in($req)['back'] ?? '/');
        if (str_starts_with($back, '//') || preg_match('~^/[A-Za-z0-9\-_/?=&%.]*$~', $back) !== 1) {
            return '/';
        }
        return $back;
    }
}
