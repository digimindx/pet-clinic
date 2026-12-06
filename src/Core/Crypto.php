<?php
declare(strict_types=1);

namespace Clinic\Core;

use RuntimeException;

/**
 * النص الطبي في الداتابيز مشفّر — AES-256-GCM بمفتاح 32 بايت في storage/keys/clinical.key.
 *
 * المفتاح بره الـ web root، بيتولد مرة واحدة أول ما يحتاجه التطبيق، وبصلاحية 0600. مش بيتطبع ولا
 * بيتحط في لوج ولا في أي تقرير. الشكل اللي بيتخزن في العمود:  v1:<base64(iv|tag|ciphertext)>
 * والـ iv 12 بايت والـ tag 16، فالصف بيعرف يفك نفسه لوحده لو المفتاح اتغيّر بعدين (key_version).
 *
 * الأعمدة اسمها *_enc من أول يوم في الـ schema، والمفتاح ده هو اللي بيخليها معناها حقيقي.
 */
final class Crypto
{
    private const PREFIX = 'v1:';
    private const CIPHER = 'aes-256-gcm';
    private const IV = 12;
    private const TAG = 16;

    private function __construct(private string $key, private int $version)
    {
    }

    /** Opens (and on first use creates) the clinical key under storage/keys. */
    public static function fromStorage(string $storageDir): self
    {
        $dir = rtrim($storageDir, '/') . '/keys';
        $file = $dir . '/clinical.key';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('مش قادر أعمل مجلد مفاتيح التشفير.');
        }
        if (!is_file($file)) {
            $fh = @fopen($file, 'xb');
            if ($fh === false) {
                throw new RuntimeException('مش قادر أكتب مفتاح التشفير في storage/keys.');
            }
            fwrite($fh, base64_encode(random_bytes(32)) . "\n");
            fclose($fh);
            @chmod($file, 0600);
        }
        $raw = trim((string)@file_get_contents($file));
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('مفتاح التشفير في storage/keys/clinical.key مش 32 بايت base64.');
        }
        return new self($key, 1);
    }

    public function version(): int
    {
        return $this->version;
    }

    /** @return string|null the sealed text, or null for an empty field */
    public function seal(?string $plain): ?string
    {
        $plain = $plain ?? '';
        if (trim($plain) === '') {
            return null;
        }
        $iv = random_bytes(self::IV);
        $tag = '';
        $ct = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG);
        if ($ct === false) {
            throw new RuntimeException('تشفير النص الطبي فشل.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /**
     * Reads a stored value. A row written before the key existed (a manual seed, or a column filled by hand)
     * comes back as it is instead of being lost; a row sealed with another key comes back empty, never half.
     */
    public function unseal(?string $sealed): string
    {
        $sealed = $sealed ?? '';
        if ($sealed === '') {
            return '';
        }
        if (!str_starts_with($sealed, self::PREFIX)) {
            return $sealed;
        }
        $bin = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($bin === false || strlen($bin) <= self::IV + self::TAG) {
            return '';
        }
        $iv = substr($bin, 0, self::IV);
        $tag = substr($bin, self::IV, self::TAG);
        $ct = substr($bin, self::IV + self::TAG);
        $plain = openssl_decrypt($ct, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    /**
     * Seals raw bytes — a file (أشعة/صورة/مستند) before it is written to storage/attachments.
     * Same key, same format, binary safe; the returned string is what goes on disk.
     */
    public function sealBytes(string $bytes): string
    {
        $iv = random_bytes(self::IV);
        $tag = '';
        $ct = openssl_encrypt($bytes, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG);
        if ($ct === false) {
            throw new RuntimeException('تشفير الملف فشل.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /** Reads a sealed file back. Null means the bytes are not readable with this key — never half a file. */
    public function unsealBytes(string $sealed): ?string
    {
        if (!str_starts_with($sealed, self::PREFIX)) {
            return null;
        }
        $bin = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($bin === false || strlen($bin) <= self::IV + self::TAG) {
            return null;
        }
        $iv = substr($bin, 0, self::IV);
        $tag = substr($bin, self::IV, self::TAG);
        $ct = substr($bin, self::IV + self::TAG);
        $plain = openssl_decrypt($ct, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }
}
