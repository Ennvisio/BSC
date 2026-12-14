<?php

namespace App\Sync;

/**
 * Columns whose values sync bookkeeping never keeps (config/sync.php
 * 'sensitive_columns'): password hashes and "remember me" tokens. They
 * travel when they must (a crew member's new password), but the copies
 * the sync keeps for operators (conflicts, applied inbox entries) show
 * only that there was a value.
 */
class SensitiveValues
{
    public const MASK = '[hidden]';

    /**
     * Row bases (App\Sync\Engine\RowBases) keep a one-way fingerprint of a
     * sensitive value instead of the value: enough to tell whether it was
     * changed, not enough to recover it (PD-37 item 2, approved 2026-12-02).
     */
    public const FINGERPRINT_PREFIX = 'sha256:';

    public static function fingerprintOf(string $value): string
    {
        return self::FINGERPRINT_PREFIX.hash('sha256', $value);
    }

    public static function isFingerprint(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) === strlen(self::FINGERPRINT_PREFIX) + 64
            && str_starts_with($value, self::FINGERPRINT_PREFIX)
            && ctype_xdigit(substr($value, strlen(self::FINGERPRINT_PREFIX)));
    }

    /** The values with every sensitive column replaced by its fingerprint (nulls kept). */
    public static function fingerprint(string $table, ?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach (self::columns($table) as $column) {
            if (array_key_exists($column, $values) && $values[$column] !== null && ! self::isFingerprint($values[$column])) {
                $values[$column] = self::fingerprintOf((string) $values[$column]);
            }
        }

        return $values;
    }

    /** @return list<string> */
    public static function columns(string $table): array
    {
        return array_values((array) config("sync.sensitive_columns.{$table}", []));
    }

    public static function mask(string $table, ?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach (self::columns($table) as $column) {
            if (array_key_exists($column, $values) && $values[$column] !== null) {
                $values[$column] = self::MASK;
            }
        }

        return $values;
    }
}
