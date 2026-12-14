<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One file in a user's personal library - uploaded once, independent of any
 * requisition, then linked to as many order lines as make sense via the
 * attachment_order_item pivot (see OrderItem::attachments()).
 */
class Attachment extends Model
{
    public const KINDS = ['image', 'pdf', 'doc'];

    public const VESSEL = 'vessel';

    public const OFFICE = 'cloud';

    /**
     * PD-59 B (approved 2026-11-24): a file belongs to the side that
     * uploaded it, recorded once when the record is created. On a vessel's
     * own server that is always the vessel. On the cloud it is the vessel
     * when one of its crew uploads (the vessel working on the cloud), and
     * the office otherwise. Set while saving, before the ownership guard
     * (App\Sync\WrongSideEdits) checks the new record.
     */
    protected static function booted(): void
    {
        static::saving(function (self $attachment) {
            if (! $attachment->exists && $attachment->getAttribute('owner_side') === null
                && Schema::hasColumn($attachment->getTable(), 'owner_side')) {
                $attachment->owner_side = self::sideOf($attachment->uploaded_by);
            }
        });
    }

    public static function sideOf(?int $userId): string
    {
        if (app(\App\Support\AppMode::class)->isVessel()) {
            return self::VESSEL;
        }
        $type = $userId === null ? null : DB::table('roles')->where('user_id', $userId)->value('user_type');

        return $type === 'ship' ? self::VESSEL : self::OFFICE;
    }

    public function isVesselOwned(): bool
    {
        return $this->owner_side === self::VESSEL;
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function orderItems()
    {
        return $this->belongsToMany(OrderItem::class, 'attachment_order_item');
    }

    /**
     * Files not hidden by their uploader (PD-61). A hidden file is kept,
     * with its record and its file on disk, but no longer offered in the
     * library or for linking.
     */
    public function scopeVisible($query)
    {
        return $query->whereNull($this->qualifyColumn('hidden_at'));
    }

    /**
     * PD-61: why this file may not be deleted, or null. A file attached to
     * a requisition line, to a procurement stage (a stage row exists only
     * once the stage is completed) or to a consumption record is evidence
     * and stays.
     */
    public function deletionRefusal(): ?string
    {
        $links = [
            'requisition item' => DB::table('attachment_order_item')->where('attachment_id', $this->id)->count(),
            'completed procurement stage' => DB::table('attachment_order_step')->where('attachment_id', $this->id)->count()
                + DB::table('attachment_service_req_step')->where('attachment_id', $this->id)->count(),
            'consumption record' => DB::table('attachment_stock_consumption')->where('attachment_id', $this->id)->count(),
        ];

        if ($links['requisition item'] > 0) {
            $n = $links['requisition item'];

            return "This file is attached to {$n} requisition item".($n === 1 ? '' : 's').' - remove it from those first.';
        }
        foreach (['completed procurement stage', 'consumption record'] as $kind) {
            if ($links[$kind] > 0) {
                return "This file is the record of a {$kind}, so it is kept.";
            }
        }

        return null;
    }

    /** 'image' | 'pdf' | 'doc' from a real upload's mime type - unknown types are rejected before this is ever called. */
    public static function kindForMime(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }

        if ($mime === 'application/pdf') {
            return 'pdf';
        }

        return 'doc';
    }

    /**
     * Keeps the file's SHA-256 (Checkpoint 7: integrity checks and sync)
     * where the column exists; a database not yet migrated works as before.
     */
    public function recordChecksum(string $sha256): void
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn($this->getTable(), 'sha256');

        if ($hasColumn) {
            $this->sha256 = $sha256;
        }
    }

    /**
     * Headers for showing a stored file in the browser. nosniff keeps the
     * browser to the stored type; anything but a PDF (which the browser's
     * own viewer must be able to open) is also sandboxed, so a file can
     * never run script as this site.
     */
    public static function responseHeaders(string $mime): array
    {
        $headers = ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff'];
        if ($mime !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'";
        }

        return $headers;
    }

    public function humanFileSize(): string
    {
        $bytes = $this->file_size;

        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 1).' MB';
    }

    /** Files are attached to requisitions, service requisitions and stock consumptions. */
    private const RECORD_PERMISSIONS = ['requisitions.view', 'service_requisitions.view', 'consumption.view'];

    /**
     * PD-23 (approved 2026-12-05): who may open this file. The uploader
     * always; office users for any vessel (they can see every vessel's
     * requisitions, see OrderPrintController::authorizeViewer()); a ship
     * user only when the file is linked to a record of their own vessel.
     * Either way their role must be able to open something files belong to.
     * A user with no role sees only their own uploads.
     */
    public function isViewableBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($this->uploaded_by !== null && (int) $this->uploaded_by === (int) $user->id) {
            return true;
        }

        $role = $user->role;
        if ($role === null) {
            return false;
        }
        if (array_intersect(self::RECORD_PERMISSIONS, app(\App\Support\Access::class)->permissionsOf($user)) === []) {
            return false;
        }
        if ($role->vessel_id === null) {
            return $role->user_type !== 'ship';
        }

        return in_array((int) $role->vessel_id, $this->linkedVesselIds(), true);
    }

    /**
     * The vessels whose records this file is linked to: requisition lines,
     * procurement stages, stock consumptions and service requisition stages.
     *
     * @return list<int>
     */
    public function linkedVesselIds(): array
    {
        $links = [
            'attachment_order_item' => fn () => DB::table('attachment_order_item as a')
                ->join('order_items as i', 'i.id', '=', 'a.order_item_id')
                ->join('orders as o', 'o.id', '=', 'i.order_id')
                ->where('a.attachment_id', $this->id)->pluck('o.vessel_id'),
            'attachment_order_step' => fn () => DB::table('attachment_order_step as a')
                ->join('order_procurement_steps as s', 's.id', '=', 'a.order_procurement_step_id')
                ->join('orders as o', 'o.id', '=', 's.order_id')
                ->where('a.attachment_id', $this->id)->pluck('o.vessel_id'),
            'attachment_stock_consumption' => fn () => DB::table('attachment_stock_consumption as a')
                ->join('stock_consumptions as c', 'c.id', '=', 'a.stock_consumption_id')
                ->where('a.attachment_id', $this->id)->pluck('c.vessel_id'),
            'attachment_service_req_step' => fn () => DB::table('attachment_service_req_step as a')
                ->join('service_requisition_procurement_steps as s', 's.id', '=', 'a.step_id')
                ->join('service_requisitions as r', 'r.id', '=', 's.service_requisition_id')
                ->where('a.attachment_id', $this->id)->pluck('r.vessel_id'),
        ];

        $vessels = [];
        foreach ($links as $table => $query) {
            if (Schema::hasTable($table)) {
                foreach ($query() as $vessel) {
                    $vessels[] = (int) $vessel;
                }
            }
        }

        return array_values(array_unique($vessels));
    }
}
