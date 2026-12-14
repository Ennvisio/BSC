<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Sync\Bootstrap\VesselPackage;
use App\Sync\Models\SyncNode;
use App\Sync\SyncLogger;
use Illuminate\Http\Request;

/**
 * GET /api/sync/v1/bootstrap: the vessel data package exported for the
 * calling node (navisuite:vessel-export, run on the cloud over SSH), in
 * pieces: the vessel asks for a byte range and continues where it stopped
 * after a broken link. Only the node it was made for gets it (and only
 * that node's server could open it anyway).
 */
class SyncBootstrapController extends Controller
{
    public const MAX_PIECE = 8 * 1024 * 1024;

    public function download(Request $request, SyncLogger $logger)
    {
        /** @var SyncNode $node */
        $node = $request->attributes->get('sync_node');
        $package = VesselPackage::latestFor($node->node_id);
        if ($package === null) {
            return response()->json(['message' => "No vessel data package has been exported for this vessel yet. On the cloud: php artisan navisuite:vessel-export {$node->vessel_id}"], 404);
        }

        $size = (int) filesize($package['path']);
        $from = 0;
        $to = min($size, self::MAX_PIECE) - 1;
        if (preg_match('/^bytes=(\d+)-(\d*)$/', (string) $request->header('Range'), $m)) {
            $from = (int) $m[1];
            $to = $m[2] === '' ? $size - 1 : (int) $m[2];
            $to = min($to, $size - 1, $from + self::MAX_PIECE - 1);
        }
        if ($size === 0 || $from >= $size || $to < $from) {
            return response('', 416, ['Content-Range' => "bytes */{$size}", 'X-NaviSuite-Package' => $package['package_id']]);
        }

        $handle = fopen($package['path'], 'rb');
        fseek($handle, $from);
        $bytes = (string) fread($handle, $to - $from + 1);
        fclose($handle);

        if ($from === 0) {
            $logger->record('vessel-download', 'ok', ['node_id' => $node->node_id, 'bytes' => $size, 'message' => "Vessel data package {$package['package_id']} requested ({$size} bytes)."]);
        }

        return response($bytes, 206, [
            'Content-Type' => 'application/octet-stream',
            'Content-Range' => "bytes {$from}-{$to}/{$size}",
            'X-NaviSuite-Package' => $package['package_id'],
            'X-Content-SHA256' => hash('sha256', $bytes),
        ]);
    }
}
