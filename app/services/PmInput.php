<?php
// app/services/PmInput.php - Small request helpers for ThatRank Tasks endpoints

namespace App\Services;

class PmInput {
    public static function raw(string $key) {
        return $_POST[$key] ?? $_GET[$key] ?? null;
    }

    public static function has(string $key): bool {
        return array_key_exists($key, $_POST) || array_key_exists($key, $_GET);
    }

    public static function int(string $key, int $default = 0): int {
        $v = self::raw($key);
        return is_numeric($v) ? (int)$v : $default;
    }

    public static function str(string $key, int $max = 255, string $default = ''): string {
        $v = self::raw($key);
        if (!is_string($v)) {
            return $default;
        }
        $v = trim(str_replace("\0", '', $v));
        return mb_substr($v, 0, $max);
    }

    /**
     * Accepts "1,2,3", ["1","2"] or a JSON array.
     */
    public static function ids(string $key): array {
        $v = self::raw($key);
        if ($v === null || $v === '') {
            return [];
        }
        if (is_string($v) && str_starts_with(trim($v), '[')) {
            $v = json_decode($v, true) ?: [];
        }
        if (is_string($v)) {
            $v = explode(',', $v);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $x) {
            if (is_numeric($x) && (int)$x > 0) {
                $out[] = (int)$x;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * YYYY-MM-DD or null. Returns false when the value is present but invalid.
     */
    public static function date(string $key) {
        $v = self::raw($key);
        if ($v === null || $v === '' || $v === 'null') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));
        return checkdate($m, $d, $y) ? $v : false;
    }

    public static function json(string $key): array {
        $v = self::raw($key);
        if (is_array($v)) {
            return $v;
        }
        if (!is_string($v) || $v === '') {
            return [];
        }
        $d = json_decode($v, true);
        return is_array($d) ? $d : [];
    }

    public static function color(string $key, string $default = '#2b56f0'): string {
        $v = self::str($key, 20);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $default;
    }

    public static function fail(string $msg, int $code = 400): void {
        jsonResponse(['success' => false, 'error' => $msg], $code);
    }
}
