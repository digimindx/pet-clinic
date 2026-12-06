<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Config;
use Clinic\Core\Context;
use Clinic\Core\Crypto;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;

/**
 * مرفقات الفحص: أشعة وصور ومستندات (JPG/PNG/PDF، 10 ميجا كحد أقصى).
 *
 * الملف بيتخزن مشفّر AES-256-GCM في storage/attachments — بره الـ web root، ومش بيتقدم كملف ثابت.
 * التحميل بيمر من هنا، وبصلاحية قراءة الفحص نفسه: صاحبه أو الأدمن بس.
 */
final class VisitFilesController
{
    private const MAX_BYTES = 10485760;
    /** الأنواع المسموحة: الامتداد اللي بيتحفظ بيه مش بيتاخد من اسم الملف، بيتحدد من محتواه. */
    private const MIME_EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
    private const KINDS = ['xray', 'photo', 'doc'];

    public function __construct(
        private Db $db,
        private Audit $audit,
        private Crypto $crypto,
        private Config $config,
    ) {
    }

    /** POST /visits/{id}/attachments — رفع مرفق على فحص مفتوح. */
    public function upload(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->visit($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            return $this->back($req, (int)$visit['id'], 'الفحص مقفول، مفيش مرفقات جديدة.');
        }
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->back($req, (int)$visit['id'], 'اختار ملف الأول (JPG أو PNG أو PDF، 10 ميجا كحد أقصى).');
        }
        $size = (int)($file['size'] ?? 0);
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($size < 1 || $size > self::MAX_BYTES || $tmp === '' || !is_uploaded_file($tmp)) {
            return $this->back($req, (int)$visit['id'], 'الملف فاضي أو أكبر من 10 ميجا.');
        }
        $mime = $this->mimeOf($tmp);
        if ($mime === null) {
            return $this->back($req, (int)$visit['id'], 'نوع الملف مش مسموح. المسموح: JPG، PNG، PDF.');
        }
        $bytes = @file_get_contents($tmp);
        if ($bytes === false || $bytes === '') {
            return $this->back($req, (int)$visit['id'], 'مش قادر أقرا الملف.');
        }
        $kind = (string)($req->post['kind'] ?? 'photo');
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'photo';
        }
        $key = 'attachments/' . $cid . '/' . gmdate('Ym') . '/' . bin2hex(random_bytes(16)) . '.enc';
        $path = $this->config->path('storage/' . $key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new HttpException(500, 'مش قادر أعمل مجلد المرفقات.');
        }
        $sealed = $this->crypto->sealBytes($bytes);
        if (@file_put_contents($path, $sealed, LOCK_EX) === false) {
            throw new HttpException(500, 'مش قادر أكتب الملف.');
        }
        @chmod($path, 0600);

        $name = str_cut(basename((string)($file['name'] ?? 'file')), 255);
        $name = (string)preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '_', $name);
        $note = str_cut(trim((string)($req->post['note'] ?? '')), 255);
        $id = (int)$this->db->insert('visit_attachments', [
            'clinic_id' => $cid,
            'visit_id' => (int)$visit['id'],
            'kind' => $kind,
            'filename' => $name === '' ? ('attachment.' . self::MIME_EXT[$mime]) : $name,
            'mime' => $mime,
            'byte_size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'storage_key' => $key,
            'note' => $note === '' ? null : $note,
            'created_by' => $this->uid(),
        ]);
        $this->audit->log($cid, $this->uid(), 'visit.attachment.added', 'visit', (int)$visit['id'], [
            'attachment_id' => $id, 'mime' => $mime, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        ], $req->ip());
        Context::$session?->flash('notice', 'المرفق اتضاف للفحص.');
        return Response::redirect($req->url($this->backPath($req, (int)$visit['id'])));
    }

    /** GET /visits/{id}/attachments/{aid} — الملف نفسه، بصلاحية قراءة الفحص. */
    public function download(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->visit($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        $mine = (int)($visit['vet_user_id'] ?? 0) === $this->uid();
        if (!can('visit.read_clinical') || (!can('visit.read_all') && !$mine)) {
            throw new HttpException(404);
        }
        $row = $this->attachment($cid, (int)$visit['id'], (int)($req->attrs['route']->params['aid'] ?? 0));
        if ($row === null) {
            throw new HttpException(404);
        }
        $path = $this->config->path('storage/' . (string)$row['storage_key']);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new HttpException(404);
        }
        $bytes = $this->crypto->unsealBytes($raw);
        if ($bytes === null) {
            throw new HttpException(500, 'الملف مشفّر بمفتاح تاني، مش قادر أقراه.');
        }
        $mime = (string)$row['mime'];
        $res = new Response(200, $bytes);
        $res->headers['Content-Type'] = $mime . '; charset=binary';
        $res->headers['Content-Disposition'] = 'inline; filename="' . $this->asciiName((string)$row['filename']) . '"; '
            . "filename*=UTF-8''" . rawurlencode((string)$row['filename']);
        $res->headers['Cache-Control'] = 'private, no-store';
        $res->headers['X-Content-Type-Options'] = 'nosniff';
        return $res;
    }

    /** POST /visits/{id}/attachments/{aid}/delete — حذف مرفق من فحص لسه مفتوح. */
    public function remove(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->visit($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            return $this->back($req, (int)$visit['id'], 'الفحص مقفول، المرفقات بتتقرا بس.');
        }
        $row = $this->attachment($cid, (int)$visit['id'], (int)($req->attrs['route']->params['aid'] ?? 0));
        if ($row === null) {
            throw new HttpException(404);
        }
        $this->db->run('DELETE FROM visit_attachments WHERE clinic_id = ? AND id = ?', [$cid, (int)$row['id']]);
        @unlink($this->config->path('storage/' . (string)$row['storage_key']));
        $this->audit->log($cid, $this->uid(), 'visit.attachment.removed', 'visit', (int)$visit['id'], [
            'attachment_id' => (int)$row['id'], 'filename' => (string)$row['filename'],
        ], $req->ip());
        Context::$session?->flash('notice', 'المرفق اتشال من الفحص.');
        return Response::redirect($req->url($this->backPath($req, (int)$visit['id'])));
    }

    // ---------------------------------------------------------------- helpers

    private function visit(int $cid, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = $this->db->all(
            'SELECT id, patient_id, vet_user_id, status FROM visits WHERE clinic_id = ? AND id = ?',
            [$cid, $id]
        );
        return $rows[0] ?? null;
    }

    private function attachment(int $cid, int $visitId, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = $this->db->all(
            'SELECT id, filename, mime, storage_key FROM visit_attachments WHERE clinic_id = ? AND visit_id = ? AND id = ?',
            [$cid, $visitId, $id]
        );
        return $rows[0] ?? null;
    }

    /** النوع من محتوى الملف، مش من اسمه. */
    private function mimeOf(string $tmp): ?string
    {
        $mime = null;
        if (class_exists('finfo')) {
            $fi = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $fi->file($tmp);
            $mime = is_string($detected) ? strtolower($detected) : null;
        }
        if ($mime === null || !isset(self::MIME_EXT[$mime])) {
            $info = @getimagesize($tmp);
            $guess = is_array($info) ? strtolower((string)($info['mime'] ?? '')) : '';
            if (isset(self::MIME_EXT[$guess])) {
                $mime = $guess;
            } elseif ($mime === null || $mime === '') {
                $head = (string)@file_get_contents($tmp, false, null, 0, 5);
                $mime = $head === '%PDF-' ? 'application/pdf' : null;
            }
        }
        return $mime !== null && isset(self::MIME_EXT[$mime]) ? $mime : null;
    }

    /** الرجوع لمكان الرفع: خطوة المرفقات في الـ wizard، أو صفحة الفحص. */
    private function backPath(Request $req, int $visitId): string
    {
        return (string)($req->post['return'] ?? '') === 'wizard'
            ? '/visits/' . $visitId . '/wizard/6'
            : '/visits/' . $visitId . '#attachments';
    }

    private function asciiName(string $name): string
    {
        $ascii = (string)preg_replace('/[^\x20-\x7E]+/', '_', $name);
        return str_replace(['"', '\\'], '_', $ascii) === '' ? 'attachment' : str_replace(['"', '\\'], '_', $ascii);
    }

    private function mayTouch(array $visit): bool
    {
        return can('visit.read_all') || (int)($visit['vet_user_id'] ?? 0) === $this->uid();
    }

    private function back(Request $req, int $visitId, string $message): Response
    {
        Context::$session?->flash('notice', $message);
        return Response::redirect($req->url('/visits/' . $visitId));
    }

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }
}
