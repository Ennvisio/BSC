<?php

namespace App\Sync\Bootstrap;

use App\Sync\Engine\SyncClient;
use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Fetches this vessel's data package from the cloud (Q2, approved
 * 2026-12-02), in pieces, over the sync link and its credentials. A broken
 * download continues where it stopped the next time; if the office has
 * exported a newer package meanwhile, it starts over.
 */
class VesselPackageDownloader
{
    public int $pieceBytes = 4 * 1024 * 1024;

    /** @var (Closure(): SyncClient)|null */
    private ?Closure $clientFactory = null;

    /** For tests: how to reach the cloud. */
    public function useClient(Closure $factory): void
    {
        $this->clientFactory = $factory;
    }

    public static function directory(): string
    {
        return storage_path('app/vessel-imports');
    }

    /**
     * @param  Closure(string): void|null  $progress
     * @return string the downloaded package's path
     */
    public function download(?Closure $progress = null): string
    {
        $progress ??= fn (string $m) => null;
        if (trim((string) config('sync.cloud_url')) === '') {
            throw new RuntimeException('This server has no cloud address (SYNC_CLOUD_URL), so the vessel data cannot be downloaded. Load it from a file instead.');
        }
        $client = $this->clientFactory ? ($this->clientFactory)() : SyncClient::fromConfig();

        File::ensureDirectoryExists(self::directory());
        $partial = self::directory().'/download.part';
        $note = self::directory().'/download.json';
        $known = is_file($note) ? (json_decode((string) file_get_contents($note), true)['package_id'] ?? null) : null;
        $offset = $known !== null && is_file($partial) ? (int) filesize($partial) : 0;
        if ($offset === 0) {
            File::put($partial, '');
        }

        $total = null;
        do {
            $answer = $client->raw('GET', '/bootstrap', [], null, ['Range' => 'bytes='.$offset.'-'.($offset + $this->pieceBytes - 1)]);
            if ($answer['status'] === 404) {
                if ($offset === 0) {
                    File::delete([$partial, $note]); // nothing received: leave nothing behind
                }
                $message = json_decode($answer['body'], true)['message'] ?? 'No vessel data package is waiting on the cloud.';
                throw new RuntimeException($message);
            }
            if ($answer['status'] === 416 && $offset > 0) {
                // The partial file is longer than the package now offered: start over.
                [$offset, $known] = [0, null];
                File::put($partial, '');

                continue;
            }
            if ($answer['status'] !== 206) {
                throw new RuntimeException("The cloud answered {$answer['status']} to the vessel data download.");
            }
            $package = (string) ($answer['headers']['x-navisuite-package'] ?? '');
            if ($known !== null && $package !== $known) {
                // A newer export replaced the one half downloaded: start over.
                $progress('The office has exported newer vessel data; starting the download over.');
                [$offset, $known] = [0, null];
                File::put($partial, '');

                continue;
            }
            if (! preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', (string) ($answer['headers']['content-range'] ?? ''), $m) || (int) $m[1] !== $offset) {
                throw new RuntimeException('The cloud sent the vessel data in an unexpected form.');
            }
            if (! hash_equals((string) ($answer['headers']['x-content-sha256'] ?? ''), hash('sha256', $answer['body']))) {
                throw new RuntimeException('A piece of the vessel data arrived damaged. Run the download again; it continues where it stopped.');
            }
            if ($known === null) {
                $known = $package;
                File::put($note, json_encode(['package_id' => $package]));
            }
            File::append($partial, $answer['body']);
            $offset += strlen($answer['body']);
            $total = (int) $m[3];
            $progress(sprintf('Downloaded %.1f of %.1f MB', $offset / 1048576, $total / 1048576));
        } while ($total === null || $offset < $total);

        $final = self::directory().'/'.$known.'.'.VesselPackage::EXTENSION;
        File::delete($final); // Windows cannot rename onto an existing file
        File::move($partial, $final);
        File::delete($note);

        return $final;
    }
}
