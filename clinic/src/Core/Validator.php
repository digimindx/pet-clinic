<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Rule-based input check. Only fields named in $rules are returned; everything else in the request is dropped.
 * Rules: required, string, int, email, min:N, max:N (characters, UTF-8 aware), in:a,b, same:field, regex:/../, raw
 * ("raw" = do not trim, used for passwords).
 */
final class Validator
{
    /** @var array<string,string> */
    private array $errors = [];
    /** @var array<string,mixed> */
    private array $clean = [];

    /** @param array<string,mixed> $input @param array<string,list<string>> $rules */
    public function __construct(array $input, array $rules)
    {
        foreach ($rules as $field => $fieldRules) {
            $this->checkField($field, $input[$field] ?? null, $fieldRules, $input);
        }
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /** @return array<string,string> first error per field, Arabic */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string,mixed> */
    public function clean(): array
    {
        return $this->clean;
    }

    private function checkField(string $f, mixed $v, array $rules, array $all): void
    {
        $raw = in_array('raw', $rules, true);
        if (is_array($v)) {
            $this->errors[$f] = 'قيمة غير صالحة.';
            return;
        }
        if ($v !== null && !is_string($v) && !is_int($v)) {
            $this->errors[$f] = 'قيمة غير صالحة.';
            return;
        }
        $s = $v === null ? '' : (string)$v;
        if (!preg_match('//u', $s) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s)) {
            $this->errors[$f] = 'النص يحتوي على رموز غير مسموحة.';
            return;
        }
        if (!$raw) {
            $s = trim($s);
        }
        $required = in_array('required', $rules, true);
        if ($s === '') {
            if ($required) {
                $this->errors[$f] = 'هذا الحقل مطلوب.';
            } else {
                $this->clean[$f] = null;
            }
            return;
        }
        foreach ($rules as $rule) {
            [$name, $arg] = array_pad(explode(':', (string)$rule, 2), 2, '');
            $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen(utf8_decode($s));
            $err = match ($name) {
                'int' => preg_match('/^-?[0-9]{1,18}$/', $s) ? null : 'يجب أن يكون رقمًا صحيحًا.',
                'email' => filter_var($s, FILTER_VALIDATE_EMAIL) ? null : 'بريد إلكتروني غير صالح.',
                'min' => $len >= (int)$arg ? null : 'الحد الأدنى ' . (int)$arg . ' حرفًا.',
                'max' => $len <= (int)$arg ? null : 'الحد الأقصى ' . (int)$arg . ' حرفًا.',
                'in' => in_array($s, explode(',', $arg), true) ? null : 'قيمة غير مسموحة.',
                'same' => hash_equals((string)($all[$arg] ?? ''), $s) ? null : 'القيمتان غير متطابقتين.',
                'regex' => preg_match($arg, $s) === 1 ? null : 'الصيغة غير صحيحة.',
                default => null, // required, string, raw
            };
            if ($err !== null) {
                $this->errors[$f] = $err;
                return;
            }
        }
        $this->clean[$f] = in_array('int', $rules, true) ? (int)$s : $s;
    }
}
