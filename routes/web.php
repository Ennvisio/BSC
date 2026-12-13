<?php
Route::get('/', function () {
	return redirect('/login');
});

// PD-33 (approved 2026-12-05): no public self-registration, on the cloud
// or on board. Only a Superadmin creates users (PD-71 A).
Auth::routes(['register' => false]);

Route::get('/home', 'HomeController@index')->name('home');
Route::get('/home/vessel', 'HomeController@getVessels')->name('get.vessels')->middleware('permission:vessels.view');
Route::get('/home/certificate', 'HomeController@getCertificates')->name('get.certificate')->middleware('permission:certificates.view');
Route::get('/home/survey', 'HomeController@getSurvey')->name('get.all.survey')->middleware('permission:surveys.view');
Route::post('/survey/store', 'HomeController@storeSurvey')->name('store.one.survey')->middleware('permission:surveys.edit');
Route::get('/survey/{id}', 'HomeController@getOneSurvey')->name('get.one.survey')->middleware('permission:surveys.view');
Route::post('/survey/update', 'HomeController@updateOneSurvey')->name('update.one.survey')->middleware('permission:surveys.edit');
Route::post('/survey/delete', 'HomeController@deleteOneSurvey')->name('delete.one.survey')->middleware('permission:surveys.delete');
Route::post('/certificate/store', 'HomeController@certificateStore')->name('store.one.certificate')->middleware('permission:certificates.edit');
Route::get('/certificate/{id}', 'HomeController@getOneCertificate')->name('get.one.certificate')->middleware('permission:certificates.view');
Route::post('/certificate/update', 'HomeController@updateOneCertificate')->name('update.one.certificate')->middleware('permission:certificates.edit');
Route::post('/certificate/delete', 'HomeController@deleteOneCertificate')->name('delete.one.certificate')->middleware('permission:certificates.delete');
// Certificate categories - super-admin's list, picked from when a vessel's
// Master/Chief Engineer records a certificate of their own.
Route::get('/home/certificate-category', 'HomeController@getCertificateCategories')->name('get.certificate-categories')->middleware('permission:certificate_categories.manage');
Route::post('/certificate-category/store', 'HomeController@storeCertificateCategory')->name('store.certificate-category')->middleware('permission:certificate_categories.manage');
Route::post('/certificate-category/update', 'HomeController@updateCertificateCategory')->name('update.certificate-category')->middleware('permission:certificate_categories.manage');
Route::post('/certificate-category/delete', 'HomeController@deleteCertificateCategory')->name('delete.certificate-category')->middleware('permission:certificate_categories.delete');
// Vessel records and the trash (owner, 2026-12-13): super-admin and GM (SRD) add
// and edit vessels and use the trash; only super-admin deactivates or deletes
// a vessel. Enforced here because the menu alone does not stop a direct request.
Route::get('/vessel/add', 'HomeController@addVesselForm')->name('get.vesselAdd.form')->middleware('permission:vessels.edit');
Route::post('/vessel/store/gen-info', 'HomeController@storeVesselGenInfo')->name('store.vessel.genInfo')->middleware('permission:vessels.edit');
Route::get('/home/item', 'HomeController@getItem')->name('get.all.item');
Route::get('/home/category', 'HomeController@getCategory')->name('get.all.category')->middleware('permission:requisition_categories.view');
Route::post('/category/store', 'HomeController@storeCategory')->name('store.one.category')->middleware('permission:requisition_categories.manage');
Route::post('/category/update', 'HomeController@updateCategory')->name('update.one.category')->middleware('permission:requisition_categories.manage');
Route::post('/category/delete', 'HomeController@deleteCategory')->name('delete.one.category')->middleware('permission:requisition_categories.manage');

Route::get('/home/budget-group', 'HomeController@getBudgetGroup')->name('get.all.budget-group')->middleware('permission:budget_groups.manage');
Route::post('/budget-group/store', 'HomeController@storeBudgetGroup')->name('store.one.budget-group')->middleware('permission:budget_groups.manage');
Route::post('/budget-group/update', 'HomeController@updateBudgetGroup')->name('update.one.budget-group')->middleware('permission:budget_groups.manage');
Route::post('/budget-group/delete', 'HomeController@deleteBudgetGroup')->name('delete.one.budget-group')->middleware('permission:budget_groups.delete');
Route::get('/vessel-detail-add/{id}', 'HomeController@addVesselDetail')->name('add.vessel.detail')->middleware('permission:vessels.edit');
Route::get('/vessel-edit/{id}', 'HomeController@editVessel')->name('edit.vessel')->middleware('permission:vessels.edit');

Route::post('/item/store', 'HomeController@storeItem')->name('store.item')->middleware('permission:catalog.import');
Route::get('/item/{id}', 'HomeController@getOneItem')->name('get.one.item');
Route::post('/item/update', 'HomeController@updateOneItem')->name('update.one.item')->middleware('permission:catalog.edit');
Route::post('/item/delete', 'HomeController@deleteOneItem')->name('delete.one.item')->middleware('permission:catalog.delete');
Route::get('/get-items/{cat_id}', 'HomeController@getItemsByCat')->name('items.by.category');

//Done By Abd
Route::post('/vessel/store/particular-detail','HomeController@storeVessParticularDetail')->middleware('permission:vessels.edit');
Route::post('/vessel/store/frame-work','HomeController@storeVessFramDescription')->middleware('permission:vessels.edit');
Route::post('/vessel/store/dimension','HomeController@storeDimension')->middleware('permission:vessels.edit');
Route::post('/vessel/store/engine','HomeController@storeEngine')->middleware('permission:vessels.edit');
Route::post('/vessel/store/boiler','HomeController@storeBoiler')->middleware('permission:vessels.edit');
Route::post('/vessel/store/geninfo','HomeController@storeGeninfo')->middleware('permission:vessels.edit');
Route::post('/vessel/delete','HomeController@deleteVessel')->name('delete.vessel')->middleware('permission:vessels.delete');
Route::post('/vessel/toggle-status', 'HomeController@toggleVesselStatus')->name('vessel.toggleStatus')->middleware('permission:vessels.delete');

Route::get('/vessel-view/{vessel_id}', 'HomeController@viewVesselDetail')->name('view.vessel.detail')->middleware('permission:vessels.view');

 
Route::group(['middleware' => 'member'],function(){
	Route::post('/order/store', 'HomeController@storeOrder')->name('store.order');
	Route::get('/create/order', function () { return redirect()->route('requisition.step1'); })->name('add.new.order');
	Route::get('/home/created-orders', 'HomeController@createdOrders');

	// Step 1 is the justification form (Part A). It runs BEFORE any draft
	// exists - answering it is what creates one - so it takes no {order}.
	Route::get('/requisition/create', 'RequisitionController@createStep1')->name('requisition.step1');
	Route::post('/requisition/create', 'RequisitionController@storeStep1')->name('requisition.step1.store');
	// Step 2, the requisition's own details. Reached from step 1 for a new
	// draft, and from Back on step 3 to correct an existing one.
	Route::get('/requisition/{order}/details', 'RequisitionController@step2Details')->name('requisition.details');
	Route::post('/requisition/{order}/details', 'RequisitionController@storeDetails')->name('requisition.details.store');
	// Kept so links and bookmarks to the old /edit path still land somewhere
	// sensible rather than 404ing.
	Route::get('/requisition/{order}/edit', fn (\App\Order $order) => redirect()->route('requisition.details', $order));
	Route::get('/requisition/{order}/items', 'RequisitionController@step2')->name('requisition.step2');
	Route::post('/requisition/{order}/items', 'RequisitionController@storeStep2')->name('requisition.step2.store');
	Route::post('/requisition/{order}/items/{item}/remove', 'RequisitionController@destroyStep2Item')->name('requisition.step2.item.remove');
	Route::post('/requisition/{order}/items/{item}/qty', 'RequisitionController@updateStep2ItemQty')->name('requisition.step2.item.qty');

	// Per-item attachments. {item} is the catalog item id, matching the two
	// routes above - not order_items' own primary key.
	Route::get('/attachments/my-files', 'AttachmentController@myFiles')->name('attachments.my-files');
	Route::post('/attachments/{attachment}/delete', 'AttachmentController@destroy')->name('attachments.destroy');
	Route::get('/requisition/{order}/items/{item}/attachments', 'AttachmentController@forItem')->name('attachments.for-item');
	Route::post('/requisition/{order}/items/{item}/attachments/upload', 'AttachmentController@upload')->name('attachments.upload');
	Route::post('/requisition/{order}/items/{item}/attachments/attach', 'AttachmentController@attach')->name('attachments.attach');
	Route::post('/requisition/{order}/items/{item}/attachments/{attachment}/detach', 'AttachmentController@detach')->name('attachments.detach');
	// Part A again, for a draft that already has one - what Back from step 2
	// returns to, so the justification can be corrected without starting over.
	Route::get('/requisition/{order}/form', 'RequisitionController@form')->name('requisition.form');
	Route::post('/requisition/{order}/form', 'RequisitionController@storeForm')->name('requisition.form.store');
	Route::get('/requisition/{order}/review', 'RequisitionController@step3')->name('requisition.step3');
	Route::post('/requisition/{order}/submit', 'RequisitionController@submit')->name('requisition.submit');

	// UI only for now - no store route yet (see ServiceRequisitionController).
	Route::get('/service-requisition/create', 'ServiceRequisitionController@create')->name('service-requisition.create');
	Route::get('/service-requisition/search-equipment', 'ServiceRequisitionController@searchEquipment')->name('service-requisition.search-equipment');
	Route::get('/service-requisition/certificates', 'ServiceRequisitionController@certificatesByCategory')->name('service-requisition.certificates');
	Route::post('/service-requisition', 'ServiceRequisitionController@store')->name('service-requisition.store');
});
Route::get('/home/order', 'HomeController@getOrder')->name('get.all.order')->middleware('permission:requisitions.view');//superadmin // operator

Route::get('/order/detail/{order_id}', 'HomeController@viewOrderDetail')->name('view.order.detail')->middleware('permission:requisitions.view');
// The printable BSC form. Its columns differ per category, so it is rendered
// server-side rather than assembled from the detail page - see
// App\RequisitionPrintForm. PDF is the same layout generated to a file; Excel
// is the same figures as rows (App\Exports\OrderExport) - both share this
// controller's authorization with the on-screen print.
Route::get('/order/{order}/print', 'OrderPrintController@show')->name('order.print')->middleware('permission:requisitions.view');
Route::get('/order/{order}/export/pdf', 'OrderPrintController@pdf')->name('order.export.pdf')->middleware('permission:requisitions.view');
Route::get('/order/{order}/export/excel', 'OrderPrintController@excel')->name('order.export.excel')->middleware('permission:requisitions.view');
// Viewing/downloading one attachment - open to every approval-chain role,
// not just the ship officers who upload them, since anyone reviewing the
// requisition needs to be able to open what was attached to it.
Route::get('/attachments/{attachment}/view', 'AttachmentController@view')->name('attachments.view');
// Uploading a file into your OWN library. Deliberately outside the 'member'
// group: that middleware only admits chief-officer and second-engineer, which
// was right when the requisition wizard was the only thing uploading, but the
// SSM officer attaches procurement documents at almost every stage and the
// Master attaches the acknowledgement receipt. Nothing here is requisition-
// specific - the file is stored under the uploader's own id and recorded as
// theirs (AttachmentController::storeUploadedFile), and linking it to a
// requisition is a separate, separately-authorised step.
Route::post('/attachments/upload', 'AttachmentController@uploadToLibrary')->name('attachments.upload-to-library');
/* 
  Order Detail Shown Should be Restricted.......... do later 
*/
  /* Role Based Access/Action  */
  Route::get('/pending/requisition', 'RoleController@pendingRequisition')->middleware('permission:requisitions.view');
  Route::post('/order/approve', 'RoleController@approveRequisition');
  // Rejection is terminal and open to whoever currently holds the
  // requisition - the same rule the Approve button uses.
  Route::post('/order/reject', 'RoleController@rejectRequisition')->name('order.reject');
  // The approval form's post-submission parts: B is SRD's cross-verification,
  // required before they approve or forward; C is DGM (SSM)'s final review,
  // required before they assign. A is the ship's own part, reopened here
  // only so Master/Chief Engineer can correct it while it's on their desk -
  // see Order::canEditPartA(). See App\RequisitionForm.
  Route::post('/order/{order}/official-remarks', 'OrderOfficialRemarksController@update')->name('order.official-remarks');
  Route::post('/order/{order}/form-part/{part}', 'OrderFormPartController@store')
      ->whereIn('part', ['A', 'B', 'C'])->name('order.form-part');
  Route::get('/approved/requisition', 'RoleController@approvedRequisition')->middleware('permission:requisitions.view');

  // Service requisitions: same chain as an item requisition up to GM
  // (SRD), then it ends - there's no SSM leg. Whose turn it is is
  // enforced in the controller, as everywhere else in this app.
  Route::get('/service-requisitions', 'ServiceRequisitionApprovalController@index')->name('service-requisition.index')->middleware('permission:service_requisitions.view');
  // The four service requisition lists under the sidebar's Service Requisition dropdown.
  Route::get('/service-requisitions/pending', 'ServiceRequisitionApprovalController@pending')->name('service-requisition.pending')->middleware('permission:service_requisitions.view');
  Route::get('/service-requisitions/my-approvals', 'ServiceRequisitionApprovalController@myApprovals')->name('service-requisition.my-approvals')->middleware('permission:service_requisitions.view');
  Route::get('/service-requisitions/approved', 'ServiceRequisitionApprovalController@approved')->name('service-requisition.approved')->middleware('permission:service_requisitions.view');
  Route::get('/service-requisitions/rejected', 'ServiceRequisitionApprovalController@rejected')->name('service-requisition.rejected')->middleware('permission:service_requisitions.view');
  Route::get('/service-requisition/{id}', 'ServiceRequisitionApprovalController@show')->name('service-requisition.show')->middleware('permission:service_requisitions.view');
  Route::get('/service-requisition/{id}/print', 'ServiceRequisitionApprovalController@print')->name('service-requisition.print')->middleware('permission:service_requisitions.view');
  Route::post('/service-requisition/approve', 'ServiceRequisitionApprovalController@approve')->name('service-requisition.approve');
  Route::post('/service-requisition/delegate', 'ServiceRequisitionApprovalController@delegate')->name('service-requisition.delegate');
  Route::post('/service-requisition/reject', 'ServiceRequisitionApprovalController@reject')->name('service-requisition.reject');
  // The procurement workflow GM's delegation hands it into: Administrative
  // Approval through Delivery run by the named SRD officer, then Receipt &
  // Verification by the vessel. See App\ServiceProcurementStage.
  Route::post('/service-procurement/{serviceRequisition}/complete', 'ServiceProcurementController@completeStep')->name('service-procurement.complete');

  // Roles and what each may open (docs/role-permissions-proposal.md).
  Route::middleware('role:super-admin')->name('role-definitions.')->group(function () {
    Route::get('/home/roles', 'RoleDefinitionController@index')->name('index');
    Route::post('/home/roles', 'RoleDefinitionController@store')->name('store');
    Route::get('/home/roles/{role}', 'RoleDefinitionController@edit')->name('edit');
    Route::post('/home/roles/{role}/update', 'RoleDefinitionController@update')->name('update');
    Route::post('/home/roles/{role}/reset', 'RoleDefinitionController@reset')->name('reset');
    Route::post('/home/roles/{role}/toggle', 'RoleDefinitionController@toggle')->name('toggle');
  });

  Route::get('/home/trash', 'HomeController@allTrash')->middleware('permission:trash.use');

  Route::get('/catalog/import', 'ItemImportController@create')->name('catalog.import.form')->middleware('permission:catalog.import');
  Route::post('/catalog/import', 'ItemImportController@store')->name('catalog.import.store')->middleware('permission:catalog.import');
  Route::get('/catalog/import/sample', 'ItemImportController@sample')->name('catalog.import.sample')->middleware('permission:catalog.import');
  Route::get('/catalog/import/history', 'ItemImportController@history')->name('catalog.import.history')->middleware('permission:catalog.import');
  // "Add item manually" tab - a single catalog item by hand, no spreadsheet.
  Route::get('/catalog/import/check-article', 'ItemImportController@checkArticleNumber')->name('catalog.import.check-article')->middleware('permission:catalog.import');
  Route::post('/catalog/import/manual', 'ItemImportController@storeManual')->name('catalog.import.manual')->middleware('permission:catalog.import');

  Route::get('/catalog/browse', 'CatalogController@browse')->name('catalog.browse');
  Route::get('/catalog/browse/children/{parentId?}', 'CatalogController@children')->name('catalog.browse.children');
  Route::get('/catalog/browse/items/{groupId}', 'CatalogController@items')->name('catalog.browse.items');
  Route::get('/catalog/browse/category-items/{categoryId}', 'CatalogController@categoryItems')->name('catalog.browse.categoryItems');
  Route::get('/catalog/browse/search', 'CatalogController@search')->name('catalog.browse.search');

  // Vessel stock (ROB). Master, Chief Officer and Second Engineer, except
  // stock.update (Browse Catalog's inline edit), which is Master-only -
  // enforced in the controller, since this app has no role middleware.
  Route::get('/stock/upload', 'StockController@create')->name('stock.upload.form')->middleware('permission:stock.update');
  Route::get('/stock/template', 'StockController@template')->name('stock.template')->middleware('permission:stock.update');
  Route::post('/stock/upload', 'StockController@store')->name('stock.upload.store')->middleware('permission:stock.update');
  Route::get('/stock/history', 'StockController@history')->name('stock.history')->middleware('permission:stock.update');
  Route::post('/stock/update', 'StockController@update')->name('stock.update')->middleware('permission:stock.update');
  // "Enter manually" tab on /stock/upload - a few items by hand, no spreadsheet.
  Route::get('/stock/manual/search-items', 'StockController@searchItems')->name('stock.manual.search-items')->middleware('permission:stock.update');
  Route::post('/stock/manual', 'StockController@storeManual')->name('stock.manual.store')->middleware('permission:stock.update');

  // Read-only stock reporting - Master/Chief Engineer see their own vessel,
  // GM (SRD)/every SSM role/super-admin see any vessel. See
  // StockReportController's own doc comment for why the roles split that way.
  Route::get('/stock/report', 'StockReportController@index')->name('stock.report')->middleware('permission:stock.report');
  Route::get('/stock/report/summary', 'StockReportController@summary')->name('stock.report.summary')->middleware('permission:stock.report');
  Route::get('/stock/report/data', 'StockReportController@data')->name('stock.report.data')->middleware('permission:stock.report');
  Route::get('/stock/report/groups', 'StockReportController@groups')->name('stock.report.groups')->middleware('permission:stock.report,stock.view');

  // Current Stock (Inventory module) - "opening + received - consumed ±
  // corrections = current" per item, from the stock_movements ledger. Open
  // to any ship role (own vessel) as well as the fleet-wide roles above -
  // see App\Support\InventoryGate. groups() is shared with Stock Report,
  // the group tree doesn't differ between the two.
  Route::get('/inventory/stock', 'StockReportController@stock')->name('inventory.stock')->middleware('permission:stock.view');
  Route::get('/inventory/stock/summary', 'StockReportController@stockSummary')->name('inventory.stock.summary')->middleware('permission:stock.view');
  Route::get('/inventory/stock/data', 'StockReportController@stockData')->name('inventory.stock.data')->middleware('permission:stock.view');
  Route::get('/inventory/stock/export', 'StockReportController@stockExport')->name('inventory.stock.export')->middleware('permission:stock.view');
  Route::get('/inventory/stock/print', 'StockReportController@stockPrint')->name('inventory.stock.print')->middleware('permission:stock.view');

  // The item stock card - one item's whole movement history on one vessel.
  // Registered after the literal /inventory/stock/* routes above, so
  // {item} never swallows 'summary'/'data'/'export'/'print'. Opened from a
  // row click on Current Stock, Stock Report, Browse Catalog and the
  // Consumption Log.
  Route::get('/inventory/stock/{item}/export', 'StockReportController@stockItemExport')->name('inventory.stock.item.export')->middleware('permission:stock.view');
  Route::get('/inventory/stock/{item}/pdf', 'StockReportController@stockItemPdf')->name('inventory.stock.item.pdf')->middleware('permission:stock.view');
  Route::get('/inventory/stock/{item}', 'StockReportController@stockItem')->name('inventory.stock.item')->middleware('permission:stock.view');

  // Movements & consumption report - fleet-level view of the same ledger,
  // summed across every vessel when a fleet-wide viewer doesn't narrow to
  // one (see App\Support\InventoryGate::resolveOptionalVesselId()). Also
  // carries the requisition-to-consumption trace.
  Route::get('/inventory/movements', 'StockMovementsReportController@index')->name('inventory.movements')->middleware('permission:stock.view');
  Route::get('/inventory/movements/data', 'StockMovementsReportController@data')->name('inventory.movements.data')->middleware('permission:stock.view');
  Route::get('/inventory/movements/summary', 'StockMovementsReportController@summary')->name('inventory.movements.summary')->middleware('permission:stock.view');
  Route::get('/inventory/movements/export', 'StockMovementsReportController@export')->name('inventory.movements.export')->middleware('permission:stock.view');
  Route::get('/inventory/movements/pdf', 'StockMovementsReportController@pdf')->name('inventory.movements.pdf')->middleware('permission:stock.view');
  Route::get('/inventory/movements/requisition-search', 'StockMovementsReportController@requisitionSearch')->name('inventory.movements.requisition-search')->middleware('permission:stock.view');
  Route::get('/inventory/movements/requisition-trace', 'StockMovementsReportController@requisitionTrace')->name('inventory.movements.requisition-trace')->middleware('permission:stock.view');

  // Stock consumption. Write access (create/search-items/store) is
  // chief-officer/second-engineer only - enforced in the controller, same
  // pattern as the Master-only stock routes just above. index() (the
  // read-only log) is open to every ship role on that vessel.
  Route::get('/stock/consumption', 'StockConsumptionController@index')->name('stock-consumption.index')->middleware('permission:consumption.view');
  Route::get('/stock/consumption/create', 'StockConsumptionController@create')->name('stock-consumption.create')->middleware('permission:consumption.log');
  Route::get('/stock/consumption/search-items', 'StockConsumptionController@searchItems')->name('stock-consumption.search-items')->middleware('permission:consumption.log');
  Route::post('/stock/consumption', 'StockConsumptionController@store')->name('stock-consumption.store')->middleware('permission:consumption.log');

  // Equipment & Maker List (per vessel). Master/Chief Engineer only for the
  // write routes - enforced in the controller, same pattern as the stock
  // routes above. search() is what the service requisition picker below
  // reads from, and is open to whoever can raise a service requisition.
  Route::get('/vessel/equipment', 'EquipmentController@index')->name('equipment.index')->middleware('permission:equipment.view');
  Route::post('/vessel/equipment/store', 'EquipmentController@store')->name('equipment.store')->middleware('permission:equipment.edit');
  Route::post('/vessel/equipment/update', 'EquipmentController@update')->name('equipment.update')->middleware('permission:equipment.edit');
  Route::post('/vessel/equipment/delete', 'EquipmentController@destroy')->name('equipment.delete')->middleware('permission:equipment.delete');
  Route::get('/vessel/equipment/template', 'EquipmentController@template')->name('equipment.template')->middleware('permission:equipment.view');
  Route::post('/vessel/equipment/upload', 'EquipmentController@upload')->name('equipment.upload')->middleware('permission:equipment.edit');

  // PMS (planned maintenance) - step 1: master data, the per-vessel
  // component tree and running-hour readings. Who can do what is enforced in
  // the controllers (see Concerns\PmsAccess), same as the rest of this app.
  Route::get('/pms', 'PmsDashboardController@index')->name('pms.dashboard')->middleware('permission:pms.view');
  Route::get('/pms/components', 'PmsComponentController@index')->name('pms.components.index')->middleware('permission:pms.view');
  Route::get('/pms/components/import', 'PmsComponentImportController@create')->name('pms.components.import')->middleware('permission:pms.edit');
  Route::get('/pms/components/import/template', 'PmsComponentImportController@template')->name('pms.components.import.template')->middleware('permission:pms.view');
  Route::post('/pms/components/import', 'PmsComponentImportController@upload')->name('pms.components.import.upload')->middleware('permission:pms.edit');
  Route::get('/pms/components/import/{token}', 'PmsComponentImportController@preview')->whereUuid('token')->name('pms.components.import.preview')->middleware('permission:pms.edit');
  Route::post('/pms/components/import/{token}/confirm', 'PmsComponentImportController@confirm')->whereUuid('token')->name('pms.components.import.confirm')->middleware('permission:pms.edit');
  Route::post('/pms/components', 'PmsComponentController@store')->name('pms.components.store')->middleware('permission:pms.edit');
  Route::post('/pms/components/{component}/update', 'PmsComponentController@update')->name('pms.components.update')->middleware('permission:pms.edit');
  Route::post('/pms/components/{component}/delete', 'PmsComponentController@destroy')->name('pms.components.delete')->middleware('permission:pms.delete');
  Route::get('/pms/components/{component}/readings', 'PmsCounterReadingController@index')->name('pms.readings.index')->middleware('permission:pms.view');
  Route::post('/pms/components/{component}/readings', 'PmsCounterReadingController@store')->name('pms.readings.store')->middleware('permission:pms.edit');
  Route::post('/pms/readings/{reading}/delete', 'PmsCounterReadingController@destroy')->name('pms.readings.delete')->middleware('permission:pms.delete');
  Route::get('/pms/counters', 'PmsCounterController@index')->name('pms.counters.index')->middleware('permission:pms.view');
  Route::post('/pms/counters', 'PmsCounterController@store')->name('pms.counters.store')->middleware('permission:pms.edit');
  Route::get('/pms/master/{type}', 'PmsMasterDataController@index')->name('pms.master.index')->middleware('permission:pms.lists');
  Route::post('/pms/master/{type}', 'PmsMasterDataController@store')->name('pms.master.store')->middleware('permission:pms.lists');
  Route::post('/pms/master/{type}/{id}/update', 'PmsMasterDataController@update')->whereNumber('id')->name('pms.master.update')->middleware('permission:pms.lists');
  Route::post('/pms/master/{type}/{id}/delete', 'PmsMasterDataController@destroy')->whereNumber('id')->name('pms.master.delete')->middleware('permission:pms.lists');
  Route::get('/pms/jobs', 'PmsJobController@index')->name('pms.jobs.index')->middleware('permission:pms.view');
  Route::get('/pms/reports', fn () => redirect()->route('pms.reports.overview'))->name('pms.reports.index')->middleware('permission:pms.view');
  Route::get('/pms/reports/overview', 'PmsReportController@overview')->name('pms.reports.overview')->middleware('permission:pms.view');
  Route::get('/pms/reports/overdue', 'PmsReportController@overdue')->name('pms.reports.overdue')->middleware('permission:pms.view');
  Route::get('/pms/reports/history', 'PmsReportController@history')->name('pms.reports.history')->middleware('permission:pms.view');
  Route::get('/pms/jobs/data', 'PmsJobController@data')->name('pms.jobs.data')->middleware('permission:pms.view');
  Route::get('/pms/jobs/export', 'PmsJobController@export')->name('pms.jobs.export')->middleware('permission:pms.view');
  Route::get('/pms/jobs/{job}', 'PmsJobController@show')->whereUuid('job')->name('pms.jobs.show')->middleware('permission:pms.view');
  Route::post('/pms/jobs/{job}/complete', 'PmsJobController@complete')->whereUuid('job')->name('pms.jobs.complete')->middleware('permission:pms.edit');
  Route::post('/pms/jobs/{job}/reschedule', 'PmsJobController@reschedule')->whereUuid('job')->name('pms.jobs.reschedule')->middleware('permission:pms.edit');
  Route::post('/pms/jobs/{job}/approve', 'PmsJobController@approve')->whereUuid('job')->name('pms.jobs.approve')->middleware('permission:pms.approve');
  Route::post('/pms/components/{component}/job-definitions', 'PmsJobDefinitionController@store')->name('pms.job-definitions.store')->middleware('permission:pms.edit');
  Route::get('/pms/job-definitions/{definition}', 'PmsJobDefinitionController@show')->name('pms.job-definitions.show')->middleware('permission:pms.view');
  Route::post('/pms/job-definitions/{definition}/update', 'PmsJobDefinitionController@update')->name('pms.job-definitions.update')->middleware('permission:pms.edit');
  Route::get('/pms/parts', 'PmsRequiredPartController@index')->name('pms.parts.index')->middleware('permission:pms.view');
  Route::get('/pms/parts/search-items', 'PmsRequiredPartController@searchItems')->name('pms.parts.search-items')->middleware('permission:pms.view');
  Route::get('/pms/jobs/{job}/stock-items', 'PmsRequiredPartController@stockItems')->whereUuid('job')->name('pms.jobs.stock-items')->middleware('permission:pms.view');
  Route::post('/pms/jobs/{job}/parts', 'PmsRequiredPartController@store')->whereUuid('job')->name('pms.jobs.parts.store')->middleware('permission:pms.edit');
  Route::post('/pms/jobs/{job}/requisition', 'PmsRequiredPartController@requisition')->whereUuid('job')->name('pms.jobs.requisition')->middleware('permission:pms.view');
  Route::post('/pms/parts/{part}/update', 'PmsRequiredPartController@update')->whereNumber('part')->name('pms.parts.update')->middleware('permission:pms.edit');
  Route::post('/pms/parts/{part}/delete', 'PmsRequiredPartController@destroy')->whereNumber('part')->name('pms.parts.delete')->middleware('permission:pms.delete');
  Route::post('/pms/parts/{part}/remove-from-requisition', 'PmsRequiredPartController@removeFromRequisition')->whereNumber('part')->name('pms.parts.remove-from-requisition')->middleware('permission:pms.view');

  Route::get('/ports/search', 'PortController@search')->name('ports.search');

  Route::get('/home/user', 'HomeController@getUser')->middleware('permission:users.view');
  Route::post('/user/store', 'HomeController@storeUser');
  Route::post('/user/delete', 'HomeController@deleteUser');
  Route::get('/user/{id}', 'HomeController@getOneUser')->middleware('permission:users.view');
  Route::post('/user/update', 'HomeController@updateOneUser')->middleware('permission:users.view');
  Route::post('/item-qty/update', 'HomeController@addDelQty');
  Route::post('/single-qty/update', 'HomeController@addsingleDelQty');

  Route::post('/search/order', 'HomeController@searchOrder')->middleware('permission:requisitions.view');
  Route::get('/profile','HomeController@getProfile');
  Route::post('/change/password','HomeController@changePassword');
  Route::post('/change/file','HomeController@changeFile');
  Route::get('/delivered/requisition','HomeController@deliverReqForAll')->middleware('permission:requisitions.view');
  Route::get('/received/requisition','HomeController@rcvReqForAll')->middleware('permission:requisitions.view');
  Route::get('/rejected/requisition','RoleController@rejectedRequisition')->name('rejected.requisition')->middleware('permission:requisitions.view');
  // Master/Chief Engineer's own approval history - where the "Approve" click
  // redirects them, separate from the vessel-wide lifecycle pages above.
  Route::get('/my/approvals','RoleController@myApprovals')->name('my.approvals')->middleware('permission:requisitions.view');
  
  Route::post('/restore','HomeController@restore')->middleware('permission:trash.use');
  
  Route::post('/permanent-delete','HomeController@permanentDelete')->middleware('permission:trash.delete');
  Route::post('/search/survey','HomeController@searchSurvey')->middleware('permission:surveys.view');
  Route::post('/search/certificate','HomeController@searchCertificate')->middleware('permission:certificates.view');

  Route::post('/order/forward','RoleController@forwardToAgm');
  Route::post('/order/assign','RoleController@assignToSsm')->name('order.assign.ssm');

  // SSM procurement workflow - the stages between DGM (SSM) assigning a
  // requisition and it being Closed. Delivery and Receipt & Verification are
  // not here: they're the existing approve action (see ProcurementController).
  Route::post('/procurement/{order}/complete','ProcurementController@completeStep')->name('procurement.complete');

  // Route::get('/home/deliver/order', 'HomeController@deliverReq');
