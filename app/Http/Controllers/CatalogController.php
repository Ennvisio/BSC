<?php

namespace App\Http\Controllers;

use App\Category;
use App\Item;
use App\ItemGroup;
use App\Services\StockService;
use App\Vessel;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    /** Same guard HomeController applies: auth is wired per-controller in
     * this app, not on the route groups, so a controller without this is
     * reachable by a guest and fatals on auth()->user()->role. */
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function browse()
    {
        $categories = Category::where('is_catalog', true)->orderBy('name')->get();

        if ($this->isShipUser()) {
            $vessel = auth()->user()->role->vessel;

            return view('layouts.catalog-browse', [
                'vessel' => $vessel,
                'vessels' => null,
                // Folders that actually lead to one of THIS vessel's own
                // items, not the fleet-wide tree - showing 6,824 folders next
                // to "0 items" (a vessel with nothing imported yet) reads as
                // a bug even though every folder drilled into is correctly
                // empty for them.
                'groupCount' => count($this->visibleGroupIdsForVessel($vessel->id)),
                'itemCount' => $vessel->items()->count(),
                'vesselCount' => null,
                'categories' => $categories,
            ]);
        }

        return view('layouts.catalog-browse', [
            'vessel' => null,
            // Shore/admin can optionally narrow the whole tree to one
            // vessel's own catalog (children()/items()/search() below all
            // honour ?vessel_id= once one is picked) - the dropdown this
            // feeds.
            'vessels' => Vessel::where('status', true)->orderBy('name')->get(['id', 'name']),
            // Same reasoning as the ship branch above, just fleet-wide
            // instead of one vessel: the raw catalog table (items/
            // item_groups) holds everything ever imported, including stock
            // that only ever belonged to a vessel that's since been
            // deactivated - counting straight from it reads as "the fleet
            // carries 57,852 items" even on a day nothing active does.
            'groupCount' => count($this->visibleGroupIdsForActiveVessels()),
            'itemCount' => Item::whereHas('vessels', fn ($q) => $q->where('vessels.status', true))->count(),
            'vesselCount' => Vessel::where('status', true)->count(),
            'categories' => $categories,
        ]);
    }

    /**
     * AJAX: children of a group (or top-level groups when $parentId is null),
     * plus how many items live directly in each one - lets the UI show a
     * leaf (no children, has items) differently from a branch still worth
     * drilling into. Scoped to one vessel's own catalog whenever
     * resolveVesselId() resolves one - always true for a ship user, optional
     * for shore/admin once they've picked one from the dropdown.
     */
    public function children(Request $request, $parentId = null)
    {
        $categoryId = (int) $request->query('category_id');
        $vesselId = $this->resolveVesselId($request);

        if ($vesselId !== null) {
            $visibleIds = $this->visibleGroupIdsForVessel($vesselId, $categoryId);
            $childrenMap = $this->childrenMap();

            $groups = ItemGroup::where('parent_id', $parentId)
                ->where('category_id', $categoryId)
                ->whereIn('id', $visibleIds)
                ->orderBy('name')
                ->get(['id', 'parent_id', 'name'])
                ->map(function ($group) use ($childrenMap, $visibleIds, $vesselId) {
                    $group->children_count = count(array_intersect($childrenMap[$group->id] ?? [], $visibleIds));
                    $group->items_count = Item::where('item_group_id', $group->id)
                        ->whereHas('vessels', fn ($q) => $q->where('vessel_id', $vesselId))
                        ->count();

                    return $group;
                });

            return response()->json($groups->values());
        }

        $groups = ItemGroup::where('parent_id', $parentId)
            ->where('category_id', $categoryId)
            ->withCount(['children', 'items'])
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name']);

        return response()->json($groups);
    }

    /**
     * AJAX: items that live directly in one group, with which vessels
     * actually stock each one. Scoped to one vessel's own items - never
     * another vessel's, even if this group also holds them - whenever
     * resolveVesselId() resolves one.
     */
    public function items(Request $request, $groupId)
    {
        return $this->browseItems($request, Item::where('item_group_id', $groupId));
    }

    /**
     * AJAX: a category's own items, for when it has no folders at all - the
     * item picker's fallback so it never asks items() for group id '' (which
     * silently becomes "item_group_id = ''", matching nothing, rather than
     * the error or empty-category message the picker should show instead).
     */
    public function categoryItems(Request $request, $categoryId)
    {
        return $this->browseItems($request, Item::where('category_id', $categoryId));
    }

    private function browseItems(Request $request, $query)
    {
        $query->where('status', true);

        $vesselId = $this->resolveVesselId($request);

        if ($vesselId !== null) {
            $query->whereHas('vessels', fn ($q) => $q->where('vessel_id', $vesselId));
        }

        // Which OTHER vessels stock an item is fleet information, and belongs
        // only to shore staff looking at the whole fleet. The column is
        // dropped entirely (see catalog-browse.blade.php) once a single
        // vessel is in view - everyone showing in it would just be the one
        // vessel already named at the top of the page.
        if ($vesselId === null) {
            $query->with(['vessels' => fn ($q) => $q->select('vessels.id', 'vessels.name')]);
        }

        $items = $query->with('itemGroup:id,name')->orderBy('name')
            ->get([
                'id', 'name', 'article_number', 'impa_code', 'unit', 'account_number', 'description',
                'part_number', 'drawing_number', 'hs_code', 'manufacturer', 'item_group_id',
            ]);

        // The item's own group name - what the requisition wizard's live
        // table shows as "Equipment Name" for Lub Oil (see
        // App\RequisitionPrintForm). Appended here rather than left for the
        // front end to infer from the browsing path, since search() below
        // returns items from several groups at once with no such path.
        $items->each(fn ($item) => $item->item_group_name = $item->itemGroup->name ?? null);

        return response()->json($this->withVesselStock($items, $vesselId));
    }

    /**
     * AJAX: "Suggest Items or Folders" - matches the search term against
     * folder names and item names/article numbers in one category at once,
     * so a user can jump straight to either without knowing which one it is.
     * Same vessel-scoping as children()/items().
     */
    public function search(Request $request)
    {
        $term = trim((string) $request->query('q'));
        $categoryId = (int) $request->query('category_id');

        if ($term === '' || $categoryId === 0) {
            return response()->json(['groups' => [], 'items' => []]);
        }

        $groupsQuery = ItemGroup::where('category_id', $categoryId)
            ->where('name', 'like', "%{$term}%");

        $itemsQuery = Item::where('category_id', $categoryId)
            ->where('status', true)
            ->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('article_number', 'like', "%{$term}%");
            });

        $vesselId = $this->resolveVesselId($request);

        if ($vesselId !== null) {
            $visibleIds = $this->visibleGroupIdsForVessel($vesselId, $categoryId);
            $groupsQuery->whereIn('id', $visibleIds);
            $itemsQuery->whereHas('vessels', fn ($q) => $q->where('vessel_id', $vesselId));
        }

        $groups = $groupsQuery->orderBy('name')->limit(20)->get(['id', 'parent_id', 'name']);
        $items = $itemsQuery->with('itemGroup:id,name')->orderBy('name')->limit(20)->get([
            'id', 'name', 'article_number', 'impa_code', 'unit', 'part_number', 'drawing_number',
            'manufacturer', 'description', 'item_group_id',
        ]);
        $items->each(fn ($item) => $item->item_group_name = $item->itemGroup->name ?? null);

        return response()->json(['groups' => $groups, 'items' => $this->withVesselStock($items, $vesselId)]);
    }

    /**
     * Attach a vessel's stock figures to each item, so the picker can show
     * what's already on board before anyone requests more. $vesselId is
     * whatever resolveVesselId() resolved - a ship user's own vessel, or a
     * shore/admin user's chosen one; null (fleet-wide, nothing picked) skips
     * this entirely, since there's no single vessel's stock to show.
     *
     * Deliberately one query for the whole page of items rather than one per
     * item, and items with no stock row simply report 0.
     */
    private function withVesselStock($items, ?int $vesselId)
    {
        if ($vesselId === null || $items->isEmpty()) {
            return $items;
        }

        $stock = app(StockService::class)->snapshotFor($vesselId, $items->pluck('id')->all());

        // Only a ship's own Master may correct ITS stock figures - a shore/
        // admin user looking at a vessel they picked from the dropdown gets
        // the same read-only figures a shore user already saw before, never
        // an edit control for a vessel they aren't actually on.
        $canEditStock = $this->isShipUser() && (auth()->user()->role->role ?? null) === 'master'
            && app(\App\Support\Access::class)->allows('stock.update');

        return $items->map(function ($item) use ($stock, $canEditStock) {
            $item->stock_qty = $stock[$item->id]['stock_qty'] ?? 0;
            $item->opening_stock = $stock[$item->id]['opening_stock'] ?? null;
            $item->min_qty = $stock[$item->id]['min_qty'] ?? null;
            $item->last_supply_qty = $stock[$item->id]['last_supply_qty'] ?? null;
            $item->last_supply_date = $stock[$item->id]['last_supply_date'] ?? null;
            $item->low_stock = $item->min_qty !== null && $item->stock_qty <= $item->min_qty;
            $item->can_edit_stock = $canEditStock;

            return $item;
        });
    }

    private function isShipUser(): bool
    {
        return ! empty(auth()->user()->role->user_type) && auth()->user()->role->user_type === 'ship';
    }

    /**
     * The vessel to scope the browse tree to, if any. A ship user's own
     * vessel always wins - they never see the fleet-wide tree. A shore/admin
     * user sees the whole fleet UNLESS they've picked one vessel from the
     * dropdown browse() hands them (?vessel_id=), which every AJAX call here
     * then carries forward.
     */
    private function resolveVesselId(Request $request): ?int
    {
        if ($this->isShipUser()) {
            return auth()->user()->role->vessel_id;
        }

        $vesselId = (int) $request->query('vessel_id');

        return $vesselId > 0 ? $vesselId : null;
    }

    /**
     * id => parent_id for every item_group, fetched once per request - used
     * to walk ancestor/descendant chains in memory instead of recursive
     * queries (the tree is only ~3-6 levels deep but can have 1000+ nodes).
     */
    private function parentMap(): array
    {
        static $map = null;

        if ($map === null) {
            $map = ItemGroup::pluck('parent_id', 'id')->all();
        }

        return $map;
    }

    /** parent_id => [child ids], the reverse of parentMap(). */
    private function childrenMap(): array
    {
        static $map = null;

        if ($map === null) {
            $map = [];
            foreach ($this->parentMap() as $id => $parentId) {
                $map[$parentId ?? 0][] = $id;
            }
        }

        return $map;
    }

    /**
     * Every item_group that a vessel's own items live in, plus every
     * ancestor of those groups (so the branches leading down to them stay
     * visible while drilling through the tree) - not the whole fleet-wide
     * tree, which is the point of vessel-scoping in the first place.
     *
     * $categoryId narrows to one catalog category (what children()/items()/
     * search() need, since a vessel only ever browses one at a time); null
     * spans all of them, for the vessel's total folder count in browse().
     */
    private function visibleGroupIdsForVessel(int $vesselId, ?int $categoryId = null): array
    {
        $leafIds = Item::whereHas('vessels', fn ($q) => $q->where('vessel_id', $vesselId))
            ->when($categoryId !== null, fn ($q) => $q->where('category_id', $categoryId))
            ->whereNotNull('item_group_id')
            ->distinct()
            ->pluck('item_group_id');

        return $this->withAncestors($leafIds);
    }

    /**
     * Every group that leads to an item SOME currently-active vessel
     * carries, fleet-wide - the browse() stat card's own version of
     * visibleGroupIdsForVessel() above, scoped to "any active vessel"
     * instead of one.
     */
    private function visibleGroupIdsForActiveVessels(): array
    {
        $leafIds = Item::whereHas('vessels', fn ($q) => $q->where('vessels.status', true))
            ->whereNotNull('item_group_id')
            ->distinct()
            ->pluck('item_group_id');

        return $this->withAncestors($leafIds);
    }

    /** $leafIds plus every ancestor of each, walked in memory via parentMap(). */
    private function withAncestors($leafIds): array
    {
        $parentMap = $this->parentMap();

        $visible = [];
        foreach ($leafIds as $id) {
            while ($id !== null && ! isset($visible[$id])) {
                $visible[$id] = true;
                $id = $parentMap[$id] ?? null;
            }
        }

        return array_keys($visible);
    }
}
