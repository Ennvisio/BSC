<?php

namespace App\Sync\Bootstrap;

use RuntimeException;

/**
 * The vessel data package (docs/vessel-bootstrap-design.md, section 4):
 * one vessel's data, exported on the cloud and loaded once into that
 * vessel's new server.
 *
 * A zip with:
 *   manifest.json             what is inside, in plain text, signed (mac)
 *   parts/<table>.<n>.enc     rows of one table as gzipped JSON lines,
 *                             encrypted (AES-256-GCM)
 *   parts/__bases__.<n>.enc   the row bases both sides start from
 *
 * The key is derived from the vessel's sync token: the cloud holds its
 * SHA-256 (sync_nodes.token_hash), the vessel the token itself. So only
 * that vessel's server can open its package, and a lost file or USB stick
 * exposes nothing.
 */
final class VesselPackage
{
    public const FORMAT = 1;

    public const EXTENSION = 'navisuite-vessel';

    public const ROWS_PER_PART = 20000;

    /** The pseudo-table holding row bases. */
    public const BASES = '__bases__';

    /**
     * Q4 (approved 2026-12-02): vessel tables with no sync rule yet, carried
     * once by the package. They do not sync afterwards until they get a rule.
     */
    public const EXTRA_TABLES = ['vessel_particulars', 'boilers', 'dimensions', 'engines', 'framework_descriptions', 'item_imports'];

    private const CIPHER = 'aes-256-gcm';

    private const KEY_INFO = 'navisuite-vessel-package-v1';

    /** The package key, from the node's token hash (cloud side). */
    public static function keyFromTokenHash(string $tokenHashHex, string $packageId): string
    {
        $raw = ctype_xdigit($tokenHashHex) && strlen($tokenHashHex) === 64 ? hex2bin($tokenHashHex) : false;
        if ($raw === false) {
            throw new RuntimeException('The vessel node has no usable token. Register it again with sync:register-node --replace.');
        }

        return hash_hkdf('sha256', $raw, 32, self::KEY_INFO, $packageId);
    }

    /** The package key, from the node's token itself (vessel side). */
    public static function keyFromToken(string $token, string $packageId): string
    {
        return self::keyFromTokenHash(hash('sha256', $token), $packageId);
    }

    public static function encrypt(string $plain, string $key, string $part): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, $part, 16);
        if ($cipher === false) {
            throw new RuntimeException("Could not encrypt {$part}.");
        }

        return $nonce.$tag.$cipher;
    }

    public static function decrypt(string $blob, string $key, string $part): string
    {
        if (strlen($blob) < 28) {
            throw new RuntimeException("{$part} is damaged.");
        }
        $plain = openssl_decrypt(substr($blob, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $part);
        if ($plain === false) {
            throw new RuntimeException("{$part} cannot be opened: the package is for another vessel or node, or it is damaged.");
        }

        return $plain;
    }

    /** Signs the manifest, so a changed manifest (or another vessel's key) is noticed. */
    public static function mac(array $manifest, string $key): string
    {
        unset($manifest['mac']);

        return hash_hmac('sha256', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $key);
    }

    public static function partName(string $table, int $n): string
    {
        return sprintf('parts/%s.%04d.enc', $table, $n);
    }

    /** Where navisuite:vessel-export writes packages by default. */
    public static function exportDirectory(): string
    {
        return storage_path('app/vessel-exports');
    }

    /**
     * The newest package exported for this node, from the export folder.
     *
     * @return array{path: string, package_id: string}|null
     */
    public static function latestFor(string $nodeId): ?array
    {
        $files = glob(self::exportDirectory().'/*.'.self::EXTENSION) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach ($files as $file) {
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
                continue;
            }
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            $zip->close();
            if (is_array($manifest) && strtolower((string) ($manifest['node_id'] ?? '')) === strtolower($nodeId)) {
                return ['path' => $file, 'package_id' => (string) $manifest['package_id']];
            }
        }

        return null;
    }
}
