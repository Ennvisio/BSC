<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PD-02 (approved 2026-12-05): no database dump, .env file or private key is
 * tracked in git. The three old dumps were taken out of tracking; this keeps
 * new ones out. Skipped where there is no git checkout (a release package).
 */
class NoTrackedSecretsTest extends TestCase
{
    /** Tracked on purpose: the vessel server's empty database template, and a vendor file. */
    private const ALLOWED = [
        'deploy/windows/templates/create-database.sql',
        'vendor/laravel/sail/database/pgsql/create-testing-database.sql',
    ];

    public function test_no_dump_env_file_or_private_key_is_tracked(): void
    {
        $root = dirname(__DIR__, 2);
        if (! is_dir($root.'/.git')) {
            $this->markTestSkipped('Not a git checkout.');
        }

        exec('git -C '.escapeshellarg($root).' ls-files -z', $output, $code);
        if ($code !== 0) {
            $this->markTestSkipped('git is not available.');
        }
        $files = array_filter(explode("\0", implode("\n", $output)));

        $found = array_values(array_filter($files, function (string $file) {
            $name = basename($file);

            return ! in_array($file, self::ALLOWED, true) && (
                preg_match('/\.(sql|sql\.gz|dump|pem|key|p12|pfx|secret)$/i', $name)
                || $name === '.env'
                || (str_starts_with($name, '.env.') && ! str_ends_with($name, '.example'))
            );
        }));

        $this->assertSame([], $found, 'Tracked files that must not be in git: '.implode(', ', $found));
    }
}
