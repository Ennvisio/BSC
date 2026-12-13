{{-- Every branch below reads auth()->user()->role, so the whole nav is
     gated on there actually being a user. Without this an expired session
     renders the layout with a null user and the sidebar fatals instead of
     the request simply redirecting to login. --}}
@auth
<div class="srd-sidebar-backdrop js-srd-sidebar-close"></div>
<aside class="srd-sidebar">
  <div class="srd-brand">
    <div class="srd-brand-mark"><i class="fas fa-ship"></i></div>
    <div class="srd-brand-text"><strong>Ship Repair Dept.</strong><span>Bangladesh Shipping Corp.</span></div>
  </div>

  {{-- Every link is shown by the same permission its route checks
       (App\Support\PermissionCatalog), so the menu never offers a page that
       refuses the user. What still depends on the role itself is the approval
       workflow: who raises requisitions and who has a queue of their own. --}}
  @php
    $access = app(\App\Support\Access::class);
    $can = fn (...$permissions) => $access->allows(...$permissions);
    $roleCode = auth()->user()->role->role ?? null;
    $isShip = (auth()->user()->role->user_type ?? null) === 'ship';
    // Super-admin and roles made on the Roles page are in no approval step, so
    // they get the plain fleet-wide lists instead of "waiting on me" queues.
    $hasQueue = ! $isShip && $roleCode !== 'super-admin' && ! $access->isCustom(auth()->user());
    $uri = Route::current()->uri();
    $seesInventory = $can('stock.view', 'stock.report', 'catalog.import', 'stock.update', 'consumption.view');
  @endphp

  @if($roleCode)
  <div class="srd-nav-label">Overview</div>
  <a href="{{url('/home')}}" class="srd-nav-item {{ $uri == 'home' ? 'active' : '' }}"><i class="fas fa-th-large"></i>Dashboard</a>
  @endif

  @if($isShip)
  {{-- Ship side follows the requisition's LIFECYCLE - Pending -> Approved ->
       Delivered, every requisition in exactly one of them - rather than the
       "what needs my action" queues the shore roles below get. --}}
  @if($can('requisitions.view', 'service_requisitions.view'))
  <div class="srd-nav-label">Requisitions</div>
  @if($can('requisitions.view'))
  @include('partials.sidebar-item-requisition', ['mode' => 'ship'])
  @endif
  {{-- Service requisitions (certificate servicing, surveys, equipment
       maintenance, IT support - work that isn't an item pick-list; its chain
       ends at SRD level) are their own module with their own dropdown. --}}
  @if($can('service_requisitions.view'))
  @include('partials.sidebar-service-requisition', ['mode' => 'ship'])
  @endif
  @endif

  @if($seesInventory)
  <div class="srd-nav-label">Inventory and Stock</div>
  @include('partials.sidebar-inventory')
  @endif

  @if($can('equipment.view', 'budget_groups.manage', 'certificate_categories.manage', 'certificates.view', 'surveys.view'))
  <div class="srd-nav-label">Vessel Records</div>
  @if($can('equipment.view'))
  <a href="{{ route('equipment.index') }}" class="srd-nav-item {{ $uri == 'vessel/equipment' ? 'active' : '' }}"><i class="fas fa-cogs"></i>Service Equipment List</a>
  @endif
  {{-- Budget groups and certificate categories are fleet-wide shared lists:
       an edit made on board applies to every vessel. --}}
  @if($can('budget_groups.manage'))
  <a href="{{url('/home/budget-group')}}" class="srd-nav-item {{ $uri == 'home/budget-group' ? 'active' : '' }}"><i class="fas fa-money-bill-alt"></i>Budget Groups<span class="srd-nav-count">{{ \App\Support\NavCounts::get('budget_groups') }}</span></a>
  @endif
  @if($can('certificate_categories.manage'))
  <a href="{{ route('get.certificate-categories') }}" class="srd-nav-item {{ $uri == 'home/certificate-category' ? 'active' : '' }}"><i class="fas fa-tags"></i>Certificate Categories<span class="srd-nav-count">{{ \App\Support\NavCounts::get('certificate_categories') }}</span></a>
  @endif
  {{-- Own vessel's only (HomeController::isPinnedToVessel), so no fleet-wide count. --}}
  @if($can('certificates.view'))
  <a href="{{url('/home/certificate')}}" class="srd-nav-item {{ $uri == 'home/certificate' ? 'active' : '' }}"><i class="fas fa-certificate"></i>Certificates</a>
  @endif
  @if($can('surveys.view'))
  <a href="{{url('/home/survey')}}" class="srd-nav-item {{ $uri == 'home/survey' ? 'active' : '' }}"><i class="fas fa-clipboard"></i>Surveys</a>
  @endif
  @endif
  @else

  @if($can('certificates.view', 'surveys.view', 'vessels.view', 'equipment.view'))
  <div class="srd-nav-label">Fleet Records</div>
  @if($can('certificates.view'))
  <a href="{{url('/home/certificate')}}" class="srd-nav-item {{ $uri == 'home/certificate' ? 'active' : '' }}"><i class="fas fa-certificate"></i>Certificates<span class="srd-nav-count">{{ \App\Support\NavCounts::get('certificates') }}</span></a>
  @endif
  @if($can('surveys.view'))
  <a href="{{url('/home/survey')}}" class="srd-nav-item {{ $uri == 'home/survey' ? 'active' : '' }}"><i class="fas fa-clipboard"></i>Surveys<span class="srd-nav-count">{{ \App\Support\NavCounts::get('surveys') }}</span></a>
  @endif
  @if($can('vessels.view'))
  <a href="{{url('/home/vessel')}}" class="srd-nav-item {{ $uri == 'home/vessel' ? 'active' : '' }}"><i class="fas fa-ship"></i>Vessels<span class="srd-nav-count">{{ \App\Support\NavCounts::get('vessels') }}</span></a>
  @endif
  {{-- Office roles choose the vessel on the page. --}}
  @if($can('equipment.view'))
  <a href="{{ route('equipment.index') }}" class="srd-nav-item {{ $uri == 'vessel/equipment' ? 'active' : '' }}"><i class="fas fa-cogs"></i>Service Equipment List</a>
  @endif
  @endif

  {{-- Roles with a queue get Inventory first; the others get the lists first. --}}
  @if($hasQueue && $seesInventory)
  <div class="srd-nav-label">Inventory and Stock</div>
  @include('partials.sidebar-inventory')
  @endif

  @if($can('requisition_categories.view', 'requisitions.view', 'service_requisitions.view'))
  <div class="srd-nav-label">Requisitions</div>
  @if($can('requisition_categories.view'))
  <a href="{{url('/home/category')}}" class="srd-nav-item {{ $uri == 'home/category' ? 'active' : '' }}"><i class="fas fa-th"></i>Categories<span class="srd-nav-count">{{ \App\Support\NavCounts::get('categories') }}</span></a>
  @endif
  @if($can('requisitions.view'))
  @if($hasQueue)
  @include('partials.sidebar-item-requisition', ['mode' => 'shore'])
  @else
  <a href="{{url('/home/order')}}" class="srd-nav-item {{ $uri == 'home/order' ? 'active' : '' }}"><i class="fas fa-list-alt"></i>Item Requisitions</a>
  @endif
  @endif
  @if($can('service_requisitions.view'))
  @if($hasQueue)
  @include('partials.sidebar-service-requisition', ['mode' => 'shore'])
  @else
  <a href="{{ route('service-requisition.index') }}" class="srd-nav-item {{ $uri == 'service-requisitions' ? 'active' : '' }}"><i class="fas fa-wrench"></i>Service Requisitions</a>
  @endif
  @endif
  @endif

  @if(! $hasQueue && $seesInventory)
  <div class="srd-nav-label">Inventory and Stock</div>
  @include('partials.sidebar-inventory')
  @endif

  @if($can('users.view', 'trash.use', 'certificate_categories.manage', 'budget_groups.manage'))
  <div class="srd-nav-label">Admin</div>
  @if($can('users.view'))
  <a href="{{url('/home/user')}}" class="srd-nav-item {{ $uri == 'home/user' ? 'active' : '' }}"><i class="fas fa-user"></i>Users</a>
  @endif
  @if($can('trash.use'))
  <a href="{{url('/home/trash')}}" class="srd-nav-item {{ $uri == 'home/trash' ? 'active' : '' }}"><i class="fas fa-trash-alt"></i>Trash</a>
  @endif
  @if($can('certificate_categories.manage'))
  <a href="{{ route('get.certificate-categories') }}" class="srd-nav-item {{ $uri == 'home/certificate-category' ? 'active' : '' }}"><i class="fas fa-tags"></i>Certificate Categories<span class="srd-nav-count">{{ \App\Support\NavCounts::get('certificate_categories') }}</span></a>
  @endif
  {{-- Not a permission: only a Superadmin manages roles. --}}
  @if($roleCode === 'super-admin')
  <a href="{{ route('role-definitions.index') }}" class="srd-nav-item {{ Route::is('role-definitions.*') ? 'active' : '' }}"><i class="fas fa-users"></i>Roles</a>
  @endif
  @if($can('budget_groups.manage'))
  <a href="{{url('/home/budget-group')}}" class="srd-nav-item {{ $uri == 'home/budget-group' ? 'active' : '' }}"><i class="fas fa-money-bill-alt"></i>Budget Groups<span class="srd-nav-count">{{ \App\Support\NavCounts::get('budget_groups') }}</span></a>
  @endif
  @endif
  @endif

  <div class="srd-sidebar-foot">
    <div class="srd-avatar">{{ strtoupper(substr(auth()->user()->name, 0, 2)) }}</div>
    <div>
      <strong style="display:block;font-size:12.5px;font-weight:600;color:var(--srd-sidebar-text-strong);">{{ auth()->user()->name }}</strong>
      <span style="font-size:10.5px;color:var(--srd-sidebar-muted);text-transform:capitalize;">{{ $roleCode ? $access->roleName($roleCode) : '' }}</span>
    </div>
  </div>
</aside>
@include('partials.sidebar-group-script')
@endauth
