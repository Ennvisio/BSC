{{-- ADR-006: vessel users do not delete records, and nobody deletes on a
     vessel server. The server refuses the actions (App\Support\DeletionPolicy,
     RefuseVesselUserDeletes); this only stops the screens offering them,
     including the rows that js/dataForm.js adds without a reload.
     ADR-004: only a Superadmin blocks a user. --}}
@auth
@php
  $__deletePolicy = app(\App\Support\DeletionPolicy::class);
@endphp
@if(! $__deletePolicy->userMayDelete(auth()->user()))
<style>
  .delete-budget-group, .delete-cert-category, .delete-item, .delete-category,
  .delete-survey, .delete-certificate, .toggle-vessel-status, .delete-equipment,
  .pms-delete, .pms-reading-delete, .pms-master-delete, .pj-part-delete,
  .file-delete, .permanent_delete { display: none !important; }
</style>
@endif
{{-- The same for buttons this role has no permission for
     (App\Support\PermissionCatalog); the routes refuse the actions. --}}
@php
  $__buttons = [
    'certificates.edit' => '.edit-certificate', 'certificates.delete' => '.delete-certificate',
    'surveys.edit' => '.edit-survey', 'surveys.delete' => '.delete-survey',
    'equipment.edit' => '.edit-equipment', 'equipment.delete' => '.delete-equipment',
    'certificate_categories.delete' => '.delete-cert-category',
    'budget_groups.delete' => '.delete-budget-group',
    'catalog.edit' => '.edit-item', 'catalog.delete' => '.delete-item',
    'pms.delete' => '.pms-delete, .pms-reading-delete, .pj-part-delete',
    'trash.delete' => '.permanent_delete',
  ];
  $__hidden = array_diff_key($__buttons, array_flip(app(\App\Support\Access::class)->permissionsOf(auth()->user())));
@endphp
@if($__hidden)
<style>{{ implode(', ', $__hidden) }} { display: none !important; }</style>
@endif
@if((auth()->user()->role->role ?? null) !== 'super-admin')
<style>.delete-user { display: none !important; }</style>
@endif
@endauth
