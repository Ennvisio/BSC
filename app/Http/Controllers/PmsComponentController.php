<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PmsAccess;
use App\Manufacturer;
use App\PmsComponent;
use App\PmsComponentCategory;
use App\PmsCondition;
use App\PmsJob;
use App\PmsJobType;
use App\PmsLocation;
use App\Rank;
use App\Services\PmsJobScheduler;
use App\Support\DeletionPolicy;
use App\Vessel;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * A vessel's PMS component tree: grouped by location, then parent -> child.
 * See PmsAccess for who can see and change which vessel's tree.
 */
class PmsComponentController extends Controller
{
    use PmsAccess;

    private const DUPLICATE_NAME = 'A component with this name already exists here.';

    public const INACTIVE_REFUSED = 'Only the office can mark a PMS component inactive or make it active again. Please ask the office.';

    public function __construct(private PmsJobScheduler $scheduler)
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $this->authorizePmsView();
        $vessel = $this->pmsVessel($request);

        $components = PmsComponent::where('vessel_id', $vessel->id)
            ->with(['category:id,name', 'manufacturer:id,name', 'condition:id,name', 'latestReading', 'counterParent:id,name'])
            ->withCount([
                'jobDefinitions as jobs_count' => fn ($q) => $q->where('is_active', true),
                'jobs as overdue_jobs_count' => fn ($q) => $q->where('status', PmsJob::OVERDUE),
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        // Resolved current RH per component that has a counter (own or
        // dependent) - one batch query, so a dependent's badge shows the
        // parent's value instead of "No reading".
        $currentRh = $this->scheduler->latestRhValues(
            $components->filter(fn ($c) => $c->has_counter)->pluck('id')->all()
        );

        // A component whose parent isn't in the set (shouldn't happen - a
        // parent can't be deleted while it has children - but cheap to
        // guard) is shown as a root rather than silently disappearing.
        $ids = $components->pluck('id')->flip();
        $childrenByParent = $components
            ->filter(fn ($c) => $c->parent_id && isset($ids[$c->parent_id]))
            ->groupBy('parent_id');
        $rootsByLocation = $components
            ->filter(fn ($c) => ! $c->parent_id || ! isset($ids[$c->parent_id]))
            ->groupBy('location_id');

        $locations = PmsLocation::ordered()->get();

        return view('layouts.pms-components', [
            'vessel' => $vessel,
            'vessels' => $this->pmsIsShip() ? collect() : Vessel::where('status', true)->orderBy('name')->get(['id', 'name']),
            'canEdit' => $this->canEditPmsVessel($vessel->id),
            'canSetInactive' => $this->maySetComponentInactive(),
            'locations' => $locations,
            'rootsByLocation' => $rootsByLocation,
            'childrenByParent' => $childrenByParent,
            'total' => $components->count(),
            // Flat list for the Parent picker, in tree order with depth.
            'parentOptions' => $this->flattenTree($locations, $rootsByLocation, $childrenByParent),
            // Components that can lend their meter to another - only ones
            // with their own counter, so the link can't chain.
            'counterParentOptions' => $components->filter(fn ($c) => $c->has_counter && ! $c->counter_parent_id)
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'currentRh' => $currentRh,
            'categories' => PmsComponentCategory::orderBy('name')->get(),
            'manufacturers' => Manufacturer::orderBy('name')->get(['id', 'name']),
            'conditions' => PmsCondition::orderBy('id')->get(),
            'defaultConditionId' => PmsCondition::defaultId(),
            'ranks' => Rank::ordered()->get(['id', 'code', 'name']),
            'jobTypes' => PmsJobType::orderBy('name')->get(['id', 'name', 'abbreviation']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizePmsView();
        $vessel = $this->pmsVessel($request);
        $this->authorizePmsEdit($vessel->id);

        $data = $this->validated($request, $vessel->id);

        try {
            $component = PmsComponent::create($data + ['vessel_id' => $vessel->id]);
        } catch (QueryException $e) {
            return $this->duplicateNameResponse($e);
        }

        return response()->json(['message' => 'Component added.', 'id' => $component->id]);
    }

    public function update(Request $request, PmsComponent $component)
    {
        $this->authorizePmsEdit($component->vessel_id);

        $data = $this->validated($request, $component->vessel_id, $component);

        try {
            $this->saveUpdate($component, $data);
        } catch (QueryException $e) {
            return $this->duplicateNameResponse($e);
        }

        return response()->json(['message' => 'Component updated.']);
    }

    private function saveUpdate(PmsComponent $component, array $data): void
    {
        DB::transaction(function () use ($component, $data) {
            $locationChanged = (int) $component->location_id !== (int) $data['location_id'];
            $component->update($data);

            // Children always sit in their parent's location - moving a
            // system moves everything under it, or the tree would split
            // across two location groups.
            if ($locationChanged) {
                $descendants = $component->descendantIds();
                if ($descendants) {
                    PmsComponent::whereIn('id', $descendants)->update(['location_id' => $data['location_id']]);
                }
            }
        });
    }

    /** The unique index fired (two saves raced past the check) - same message as the check. */
    private function duplicateNameResponse(QueryException $e)
    {
        if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'pms_components_unique_name')) {
            return response()->json([
                'message' => self::DUPLICATE_NAME,
                'errors' => ['name' => [self::DUPLICATE_NAME]],
            ], 422);
        }

        throw $e;
    }

    public function destroy(PmsComponent $component)
    {
        $this->authorizePmsDelete($component->vessel_id);

        if ($component->children()->exists()) {
            return response()->json([
                'message' => 'Remove or move the components under "'.$component->name.'" first.',
            ], 422);
        }

        if ($component->jobDefinitions()->where('is_active', true)->exists()) {
            return response()->json([
                'message' => 'Deactivate the jobs on "'.$component->name.'" first.',
            ], 422);
        }

        if ($component->counterDependents()->exists()) {
            return response()->json([
                'message' => 'Other components use "'.$component->name.'"\'s meter - change them first.',
            ], 422);
        }

        // Soft delete: running-hour readings (and, later, job history) stay
        // attached to it rather than being orphaned.
        $component->delete();

        return response()->json(['message' => 'Component deleted.']);
    }

    /**
     * PD-73 (decided 2026-11-24): only the office marks a component inactive
     * or active again; vessel users, and everyone on a vessel server, may
     * not, as with PMS job deactivation (PD-72). Office users keep exactly
     * the permission they had (canEditPmsVessel).
     */
    private function maySetComponentInactive(): bool
    {
        return app(DeletionPolicy::class)->userMayDelete(auth()->user());
    }

    private function validated(Request $request, int $vesselId, ?PmsComponent $component = null): array
    {
        // PD-73: a request that would change the switch is refused. One that
        // leaves it out (the screen disables the box for these users) keeps
        // the component's current value; a new component starts active.
        $mayToggle = $this->maySetComponentInactive();
        $currentInactive = (bool) ($component?->is_inactive ?? false);
        if (! $mayToggle && $request->has('is_inactive') && $request->boolean('is_inactive') !== $currentInactive) {
            abort(response()->json(['message' => self::INACTIVE_REFUSED], 403));
        }

        foreach (['is_critical', 'is_class_relevant', 'is_inactive'] as $flag) {
            $request->merge([$flag => $request->boolean($flag)]);
        }

        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:pms_locations,id'],
            'parent_id' => [
                'nullable', 'uuid',
                Rule::exists('pms_components', 'id')->where('vessel_id', $vesselId)->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:255'],
            'category_id' => ['required', 'integer', 'exists:pms_component_categories,id'],
            'manufacturer_id' => ['nullable', 'integer', 'exists:manufacturers,id'],
            'serial_no' => ['nullable', 'string', 'max:255'],
            'part_no' => ['nullable', 'string', 'max:255'],
            'class_code' => ['nullable', 'string', 'max:255'],
            'internal_code' => ['nullable', 'string', 'max:255'],
            'installation_date' => ['nullable', 'date', 'before_or_equal:'.Carbon::today()->toDateString()],
            'condition_id' => ['required', 'integer', 'exists:pms_conditions,id'],
            'counter_mode' => ['required', Rule::in(['none', 'own', 'dependent'])],
            'counter_parent_id' => [
                'nullable', 'uuid',
                Rule::exists('pms_components', 'id')->where('vessel_id', $vesselId)->whereNull('deleted_at'),
            ],
            'is_critical' => ['boolean'],
            'is_class_relevant' => ['boolean'],
            'is_inactive' => ['boolean'],
            'remark' => ['nullable', 'string', 'max:5000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
        ], [
            'parent_id.exists' => 'The parent must be another component on this vessel.',
            'category_id.required' => 'Select a component category.',
            'installation_date.before_or_equal' => 'The installation date can\'t be in the future.',
            'counter_parent_id.exists' => 'The meter must be another component on this vessel.',
        ]);

        if (! $mayToggle) {
            $data['is_inactive'] = $currentInactive;
        }

        $data = $this->resolveCounterMode($data, $vesselId, $component);

        if (! empty($data['parent_id'])) {
            if ($component) {
                // A component can't sit under itself or anything beneath it.
                if ($data['parent_id'] === $component->id || in_array($data['parent_id'], $component->descendantIds(), true)) {
                    abort(response()->json([
                        'message' => 'A component can\'t be placed under itself or one of its own sub-components.',
                        'errors' => ['parent_id' => ['Choose a different parent.']],
                    ], 422));
                }
            }
            $data['location_id'] = PmsComponent::whereKey($data['parent_id'])->value('location_id');
        }

        foreach (['name', 'type', 'serial_no', 'part_no', 'class_code', 'internal_code', 'remark'] as $field) {
            $data[$field] = isset($data[$field]) && trim($data[$field]) !== '' ? trim($data[$field]) : null;
        }
        $data['parent_id'] = ($data['parent_id'] ?? null) ?: null;
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);

        // Same rule as the pms_components_unique_name index: unique among
        // live siblings (same vessel, same parent, or both top-level).
        // Checked here so the user gets a proper message; the index is the
        // backstop for two saves racing each other.
        $duplicate = PmsComponent::where('vessel_id', $vesselId)
            ->where('name', $data['name'])
            ->when($data['parent_id'], fn ($q, $parent) => $q->where('parent_id', $parent), fn ($q) => $q->whereNull('parent_id'))
            ->when($component, fn ($q) => $q->where('id', '!=', $component->id))
            ->exists();

        if ($duplicate) {
            abort(response()->json([
                'message' => self::DUPLICATE_NAME,
                'errors' => ['name' => [self::DUPLICATE_NAME]],
            ], 422));
        }

        return $data;
    }

    /**
     * "none"/"own"/"dependent" from the form into the has_counter +
     * counter_parent_id columns, with the no-chaining rule enforced: a
     * counter_parent_id must itself point at an own-meter component, and a
     * component other components already depend on can't become dependent
     * (or counter-less) itself.
     */
    private function resolveCounterMode(array $data, int $vesselId, ?PmsComponent $component): array
    {
        $mode = $data['counter_mode'];
        unset($data['counter_mode']);

        if ($component && $mode !== 'own' && $component->counterDependents()->exists()) {
            abort(response()->json([
                'message' => 'Other components use this one\'s meter - change them first.',
                'errors' => ['counter_mode' => ['Other components use this one\'s meter.']],
            ], 422));
        }

        $data['has_counter'] = $mode !== 'none';

        if ($mode !== 'dependent') {
            $data['counter_parent_id'] = null;

            return $data;
        }

        if (empty($data['counter_parent_id'])) {
            abort(response()->json([
                'message' => 'Choose which component\'s meter this uses.',
                'errors' => ['counter_parent_id' => ['Choose which component\'s meter this uses.']],
            ], 422));
        }
        if ($component && $data['counter_parent_id'] === $component->id) {
            abort(response()->json([
                'message' => 'A component can\'t use its own meter.',
                'errors' => ['counter_parent_id' => ['Choose a different component.']],
            ], 422));
        }

        $parent = PmsComponent::where('vessel_id', $vesselId)->whereKey($data['counter_parent_id'])->first();
        if (! $parent || ! $parent->has_counter || $parent->counter_parent_id) {
            abort(response()->json([
                'message' => 'That component doesn\'t have its own meter to use.',
                'errors' => ['counter_parent_id' => ['Choose a component with its own meter.']],
            ], 422));
        }

        return $data;
    }

    /** The tree, depth-first, as [id, name, depth, location_id] - for the Parent dropdown. */
    private function flattenTree($locations, $rootsByLocation, $childrenByParent): array
    {
        $out = [];
        $walk = function ($node, int $depth) use (&$walk, &$out, $childrenByParent) {
            $out[] = ['id' => $node->id, 'name' => $node->name, 'depth' => $depth, 'location_id' => $node->location_id];
            foreach ($childrenByParent->get($node->id, []) as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($locations as $location) {
            foreach ($rootsByLocation->get($location->id, []) as $root) {
                $walk($root, 0);
            }
        }

        return $out;
    }
}
