<?php
namespace App\Http\Controllers;
use App\Support\Access;
use App\Boiler;
use App\BudgetGroup;
use App\Category;
use App\Certificate;
use App\CertificateCategory;
use App\Dimension;
use App\Engine;
use App\FrameworkDescription;
use App\Http\Controllers\Concerns\PaginatesRequisitionLists;
use App\Http\Controllers\RoleController;
use App\Http\Requests\BoilerValidate;
use App\Http\Requests\BudgetGroupFormValidate;
use App\Http\Requests\CategoryFormValidate;
use App\Http\Requests\CertificateEditFormVal;
use App\Http\Requests\CertificateFormValidate;
use App\Http\Requests\CertificateCategoryFormValidate;
use App\Http\Requests\DimensionValidate;
use App\Http\Requests\EngineValidate;
use App\Http\Requests\ItemFormValidate;
use App\Http\Requests\OrderFormValidate;
use App\Http\Requests\SurveyFormValidate;
use App\Http\Requests\UserFormVal;
use App\Http\Requests\VesselFrameworkAndDescriptionValidate;
use App\Http\Requests\VesselGenInfoValidate;
use App\Http\Requests\VesselParticularDetailValidate;
use App\Http\Requests\updateUserFormVal;
use App\Item;
use App\Order;
use App\OrderApproval;
use App\OrderItem;
use App\Role;
use App\Services\StockService;
use App\VesselSurvey;
use App\VesselCertificate;
use App\Survey;
use App\User;
use App\Vessel;
use App\VesselParticular;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
class HomeController extends Controller
{
  use PaginatesRequisitionLists;

  public function __construct()
  {
    $this->middleware('auth');
  }
  /**
   * The count cards for a role made on the Roles page, per kind it may view.
   * Each card opens the list it was counted from.
   *
   * @return array<string, array<string, array{0: int, 1: string}>>
   */
  private function roleHomeCounts(): array
  {
    $ship = $this->isPinnedToVessel();
    $counts = [];
    if (app(Access::class)->allows('requisitions.view')) {
      $orders = fn (string $status) => $ship
        ? app(RoleController::class)->shipTrackingScope($status === 'rejected')
        : Order::where('ord_status', true);
      foreach (Order::OVERVIEW_STATUSES as $status) {
        $counts['Item Requisition'][$status] = [
          $orders($status)->overviewStatus($status)->count(),
          $ship ? url("/{$status}/requisition") : route('get.all.order', ['status' => $status]),
        ];
      }
    }
    if (app(Access::class)->allows('service_requisitions.view')) {
      $service = app(ServiceRequisitionApprovalController::class);
      foreach (Order::OVERVIEW_STATUSES as $status) {
        $counts['Service Requisition'][$status] = [
          $service->visible(\App\ServiceRequisition::where('is_submitted', true))->overviewStatus($status)->count(),
          route('service-requisition.index', ['status' => $status]),
        ];
      }
    }

    return $counts;
  }

  public function index()
  {
    // A role made on the Roles page has no approval queue, so it lands on links
    // to the pages it may open rather than on a built-in role's dashboard.
    if (app(Access::class)->isCustom(auth()->user())) {
      return view('layouts.role-home', ['counts' => $this->roleHomeCounts()]);
    }

    if(!empty(auth()->user()->role->role && auth()->user()->role->user_type=='ship')){
      if(in_array(auth()->user()->role->role, ['second-engineer', 'chief-officer', 'chief-engineer', 'master'])){
        // A real dashboard, landing on login instead of bouncing straight to
        // Pending: their own vessel's requisition activity, catalog size, and
        // a low-stock count - never another vessel's data.
        $vesselId = auth()->user()->role->vessel_id;

        // Same scope RoleController@pendingRequisition/approvedRequisition
        // actually query - a stat card whose number disagrees with the list
        // it links to is worse than not showing a count at all. Chief
        // Officer/Second Engineer see only what they raised; Chief Engineer
        // sees the engine room's; Master sees the whole vessel (they close
        // the loop on every delivery regardless of origin).
        $scoped = fn () => app(RoleController::class)->shipTrackingScope();

        $stats = [
          'in_progress' => $scoped()->whereNotIn('status', ['delivered', 'received', 'rejected'])->count(),
          'delivered' => $scoped()->where('status', 'delivered')->count(),
          'received' => $scoped()->where('status', 'received')->count(),
          'rejected' => app(RoleController::class)->shipTrackingScope(true)->count(),
          'items' => DB::table('vessel_items')->where('vessel_id', $vesselId)->count(),
          'low_stock' => DB::table('vessel_items')->where('vessel_id', $vesselId)
            ->whereNotNull('min_qty')->whereColumn('stock_qty', '<=', 'min_qty')->count(),
        ];

        // Just a glance, not the full history - the dedicated Pending/
        // Approved/Received pages (and /home/order for shore roles) already
        // cover seeing everything; this dashboard card is the 5 most recent.
        $orders = Order::where('vessel_id', $vesselId)
          ->where('ord_status', true)
          // So currentStageLabel()'s Partly Received check doesn't run a
          // fresh query per row.
          ->with('orderItems:id,order_id,item_qty,del_item_qty,rcv_item_qty')
          ->orderBy('created_at', 'desc')
          ->take(5)
          ->get();

        $drafts = Order::where('status', 'draft')
          ->where('created_by', auth()->user()->id)
          ->orderBy('created_at', 'desc')
          ->get();

        // Every ship role follows service requisitions too (Pending / Approved /
        // Rejected under the Service Requisition menu), so the dashboard gets
        // its own labelled row of them next to the item ones.
        $serviceStats = app(ServiceRequisitionApprovalController::class)->stats();

        $listTitle = 'Latest 5 Requisitions';
        // A glance, not a worked list - no DataTables search/sort/paging
        // chrome, same as the Drafts table right above it.
        $plainOrders = true;

        return view('layouts.ship-home', compact('orders', 'drafts', 'stats', 'serviceStats', 'listTitle', 'plainOrders'));
      }elseif(app(Access::class)->allows('requisitions.view')){
        return redirect('/pending/requisition');
      }else{
        return view('layouts.role-home');
      }
    }
    elseif(!empty(auth()->user()->role->role && auth()->user()->role->user_type=='ssm')){
      // A real landing dashboard instead of a bare redirect - stat cards for
      // Pending/My Approvals/Approved/Received (one per SSM sidebar item).
      // No list underneath (see partials.requisition-stat-cards and the
      // @unless(isset($stats)) guard on layouts/order.blade.php's list) -
      // items/categories/vessels are still needed because that view's
      // (now-hidden) filter form references them.
      $stats = $this->requisitionDashboardStats();
      $items = Item::orderBy('created_at', 'desc')->where('status', true)->get();
      $categories = Category::orderBy('created_at', 'desc')->where('status', true)->get();

      return view('layouts.order', compact('items', 'categories', 'stats') + $this->fleetOverviewData());
    }
    // GM (SRD)'s four named delegates: each reviews only what GM actually
    // delegated to them (RoleController::pendingRequisition()'s dgm-srd/
    // agm-srd/am-srd/superintendent-srd branches), so their job is the same
    // shape as an SSM officer's - a personal queue, not fleet
    // administration. Same stats-only dashboard as SSM, not the certificate/
    // survey/vessel matrix GM (SRD) and super-admin get below.
    elseif(in_array(auth()->user()->role->role, ['dgm-srd', 'agm-srd', 'am-srd', 'superintendent-srd'], true)){
      $stats = $this->requisitionDashboardStats();
      $serviceStats = app(ServiceRequisitionApprovalController::class)->stats();
      $items = Item::orderBy('created_at', 'desc')->where('status', true)->get();
      $categories = Category::orderBy('created_at', 'desc')->where('status', true)->get();

      return view('layouts.order', compact('items', 'categories', 'stats', 'serviceStats') + $this->fleetOverviewData());
    }
    elseif(!empty(auth()->user()->role->role && auth()->user()->role->user_type=='srd')||!empty(auth()->user()->role->role && auth()->user()->role->role=='super-admin')){
      $certificates=Certificate::orderBy('created_at','desc')->where('status',true)->get();

      // GM (SRD) is the only remaining srd-family role reaching this branch
      // with a personal seat in the approval chain - Technical/Marine
      // Superintendent sit alongside the chain rather than in it (see
      // Order::hasPendingActionFor), and super-admin isn't part of it at
      // all, so neither gets the requisition stat cards. GM's four
      // delegates are handled above, before this branch.
      $stats = auth()->user()->role->role === 'gm-srd' ? $this->requisitionDashboardStats() : null;
      $serviceStats = auth()->user()->role->role === 'gm-srd' ? app(ServiceRequisitionApprovalController::class)->stats() : null;

      // Super-admin's overview: item and service requisitions side by side,
      // fleet-wide, split Pending / Delivered / Received / Rejected. Each card
      // links to the list filtered to exactly what it counts.
      $overview = null;
      if (auth()->user()->role->role === 'super-admin') {
        $overview = [];
        foreach (Order::OVERVIEW_STATUSES as $status) {
          $overview['item'][$status] = Order::where('ord_status', true)->overviewStatus($status)->count();
          $overview['service'][$status] = \App\ServiceRequisition::overviewStatus($status)->count();
        }
      }

      return view('home', compact('certificates','stats','serviceStats','overview') + $this->fleetOverviewData());
    }

    // Nothing above claimed this account (a role with no department). Say so
    // rather than returning nothing, which the browser shows as a blank page.
    abort(403, 'This account has no user type set. Ask an administrator to edit the user and choose Ship, SSM or SRD.');
  }

  /**
   * The fleet overview every shore SRD/SSM dashboard shows (Fleet cards,
   * Validity of Certificates, Survey Report - partials.fleet-overview).
   * The partial shows each part only to roles that may open its page, so
   * nobody gets a card that 403s.
   */
  private function fleetOverviewData(): array
  {
    $vessels = Vessel::orderBy('created_at', 'desc')->where('status', true)->get();

    return [
      'vessels' => $vessels,
      'surveys' => Survey::with('vesselSurveys')->where('status', true)->orderBy('name', 'asc')->get(),
      // Vessel summary + per-category expansion, built from each vessel's
      // own certificates rather than the legacy fixed certificate-type list
      // (see App\CertificateValidityReport for why that grid no longer fits).
      'certificateReport' => \App\CertificateValidityReport::forVessels($vessels),
    ];
  }

  /**
   * Requisition dashboard stat cards - Pending My Action/My Approvals/
   * Approved/Received - for any role with a personal queue in the approval
   * chain (GM (SRD); DGM/AGM/AM (SSM)). Every count is read off the SAME
   * view instances RoleController itself builds for those destination pages
   * (->getData()['orders']->count()), not a hand-rolled copy of their
   * per-role branching queries - so a card's number can never drift from
   * the list it links to, the exact failure mode already called out for
   * the ship dashboard above. The Item/Category/Vessel queries those
   * methods also run are cheap and re-run a few times over here; trivial
   * cost for that guarantee.
   */
  private function requisitionDashboardStats(): array
  {
    // withoutLookups(): these lists are only counted here, so skip the
    // Item/Category/Vessel catalog loads each one does for its view.
    $roleController = app(RoleController::class)->withoutLookups();

    // The lists are paginators now; a page's ->count() is its row count, so
    // read the total (a plain collection - a role with no queue - just counts).
    $total = fn ($orders) => $orders instanceof \Illuminate\Pagination\LengthAwarePaginator ? $orders->total() : $orders->count();

    return [
      'pending_action' => $total($roleController->pendingRequisition()->getData()['orders']),
      'my_approvals' => $total($roleController->myApprovals()->getData()['orders']),
      'approved' => $total($roleController->approvedRequisition()->getData()['orders']),
      // Fleet-wide, not per-officer - matches what /received/requisition
      // itself shows the shore side (HomeController@rcvReqForAll).
      'received' => Order::where('ord_status', true)->where('status', 'received')->count(),
    ];
  }
  /**
   * Certificates and surveys are reached two ways: office roles work on the
   * whole fleet, ship roles only on their OWN vessel. Which roles may open them
   * at all is the routes' `permission:` rule; this is the vessel half of it.
   */
  private function isPinnedToVessel(): bool
  {
    return (auth()->user()->role->user_type ?? null) === 'ship';
  }

  /** A ship user with no vessel has no records to be shown, so refuse rather than fall through to the fleet. */
  private function refuseShipUserWithoutVessel(): void
  {
    abort_if($this->isPinnedToVessel() && empty(auth()->user()->role->vessel_id), 403);
  }

  public function getSurvey()
  {
    $this->refuseShipUserWithoutVessel();

    $surveys = Survey::orderBy('created_at', 'desc')->where('status', true)->get();

    if ($this->isPinnedToVessel()) {
      $vessel_surveys = VesselSurvey::where('status', true)
        ->where('vessel_id', auth()->user()->role->vessel_id)
        ->orderBy('created_at', 'desc')->get();

      return view('layouts.survey', [
        'vessel_surveys' => $vessel_surveys, 'surveys' => $surveys,
        'vessels' => null, 'lockedVessel' => auth()->user()->role->vessel,
      ]);
    }

    $vessels = Vessel::orderBy('created_at', 'desc')->where('status', true)->get();
    $vessel_surveys = VesselSurvey::orderBy('created_at', 'desc')->where('status', true)->get();

    return view('layouts.survey', compact('vessel_surveys', 'vessels', 'surveys'))->with('lockedVessel', null);
  }
  public function storeSurvey(SurveyFormValidate $request)
  {
    $this->refuseShipUserWithoutVessel();

    $survey=new VesselSurvey;
    $survey->survey_id=$request->Survey_Name;
    $survey->society_name=$request->Survey_Society;
    $survey->survey_date=$request->Survey_Date;
    $survey->survey_exp_date=$request->Survey_Expire_Date;
    // A vessel's own Master/Chief Engineer can only ever record a survey
    // against their own vessel - the posted Vessel_Name is trusted only from
    // the fleet-wide admin roles, who can genuinely pick any vessel.
    $survey->vessel_id=$this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $request->Vessel_Name;
    $survey->created_by=auth()->user()->id;
    $survey->save();
    $newsurvey=VesselSurvey::with('vessel')->with('Survey')->where('id',$survey->id)->first();
    $data ="New Vessel Survey has been added successfully.";
    return array($data,$newsurvey);
        // return view('layouts.survey');
  }
  public function getOneSurvey($id)
  {
    $this->refuseShipUserWithoutVessel();

    $survey=VesselSurvey::with('vessel')->with('survey')->where('id',$id)->first();

    if ($this->isPinnedToVessel() && (! $survey || $survey->vessel_id != auth()->user()->role->vessel_id)) {
      abort(404);
    }

    return $survey;
  }
  public function updateOneSurvey(SurveyFormValidate $request)
  {
    $this->refuseShipUserWithoutVessel();

    $survey=VesselSurvey::findOrFail($request->survey_Id);

    if ($this->isPinnedToVessel() && $survey->vessel_id != auth()->user()->role->vessel_id) {
      abort(403, 'This survey belongs to a different vessel.');
    }

    $survey->survey_id=$request->Survey_Name;
    $survey->vessel_id=$this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $request->Vessel_Name;
    $survey->society_name=$request->Survey_Society;
    $survey->survey_date=$request->Survey_Date;
    $survey->survey_exp_date=$request->Survey_Expire_Date;
    $survey->updated_by=auth()->user()->id;
    $survey->update();
    $newsurvey=VesselSurvey::with('vessel')->with('survey')->where('id',$survey->id)->first();
    $data ="Requested vessel Survey has been updated Successfully.";
    return array($data,$newsurvey);
  }
  public function deleteOneSurvey(Request $request)
  {
    $this->refuseShipUserWithoutVessel();

    $survey =VesselSurvey::findOrFail($request->id);

    if ($this->isPinnedToVessel() && $survey->vessel_id != auth()->user()->role->vessel_id) {
      abort(403, 'This survey belongs to a different vessel.');
    }

    $survey->status=false; 
    $survey->update(); 
    $data ="Requested Vessel Survey has been deleted successfully!";
    return array($data);
  }
  public function getCertificates()
  {
    $this->refuseShipUserWithoutVessel();

    // The list Master/Chief Engineer choose from when recording a
    // certificate. Maintained on its own Admin page - see
    // getCertificateCategories below.
    $categories = CertificateCategory::where('status', true)->orderBy('name')->get();

    if ($this->isPinnedToVessel()) {
      $vessel_certificates = VesselCertificate::with('category')->where('status', true)
        ->where('vessel_id', auth()->user()->role->vessel_id)
        ->orderBy('created_at', 'desc')->get();

      return view('layouts.certificate', [
        'categories' => $categories, 'vessel_certificates' => $vessel_certificates,
        'vessels' => null, 'lockedVessel' => auth()->user()->role->vessel,
      ]);
    }

    $vessels = Vessel::orderBy('created_at', 'desc')->where('status', true)->get();
    $vessel_certificates = VesselCertificate::with('category')->orderBy('created_at', 'desc')->where('status', true)->get();

    return view('layouts.certificate', compact('categories', 'vessels', 'vessel_certificates'))
      ->with('lockedVessel', null);
  }
  public function certificateStore(CertificateFormValidate $request)
  {
    $this->refuseShipUserWithoutVessel();

    $certificate=new VesselCertificate; 
    $certificate->title=trim($request->title);
    $certificate->category_id=$request->category_id;
    $certificate->vessel_id=$this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $request->Vessel_Name;
    $certificate->issue_auth=$request->Issuing_Authority;
    $certificate->issue_date=$request->Issue_Date;
    $certificate->is_permanent=$request->boolean('is_permanent');
    // Permanent means nothing else here applies - forced blank server-side
    // regardless of what a hand-rolled POST tries to sneak past the form's
    // own JS, which already does the same hiding/clearing client-side.
    $certificate->validity_years=$certificate->is_permanent ? null : $request->validity_years;
    $certificate->exp_date=$this->expiryDateFor($request, $certificate->is_permanent);
    $certificate->created_by=auth()->user()->id;
    if($request->hasFile('Certificate_Copy')){
     // Random name, extension from the content (Checkpoint 7).
     $name = \App\Support\Files\SafeUpload::storePublic($request->Certificate_Copy, 'cert_copy', ['application/pdf'], 'Certificate_Copy');
     $certificate->cert_copy=$name;
   }
   $certificate->save();
   if ($certificate->cert_copy) {
     $this->recordCertificateCopy($certificate, $certificate->cert_copy);
   }
   $newcertificate=VesselCertificate::with('vessel')->with('category')->where('id',$certificate->id)->first();
   $data ="New Vessel Certificate has been added successfully.";
   return array($data,$newcertificate,url('/'));
 }

 public function getOneCertificate($id)
 {
  $this->refuseShipUserWithoutVessel();

  $vessel_certificate = VesselCertificate::with('vessel')->with('category')->where('id', $id)->first();

  if ($this->isPinnedToVessel() && (! $vessel_certificate || $vessel_certificate->vessel_id != auth()->user()->role->vessel_id)) {
    abort(404);
  }

  // PD-62: every copy, newest first, so earlier ones can still be opened.
  // The current one is the certificate's own copy.
  $copies = $vessel_certificate
    ? \Illuminate\Support\Facades\DB::table('vessel_certificate_copies')->where('vessel_certificate_id', $vessel_certificate->id)
        ->orderByRaw('uploaded_at IS NULL')->orderByDesc('uploaded_at')->orderByDesc('id')->get(['path', 'uploaded_at'])
        ->map(function ($copy) use ($vessel_certificate) { $copy->current = $copy->path === $vessel_certificate->cert_copy; return $copy; })
    : collect();

  return array($vessel_certificate, url('/'), $copies);
}

/**
 * PD-62: records $path as a copy of $certificate. A copy uploaded before
 * the history began is added first, with no uploader, so it is listed too.
 *
 * Each record is an immutable historical record (it travels between
 * servers, config/sync.php): written once, with who uploaded it, when, and
 * the file's checksum and size, and never changed. Which copy is current
 * is the certificate's own cert_copy; replaced_at is no longer written.
 */
private function recordCertificateCopy(VesselCertificate $certificate, string $path, ?string $previous = null): void
{
  $copies = \Illuminate\Support\Facades\DB::table('vessel_certificate_copies');
  $now = now();
  $listed = fn (string $p) => (clone $copies)->where('vessel_certificate_id', $certificate->id)->where('path', $p)->exists();

  if ($previous && $previous !== $path && ! $listed($previous)) {
    (clone $copies)->insert([
      'vessel_certificate_id' => $certificate->id, 'path' => $previous, 'uploaded_by' => null, 'uploaded_at' => null,
      'created_at' => $now, 'updated_at' => $now,
    ] + $this->certificateFileFacts($previous));
  }

  if (! $listed($path)) {
    (clone $copies)->insert([
      'vessel_certificate_id' => $certificate->id, 'path' => $path, 'uploaded_by' => auth()->id(), 'uploaded_at' => $now,
      'created_at' => $now, 'updated_at' => $now,
    ] + $this->certificateFileFacts($path));
  }
}

/** The stored file's checksum and size, so every server can check its copy. */
private function certificateFileFacts(string $path): array
{
  $file = rtrim((string) config('filesystems.disks.public_images.root'), '/\\').DIRECTORY_SEPARATOR.$path;

  return is_file($file)
    ? ['sha256' => hash_file('sha256', $file), 'file_size' => filesize($file)]
    : ['sha256' => null, 'file_size' => null];
}
public function updateOneCertificate(CertificateEditFormVal $request)
{
  $this->refuseShipUserWithoutVessel();

  $certificate= VesselCertificate::findOrFail($request->Cert_Id);

  if ($this->isPinnedToVessel() && $certificate->vessel_id != auth()->user()->role->vessel_id) {
    abort(403, 'This certificate belongs to a different vessel.');
  }

  $certificate->title=trim($request->title);
  $certificate->category_id=$request->category_id;
  $certificate->issue_auth=$request->Issuing_Authority;
  $certificate->issue_date=$request->Issue_Date;
  $certificate->is_permanent=$request->boolean('is_permanent');
  $certificate->validity_years=$certificate->is_permanent ? null : $request->validity_years;
  $certificate->exp_date=$this->expiryDateFor($request, $certificate->is_permanent);
  $certificate->vessel_id=$this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $request->Vessel_Name;
  $newCopy = null;
  if($request->hasFile('Certificate_Copy')){
   // PD-62 (approved 2026-11-23): the previous copy is kept, not deleted;
   // every copy is listed in vessel_certificate_copies.
   // Random name, extension from the content (Checkpoint 7).
   $newCopy = \App\Support\Files\SafeUpload::storePublic($request->Certificate_Copy, 'cert_copy', ['application/pdf'], 'Certificate_Copy');
 }
 $previousCopy = $certificate->cert_copy;
 if ($newCopy !== null) {
   $certificate->cert_copy=$newCopy;
 }
 $certificate->updated_by=auth()->user()->id;
 $certificate->update();
 if ($newCopy !== null) {
   $this->recordCertificateCopy($certificate, $newCopy, $previousCopy);
 }
 $newcertificate=VesselCertificate::with('vessel')->with('category')->where('id',$certificate->id)->first();
 $data ="Requested Vessel Certificate has been updated successfully.";
 return array($data,$newcertificate,url('/'));
}
public function deleteOneCertificate(Request $request)
{
  $this->refuseShipUserWithoutVessel();

  $certificate =VesselCertificate::findOrFail($request->id);

  if ($this->isPinnedToVessel() && $certificate->vessel_id != auth()->user()->role->vessel_id) {
    abort(403, 'This certificate belongs to a different vessel.');
  }

  // \File::delete('images/cert_copy/' . basename($certificate->cert_copy));
  $certificate->status = false; 
  $certificate->update(); 
  $data ="Requested Vessel Certificate has been deleted successfully!";
  return array($data);
}

/**
 * When a certificate expires: Issue Date plus however many years it runs
 * for. A permanent certificate has no expiry at all.
 *
 * An explicitly supplied date still wins - the form pre-fills this same
 * calculation but leaves it editable, because a real certificate's expiry
 * isn't always exactly issue + N years (this fleet's own TEC-04 checklist
 * has several: a 5-yearly Certificate of Class issued 07-May-2026 expiring
 * 21-May-2029, for one).
 */
private function expiryDateFor(Request $request, bool $isPermanent): ?string
{
  if ($isPermanent) {
    return null;
  }

  if ($request->filled('Certificate_Expire_Date')) {
    return $request->Certificate_Expire_Date;
  }

  if (! $request->filled('Issue_Date') || ! $request->filled('validity_years')) {
    return null;
  }

  return Carbon::parse($request->Issue_Date)->addYears((int) $request->validity_years)->toDateString();
}

/**
 * Certificate CATEGORY management - the sections of the TEC-04 Certificate
 * Checklist that each vessel's certificates are filed under. One fleet-wide
 * list: an edit applies to every vessel.
 */
public function getCertificateCategories()
{
  $this->refuseShipUserWithoutVessel();

  $categories = CertificateCategory::where('status', true)->orderBy('name')->get();

  return view('layouts.certificate-category', compact('categories'));
}

public function storeCertificateCategory(CertificateCategoryFormValidate $request)
{
  $this->refuseShipUserWithoutVessel();

  $category = new CertificateCategory;
  $category->name = trim($request->name);
  $category->status = true;
  $category->created_by = auth()->user()->id;
  $category->save();

  return response()->json(['message' => 'Category "'.$category->name.'" added.', 'category' => $category]);
}

public function updateCertificateCategory(CertificateCategoryFormValidate $request)
{
  $this->refuseShipUserWithoutVessel();

  $category = CertificateCategory::findOrFail($request->category_id);
  $category->name = trim($request->name);
  $category->updated_by = auth()->user()->id;
  $category->update();

  return response()->json(['message' => 'Category updated.', 'category' => $category]);
}

public function deleteCertificateCategory(Request $request)
{
  $this->refuseShipUserWithoutVessel();

  $category = CertificateCategory::findOrFail($request->id);

  // Refused while any vessel still files a certificate under it - removing
  // it would leave those records with no category at all.
  $inUse = $category->vesselCertificates()->where('status', true)->count();
  if ($inUse > 0) {
    return response()->json([
      'message' => 'This category is used by '.$inUse.' certificate'.($inUse === 1 ? '' : 's').' - reassign those first.',
    ], 422);
  }

  $category->status = false;
  $category->update();

  return response()->json(['message' => 'Category removed.']);
}

/** The catalogue holds hundreds of thousands of items, so the list is paged
 * and searched on the server (the same "Show entries" as the requisition lists). */
public function getItem(Request $request){
  $categories=Category::orderBy('created_at','desc')->where('status',true)->get();
  $q = trim((string) $request->query('q', ''));
  $perPageChoice = $this->requisitionPerPage($request);
  $query = Item::with('category')->where('status',true)->orderBy('created_at','desc')->orderBy('id','desc');
  if ($q !== '') {
    $like = $this->likeTerm($q);
    $query->where(function ($w) use ($like) {
      $w->where('name','like',$like)
        ->orWhere('impa_code','like',$like)
        ->orWhere('unit','like',$like)
        ->orWhereHas('category', fn ($c) => $c->where('name','like',$like));
    });
  }
  // Optional filters; both start at "All", so the page opens as before.
  // A catalogue item belongs to no vessel: "vessel" means the items in that
  // vessel's stock (vessel_items). Ship users only get their own vessel.
  $ownVessel = auth()->user()->role->vessel_id ?? null;
  $vessels = Vessel::where('status',true)->when($ownVessel, fn ($v) => $v->where('id',$ownVessel))->orderBy('name')->get();
  $ship_id = (int) $request->query('ship_id', 0);
  if ($ship_id && ! $vessels->contains('id', $ship_id)) {
    $ship_id = 0;
  }
  $cat_id = (int) $request->query('cat_id', 0);
  if ($cat_id) {
    $query->where('category_id', $cat_id);
  }
  if ($ship_id) {
    $query->whereExists(fn ($e) => $e->select(DB::raw(1))->from('vessel_items')
      ->whereColumn('vessel_items.item_id','items.id')->where('vessel_items.vessel_id',$ship_id));
  }
  $items = $this->paginateRequisitions($query, $perPageChoice);
  return view('layouts.item',compact('categories','items','q','perPageChoice','vessels','ship_id','cat_id'));
}
public function getCategory(){
  $categories=Category::orderBy('created_at','desc')->where('status',true)->get();
  return view('layouts.category',compact('categories'));
}
/* Requisition categories: changed with requisition_categories.manage, which only
 * a Superadmin has by default (PD-71 B, approved 2026-11-23). */
public function storeCategory(CategoryFormValidate $request){
 $category = new Category;
 $category->name=$request->name;
 $category->symbol=$request->symbol;
 $category->created_by=auth()->user()->name;
 $category->updated_by='';
 $category->status=true;
 $category->save();
 $data ="New Category has been added successfully.";
 return array($data,$category);
}
public function updateCategory(CategoryFormValidate $request){
 $category = Category::findOrFail($request->Category_Id);
 $category->name=$request->name;
 $category->symbol=$request->symbol;
 $category->updated_by=auth()->user()->name;
 $category->update();
 $data ="Requested Category has been updated successfully.";
 return array($data,$category);
}
public function deleteCategory(Request $request){
  $category =Category::findOrFail($request->id);
  $category->status = false;
  $category->update();
  $data ="Requested Category has been deleted successfully!";
  return array($data);
}
/** Budget Groups are one fleet-wide list - an edit applies to every vessel. */
public function getBudgetGroup(){
  $this->refuseShipUserWithoutVessel();
  $budgetGroups=BudgetGroup::orderBy('created_at','desc')->where('status',true)->get();
  return view('layouts.budget-group',compact('budgetGroups'));
}
public function storeBudgetGroup(BudgetGroupFormValidate $request){
 $this->refuseShipUserWithoutVessel();
 $budgetGroup = new BudgetGroup;
 $budgetGroup->name=$request->name;
 $budgetGroup->kind=$request->kind ?: BudgetGroup::KIND_ITEM;
 $budgetGroup->created_by=auth()->user()->name;
 $budgetGroup->updated_by='';
 $budgetGroup->status=true;
 $budgetGroup->save();
 $data ="New Budget Group has been added successfully.";
 return array($data,$budgetGroup);
}
public function updateBudgetGroup(BudgetGroupFormValidate $request){
 $this->refuseShipUserWithoutVessel();
 $budgetGroup = BudgetGroup::findOrFail($request->BudgetGroup_Id);
 $budgetGroup->name=$request->name;
 $budgetGroup->kind=$request->kind ?: $budgetGroup->kind;
 $budgetGroup->updated_by=auth()->user()->name;
 $budgetGroup->update();
 $data ="Requested Budget Group has been updated successfully.";
 return array($data,$budgetGroup);
}
public function deleteBudgetGroup(Request $request){
  $this->refuseShipUserWithoutVessel();
  $budgetGroup =BudgetGroup::findOrFail($request->id);
  $budgetGroup->status = false;
  $budgetGroup->update();
  $data ="Requested Budget Group has been deleted successfully!";
  return array($data);
}
public function getVessels()
{
  // Both active and inactive vessels are listed here, so an inactive one
  // can still be found and reactivated - everywhere else (reports, vessel
  // pickers) only ever queries status=true.
  $vessels=Vessel::orderBy('status','desc')->orderBy('name')->get();
  return view('layouts.vessel',compact('vessels'));
}
public function toggleVesselStatus(Request $request)
{
  $vessel = Vessel::findOrFail($request->id);
  $vessel->status = $request->boolean('active');
  $vessel->save();

  $data = $vessel->status
    ? 'Vessel activated. It will appear again in reports and vessel selection.'
    : 'Vessel deactivated. It will no longer appear in reports or vessel selection.';

  return response()->json([$data, $vessel]);
}
public function addVesselForm()
{
  return view('layouts.add-vessel');
}
public function storeVesselGenInfo(VesselGenInfoValidate $req)
{
  $genInfo=new Vessel;
  $genInfo->name=$req->vessel_name;
  $genInfo->acronym=$req->vessel_acronym;
  $genInfo->owner_name=$req->owner_name;
  $genInfo->owner_address=$req->owner_address;
  $genInfo->manager_name=$req->manager_name;
  $genInfo->manager_address=$req->manager_address;
  $genInfo->master_name=$req->master_name;
  $genInfo->master_cert_no=$req->master_certificate_no;
  $genInfo->master_cert_validity=$req->master_certificate_validity;
  $genInfo->ch_eng_name=$req->cheif_engineer_name;
  $genInfo->ch_eng_cert_no=$req->cheif_engineer_certificate_no;
  $genInfo->ch_eng_cert_validity=$req->cheif_engineer_certificate_validity;
  $genInfo->prev_port_no=$req->prev_port_no;
  $genInfo->prev_reg_date=$req->prev_reg_date;
  $genInfo->status=true;
  $genInfo->save();
  $data ="New Vessel's General Info has been saved successfully.";
  return array($data,$genInfo);
}

public function addVesselDetail($id){
  $vessel = Vessel::findOrFail($id);
//  dd($vessel->vesselDetail);
  return view('layouts.add-vessel-detail',compact('id','vessel'));
}

public function editVessel($id){
  $vessel= Vessel::findOrFail($id);
  return view('layouts.vessel-edit',compact('id','vessel'));
}
public function storeItem(ItemFormValidate $request){
  $item = new Item;
  $item->name=$request->Item_Name;
  $item->category_id=$request->Category_Name;
  $item->impa_code=$request->Impa_Code_No;
  $item->unit=$request->Measurement_Unit;
  $item->created_by=auth()->user()->name;
  $item->updated_by='';
  $item->status=true;
  $item->save();
  $data ="New Item has been saved successfully.";
  return array($data,$item,$item->category);
}
public function getOneItem($id){
  return array ($item=Item::with('category')->where('id',$id)->first());
}
public function updateOneItem(ItemFormValidate $request){
  $item = Item::findOrFail($request->item_id);
  $item->name=$request->Item_Name;
  $item->category_id=$request->Category_Name;
  $item->impa_code=$request->Impa_Code_No;
  $item->unit=$request->Measurement_Unit;
  $item->updated_by=auth()->user()->name;
  $item->update();
  $data ="Requested Item has been Updated successfully.";
  return array($data,$item,$item->category);
}
public function deleteOneItem(Request $request){
  $item =Item::findOrFail($request->id);
  $item->status = false; 
  $item->update(); 
  $data ="Requested Item has been deleted successfully!";
  return array($data);
}
public function getOrder(Request $request){
  $items =Item::orderBy('created_at','desc')->where('status',true)->get();
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();
  $role = auth()->user()->role->role;

  // Which requisitions this role may list at all (unchanged from before the
  // list was paged): the raising officers see their own vessel's, the head-
  // office roles below see every vessel's, anyone else sees none here.
  if($role=='second-engineer' || $role=='chief-officer'){
    $query = Order::where('ord_status',true)
      ->where('vessel_id', auth()->user()->role->vessel_id);
    $filterable = false;
  } elseif($role=='super-admin' || $role=='gm-srd' || $role=='technical-superintendent' || $role=='marine-superintendent'){
    $query = Order::where('ord_status',true);
    $filterable = true;
  } elseif(app(Access::class)->isCustom(auth()->user())){
    // A role made on the Roles page: the fleet's for an office role, its own
    // vessel's for a ship role. View only, since it is in no approval step.
    $filterable = ! $this->isPinnedToVessel();
    // A ship role that raises sees only what it raised, as on its other lists.
    $query = app(\App\Support\RequisitionRaiser::class)->ownOnly(Order::where('ord_status',true)
      ->when(! $filterable, fn ($q) => $q->where('vessel_id', auth()->user()->role->vessel_id)), auth()->user(), \App\Support\RequisitionRaiser::ITEM);
  } else {
    $query = Order::whereRaw('1 = 0');
    $filterable = false;
  }

  // Vessel / category / date filters. Dates match on the requisition date:
  // both = that range, inclusive; one = that exact day. Only roles that see
  // every vessel get the filter panel, so the rest ignore these inputs.
  $ship_id = $filterable ? $request->query('ship_id') : null;
  $cat_id = $filterable ? $request->query('cat_id') : null;
  $from_date = $filterable ? ($request->query('from_date') ?: null) : null;
  $end_date = $filterable ? ($request->query('end_date') ?: null) : null;
  $category = $cat_id ? Category::find($cat_id) : null;
  // ?status= from the super-admin dashboard's cards (pending/delivered/received/rejected).
  $status = in_array($request->query('status'), Order::OVERVIEW_STATUSES, true) ? $request->query('status') : null;
  $query->overviewStatus($status);

  $query->when($ship_id, fn ($q, $id) => $q->where('vessel_id', $id))
    ->when($cat_id, fn ($q, $id) => $q->where('category_id', $id))
    ->when($from_date && $end_date, fn ($q) => $q->whereBetween('req_date', [$from_date, $end_date]))
    ->when($from_date && ! $end_date, fn ($q) => $q->whereDate('req_date', $from_date))
    ->when($end_date && ! $from_date, fn ($q) => $q->whereDate('req_date', $end_date));

  $q = trim((string) $request->query('q'));
  $perPageChoice = $this->requisitionPerPage($request);

  $orders = $this->paginateRequisitions(
    $this->searchRequisitions($query, $q)
      ->with(['category', 'vessel', 'creator', 'orderItems:id,order_id,item_qty,del_item_qty,rcv_item_qty'])
      ->orderBy('created_at','desc'),
    $perPageChoice
  );

  if ($orders->isEmpty() && $orders->currentPage() > 1) {
    return redirect($orders->url($orders->lastPage()));
  }

  $listTitle = $status ? ucfirst($status).' Item Requisitions' : null;

  return view('layouts.order',compact('items','categories','vessels','orders','q','perPageChoice','ship_id','cat_id','from_date','end_date','category','status','listTitle'));
}

/** Free-text search across req. no, port, category, vessel and creator (all pages, not just the visible one). */
private function searchRequisitions($query, string $q)
{
  if ($q === '') {
    return $query;
  }
  $like = $this->likeTerm($q);

  return $query->where(function ($w) use ($like) {
    $w->where('req_no', 'like', $like)
      ->orWhere('port_name', 'like', $like)
      ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like))
      ->orWhereHas('vessel', fn ($v) => $v->where('name', 'like', $like))
      ->orWhereHas('creator', fn ($u) => $u->where('name', 'like', $like));
  });
}
public function createOrder(){
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();
  return view('layouts.create-order',compact('categories','vessels'));
}
public function getItemsByCat($cat_id){
  $category =Category::findOrFail($cat_id);
  return $category->items;
}
public function storeOrder(Request $request)
{
  // Superseded by the wizard, and it leaves the sign-off to a built-in role's
  // own approve step, which a role made on the Roles page does not have.
  abort_if(app(Access::class)->isCustom(auth()->user()), 403, 'Please use Add Requisition.');
  $counter=0;
  $cat=Category::findOrFail($request->Category_Name);
  $counter=Order::submittedCount((int) auth()->user()->role->vessel->id, Carbon::now()->year);
  $counter+=1;
  if($counter<10)
  {
    $counter='0'.$counter;
  }
  if (!empty($request->item_id) && count($request->item_id) > 0) {
    $order = new Order;
    $order->vessel_id = auth()->user()->role->vessel->id;
    $order->category_id = $request->Category_Name;
    $order->req_date =Carbon::now();
    $order->req_no = auth()->user()->role->vessel->reqNoPrefix().'/'.$cat->symbol.'/'.$counter .'/'.Carbon::now()->year;
    $order->port_name = $request->Port_Name;
    $order->created_by_role = auth()->user()->role->role;
    $order->created_by = auth()->user()->id;
    $order->status ='ready';
    $order->ord_status=true;
    $order->save();
    for ($i = 0; $i < count($request->item_id); $i++) {
      $orderitem = new OrderItem;
      $orderitem->order_id = $order->id;
      $orderitem->item_id = $request->item_id[$i];
      $orderitem->item_qty = $request->item_qty[$i];
      $orderitem->save();
    }
    $OrderApproval = new OrderApproval;
    $OrderApproval->order_id =$order->id;
    // if(auth()->user()->role->role=='chief-officer'){
    //   $OrderApproval->cheif_ofcr_app =auth()->user()->id;
    // }
    // else{
    //   $OrderApproval->second_eng_app =auth()->user()->id;
    // }
    $OrderApproval->save();
    $alert = "success";
    $data = "New Order has been submitted successfully!";
    return array($alert, $data);
  } else {
    $alert = "fail";
    $data = "Add item and retry. Thank You.";
    return array($alert, $data);
  }
}
public function createdOrders()
{
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();
    $orders=Order::with('orderApproval')->where('ord_status',true)
    ->where('created_by_role',auth()->user()->role->role)
    ->where('vessel_id', auth()->user()->role->vessel->id)
    ->whereHas('orderApproval',function($q){
      $q->where('cheif_ofcr_app',null)
      ->where('second_eng_app',null);
    })
    ->orderBy('created_at','desc')
    ->get();
  return view('layouts.created-orders',compact('categories','vessels','orders'));
}

public function storeVessParticularDetail(VesselParticularDetailValidate $req){
  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel->vesselDetail)){

    $vessParDetail = new VesselParticular();
    $vessParDetail->vessel_id=$req['vessel_id'];
    $vessParDetail->type=$req['type'];
    $vessParDetail->flag=$req['flag'];
    $vessParDetail->call_sign=$req['call_sign'];
    $vessParDetail->imo_no=$req['imo_no'];
    $vessParDetail->grt=$req['grt'];
    $vessParDetail->nrt=$req['nrt'];
    $vessParDetail->dwt=$req['dwt'];
    $vessParDetail->off_no=$req['off_no'];
    $vessParDetail->keel_lay_date=$req['keel_lay_date'];
    $vessParDetail->launch_date=$req['launch_date'];
    $vessParDetail->delivery_date=$req['delivery_date'];
    $vessParDetail->cert_date=$req['cert_date'];
    $vessParDetail->built_year=$req['built_year'];
    $vessParDetail->built_loc=$req['built_loc'];
    $vessParDetail->steam_motor_propelled=$req['steam_motor_propelled'];
    $vessParDetail->builder_name=$req['builder_name'];
    $vessParDetail->builder_address=$req['builder_address'];
    $vessParDetail->deck_no=$req['deck_no'];
    $vessParDetail->mast_no=$req['mast_no'];
    $vessParDetail->rigged=$req['rigged'];
    $vessParDetail->stem=$req['stem'];
    $vessParDetail->stern=$req['stern'];
    $vessParDetail->build=$req['build'];
    $vessParDetail->imo_no=$req['imo_no'];

    $vessParDetail->save();

    $data ="Vessel's Particular Details Info has been saved successfully.";
    return array($data,$vessParDetail);
  }else{

    $vessParDetail = VesselParticular::where('vessel_id','=',$req['vessel_id'])->first();
    $vessParDetail->vessel_id=$req['vessel_id'];
    $vessParDetail->type=$req['type'];
    $vessParDetail->flag=$req['flag'];
    $vessParDetail->call_sign=$req['call_sign'];
    $vessParDetail->imo_no=$req['imo_no'];
    $vessParDetail->grt=$req['grt'];
    $vessParDetail->nrt=$req['nrt'];
    $vessParDetail->dwt=$req['dwt'];
    $vessParDetail->off_no=$req['off_no'];
    $vessParDetail->keel_lay_date=$req['keel_lay_date'];
    $vessParDetail->launch_date=$req['launch_date'];
    $vessParDetail->delivery_date=$req['delivery_date'];
    $vessParDetail->cert_date=$req['cert_date'];
    $vessParDetail->built_year=$req['built_year'];
    $vessParDetail->built_loc=$req['built_loc'];
    $vessParDetail->steam_motor_propelled=$req['steam_motor_propelled'];
    $vessParDetail->builder_name=$req['builder_name'];
    $vessParDetail->builder_address=$req['builder_address'];
    $vessParDetail->deck_no=$req['deck_no'];
    $vessParDetail->mast_no=$req['mast_no'];
    $vessParDetail->rigged=$req['rigged'];
    $vessParDetail->stem=$req['stem'];
    $vessParDetail->stern=$req['stern'];
    $vessParDetail->build=$req['build'];
    $vessParDetail->imo_no=$req['imo_no'];

    $vessParDetail->update();

    $data ="Vessel's Particular Details Info has been Updated successfully.";

    return array($data,$vessParDetail);
  }
}

public function storeVessFramDescription(VesselFrameworkAndDescriptionValidate $req){
  // return $req['vessel_id'];
  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel->vesselFrameworkAndDetail)){

    $frame_des = new FrameworkDescription();
    $frame_des->vessel_id = $req['vessel_id'];
    $frame_des->bulk_no = $req['bulk_no'];
    $frame_des->length_stem_rudder = $req['length_stem_rudder'];
    $frame_des->main_breadth = $req['main_breadth'];
    $frame_des->dept_tonnag_ceil = $req['dept_tonnag_ceil'];
    $frame_des->eng_set_no = $req['eng_set_no'];
    $frame_des->shaft_no = $req['shaft_no'];
    $frame_des->loaded_pressure = $req['loaded_pressure'];
    $frame_des->gro_ton = $req['gro_ton'];
    $frame_des->net_ton = $req['net_ton'];
    $frame_des->cert_accom = $req['cert_accom'];
    $frame_des->lifeboat_num = $req['lifeboat_num'];
    $frame_des->rafts_num = $req['rafts_num'];
    $frame_des->per_accom_num = $req['per_accom_num'];
    $frame_des->rafts_req_num = $req['rafts_req_num'];
    $frame_des->buoys_num = $req['buoys_num'];
    $frame_des->jack_num = $req['jack_num'];
    $frame_des->imm_suit_num = $req['imm_suit_num'];
    $frame_des->therm_pro_num = $req['therm_pro_num'];
    $frame_des->trans_rud_num = $req['trans_rud_num'];
    $frame_des->propeller = $req['propeller'];

    $frame_des->save();

    $data ="Vessel's Framework And Description has been Updated successfully.";

    return array($data,$frame_des);
  }else{

    $frame_des = FrameworkDescription::where('vessel_id','=',$req['vessel_id'])->first();

    $frame_des->vessel_id = $req['vessel_id'];
    $frame_des->bulk_no = $req['bulk_no'];
    $frame_des->length_stem_rudder = $req['length_stem_rudder'];
    $frame_des->main_breadth = $req['main_breadth'];
    $frame_des->dept_tonnag_ceil = $req['bulk_no'];
    $frame_des->eng_set_no = $req['eng_set_no'];
    $frame_des->shaft_no = $req['shaft_no'];
    $frame_des->loaded_pressure = $req['loaded_pressure'];
    $frame_des->gro_ton = $req['gro_ton'];
    $frame_des->net_ton = $req['net_ton'];
    $frame_des->cert_accom = $req['cert_accom'];
    $frame_des->lifeboat_num = $req['lifeboat_num'];
    $frame_des->rafts_num = $req['rafts_num'];
    $frame_des->per_accom_num = $req['per_accom_num'];
    $frame_des->rafts_req_num = $req['rafts_req_num'];
    $frame_des->buoys_num = $req['buoys_num'];
    $frame_des->jack_num = $req['jack_num'];
    $frame_des->imm_suit_num = $req['imm_suit_num'];
    $frame_des->therm_pro_num = $req['therm_pro_num'];
    $frame_des->trans_rud_num = $req['trans_rud_num'];
    $frame_des->propeller = $req['propeller'];

    $frame_des->update();

    $data ="Vessel's Framework And Description has been Updated successfully.";

    return array($data,$frame_des);
  }
}

public function storeDimension(DimensionValidate $req){
  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel->vesselDimension)){
    $dimen = new Dimension();
    $dimen->vessel_id = $req['vessel_id'];
    $dimen->length_LL = $req['length_LL'];
    $dimen->length_OA = $req['length_OA'];
    $dimen->breadth = $req['breadth'];
    $dimen->depth = $req['depth'];
    $dimen->length_eng_room = $req['length_eng_room'];
    $dimen->draft = $req['draft'];
    $dimen->suez_geo_ton = $req['suez_geo_ton'];
    $dimen->suez_net_ton = $req['suez_net_ton'];
    $dimen->pana_ton = $req['pana_ton'];
    $dimen->class = $req['class'];
    $dimen->class_not = $req['class_not'];
    $dimen->hp = $req['hp'];
    $dimen->spreed = $req['spreed'];
    $dimen->hold_cap = $req['hold_cap'];
    $dimen->car_gear = $req['car_gear'];
    $dimen->car_hold = $req['car_hold'];
    $dimen->bunk_cap = $req['bunk_cap'];
    $dimen->ball_cap = $req['ball_cap'];
    $dimen->water_cap = $req['water_cap'];

    $dimen->save();

    $data ="Vessel's Dimension Info has been Added successfully.";
    return array($data,$dimen);

  }else{
    $dimen = Dimension::where('vessel_id','=',$req['vessel_id'])->first();

    $dimen->vessel_id = $req['vessel_id'];
    $dimen->length_LL = $req['length_LL'];
    $dimen->length_OA = $req['length_OA'];
    $dimen->breadth = $req['breadth'];
    $dimen->depth = $req['depth'];
    $dimen->length_eng_room = $req['length_eng_room'];
    $dimen->draft = $req['draft'];
    $dimen->suez_geo_ton = $req['suez_geo_ton'];
    $dimen->suez_net_ton = $req['suez_net_ton'];
    $dimen->pana_ton = $req['pana_ton'];
    $dimen->class = $req['class'];
    $dimen->class_not = $req['class_not'];
    $dimen->hp = $req['hp'];
    $dimen->spreed = $req['spreed'];
    $dimen->hold_cap = $req['hold_cap'];
    $dimen->car_gear = $req['car_gear'];
    $dimen->car_hold = $req['car_hold'];
    $dimen->bunk_cap = $req['bunk_cap'];
    $dimen->ball_cap = $req['ball_cap'];
    $dimen->water_cap = $req['water_cap'];

    $dimen->update();

    $data ="Vessel's Dimension Info has been Updated successfully.";
    return array($data,$dimen);
  }
}
public function storeEngine(EngineValidate $req){
  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel->vesselEngine)){
    $engine = new Engine();
    $engine->vessel_id = $req['vessel_id'];
    $engine->manu_name = $req['manu_name'];
    $engine->manu_address = $req['manu_address'];
    $engine->type = $req['type'];
    $engine->mod_num = $req['mod_num'];
    $engine->sets_no = $req['sets_no'];
    $engine->no_cyl_set = $req['no_cyl_set'];
    $engine->diam_cyl = $req['diam_cyl'];
    $engine->length_stroke = $req['length_stroke'];
    $engine->power_kw = $req['power_kw'];
    $engine->rpm = $req['rpm'];
    $engine->speed = $req['speed'];
    $engine->charger = $req['charger'];
    $engine->fuel = $req['fuel'];

    $engine->save();

    $data ="Vessel's Engine Info has been Added successfully.";
    return array($data,$engine);

  }else{
    $engine = Engine::where('vessel_id','=',$req['vessel_id'])->first();

    $engine->vessel_id = $req['vessel_id'];
    $engine->manu_name = $req['manu_name'];
    $engine->manu_address = $req['manu_address'];
    $engine->type = $req['type'];
    $engine->mod_num = $req['mod_num'];
    $engine->sets_no = $req['sets_no'];
    $engine->no_cyl_set = $req['no_cyl_set'];
    $engine->diam_cyl = $req['diam_cyl'];
    $engine->length_stroke = $req['length_stroke'];
    $engine->power_kw = $req['power_kw'];
    $engine->rpm = $req['rpm'];
    $engine->speed = $req['speed'];
    $engine->charger = $req['charger'];
    $engine->fuel = $req['fuel'];

    $engine->update();
    $data ="Vessel's Engine Info has been Updated successfully.";
    return array($data,$engine);
  }
}

public function storeBoiler(BoilerValidate $req){

  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel->vesselBoiler)){
    $boiler = new Boiler();

    $boiler->vessel_id = $req['vessel_id'];
    $boiler->boiler_num = $req['boiler_num'];
    $boiler->manu_name = $req['manu_name'];
    $boiler->manu_address = $req['manu_address'];
    $boiler->loaded_pressure = $req['loaded_pressure'];
    $boiler->boiler_type = $req['boiler_type'];

    $boiler->save();

    $data ="Vessel's Boiler Info has been Added successfully.";
    return array($data,$boiler);
  }else{
    $boiler = Boiler::where('vessel_id','=',$req['vessel_id'])->first();

    $boiler->vessel_id = $req['vessel_id'];
    $boiler->boiler_num = $req['boiler_num'];
    $boiler->manu_name = $req['manu_name'];
    $boiler->manu_address = $req['manu_address'];
    $boiler->loaded_pressure = $req['loaded_pressure'];
    $boiler->boiler_type = $req['boiler_type'];

    $boiler->update();

    $data ="Vessel's Boiler Info has been Updated successfully.";
    return array($data,$boiler);
  }
}

public function storeGeninfo(VesselGenInfoValidate $req){
  $check_vessel = Vessel::findOrFail($req['vessel_id']);

  if(empty($check_vessel)){
    $genInfo=new Vessel;
    $genInfo->name=$req->vessel_name;
    $genInfo->acronym=$req->vessel_acronym;
    $genInfo->owner_name=$req->owner_name;
    $genInfo->owner_address=$req->owner_address;
    $genInfo->manager_name=$req->manager_name;
    $genInfo->manager_address=$req->manager_address;
    $genInfo->master_name=$req->master_name;
    $genInfo->master_cert_no=$req->master_certificate_no;
    $genInfo->master_cert_validity=$req->master_certificate_validity;
    $genInfo->ch_eng_name=$req->cheif_engineer_name;
    $genInfo->ch_eng_cert_no=$req->cheif_engineer_certificate_no;
    $genInfo->ch_eng_cert_validity=$req->cheif_engineer_certificate_validity;
    $genInfo->prev_port_no=$req->prev_port_no;
    $genInfo->prev_reg_date=$req->prev_reg_date;
    $genInfo->save();
    $data ="Vessel's General Info has been saved successfully.";
    return array($data,$genInfo);
  }else{
    $genInfo = Vessel::findOrFail($req['vessel_id']);
    $genInfo->name=$req->vessel_name;
    $genInfo->acronym=$req->vessel_acronym;
    $genInfo->owner_name=$req->owner_name;
    $genInfo->owner_address=$req->owner_address;
    $genInfo->manager_name=$req->manager_name;
    $genInfo->manager_address=$req->manager_address;
    $genInfo->master_name=$req->master_name;
    $genInfo->master_cert_no=$req->master_certificate_no;
    $genInfo->master_cert_validity=$req->master_certificate_validity;
    $genInfo->ch_eng_name=$req->cheif_engineer_name;
    $genInfo->ch_eng_cert_no=$req->cheif_engineer_certificate_no;
    $genInfo->ch_eng_cert_validity=$req->cheif_engineer_certificate_validity;
    $genInfo->prev_port_no=$req->prev_port_no;
    $genInfo->prev_reg_date=$req->prev_reg_date;

    $genInfo->update();

    $data ="Vessel's General Info has been Updated successfully.";
    return array($data,$genInfo);
  }

}

public function deleteVessel(Request $request){
  $vessel = Vessel::findOrFail($request->id);
  $vessel->status=false;
  $vessel->update();
  $vess_particular = VesselParticular::where('vessel_id',$request->id)->first();
  if(!empty($vess_particular)){
    $vess_particular->status=false;
    $vess_particular->update();
  }
  $vess_framework = FrameworkDescription::where('vessel_id',$request->id)->first();
  if(!empty($vess_framework)){
    $vess_framework->status=false;
    $vess_framework->update();
  }
  $vess_dimension = Dimension::where('vessel_id',$request->id)->first();
  if(!empty($vess_dimension)){
   $vess_dimension->status=false;
   $vess_dimension->update();
 }
 $vess_engine = Engine::where('vessel_id',$request->id)->first();
 if(!empty($vess_engine)){
   $vess_engine->status=false;
   $vess_engine->update();
 }
 $vess_boiler = Boiler::where('vessel_id',$request->id)->first();
 if(!empty($vess_boiler)){
   $vess_boiler->status=false;
   $vess_boiler->update();
 }
 $data ="Requested Vessel has been deleted successfully!";
 return array($data);
}
public function viewVesselDetail($id){
 $vessel=Vessel::findOrFail($id);
   // return $vessel->vesselDetail->type;
   // {{!empty($vessel->vesselDetail->type)?$vessel->vesselDetail->type:''}}
 return view('layouts.view-vessel-detail',compact('vessel'));
}
public function viewOrderDetail($id){
 $order=Order::with([
   'orderItems.attachments.uploader',
   'orderItems.quantityChanges',
   'procurementSteps.completedBy',
   'procurementSteps.attachments',
   'invoice',
   'formParts.editedBy',
   'formParts.edits.editedBy',
 ])->findOrFail($id);

 // Same rule as OrderPrintController::authorizeViewer() - a ship user may
 // only open their own vessel's requisitions, never another ship's by
 // guessing the id in the URL. Shore roles see any vessel's, same as today.
 $roleRow = auth()->user()->role;
 if (($roleRow->user_type ?? null) === 'ship') {
   abort_unless($order->vessel_id == $roleRow->vessel_id, 403);
 }
   // return $vessel->vesselDetail->type;
   // {{!empty($vessel->vesselDetail->type)?$vessel->vesselDetail->type:''}}

 // DGM (SSM) assigns the requisition to one named officer - the picker is
 // grouped by role, so hand the view the officers keyed by their role.
 $ssmOfficers = Role::whereIn('role', ['agm-ssm', 'am-ssm', 'superintendent-ssm'])
   ->where('status', true)
   ->with('user')
   ->get()
   ->filter(fn($role) => $role->user !== null)
   ->groupBy('role');

 // GM (SRD) delegates to one named reviewer, same reasoning as $ssmOfficers
 // above - DGM/AGM/AM/Superintendent (SRD) are each more than one real person.
 $srdOfficers = Role::whereIn('role', ['dgm-srd', 'agm-srd', 'am-srd', 'superintendent-srd'])
   ->where('status', true)
   ->with('user')
   ->get()
   ->filter(fn($role) => $role->user !== null)
   ->groupBy('role');

 // The form's stock columns. Opening Stock / Last Supply come off the line
 // itself (snapshotted when the requisition was raised, so an old form still
 // prints what justified it at the time); In Stock is deliberately LIVE - it
 // answers "what is on board now", which is a different question. Total
 // Supply is everything this vessel has ever received of that item.
 $itemIds = $order->orderItems->pluck('item_id')->all();

 $liveStock = app(StockService::class)->snapshotFor($order->vessel_id, $itemIds);

 $totalSupplied = empty($itemIds) ? collect() : OrderItem::query()
   ->select('order_items.item_id', DB::raw('SUM(order_items.rcv_item_qty) as total'))
   ->join('orders', 'orders.id', '=', 'order_items.order_id')
   ->where('orders.vessel_id', $order->vessel_id)
   ->where('orders.status', 'received')
   ->whereIn('order_items.item_id', $itemIds)
   ->groupBy('order_items.item_id')
   ->pluck('total', 'order_items.item_id');

 return view('layouts.view-order-detail',compact('order','ssmOfficers','srdOfficers','liveStock','totalSupplied'));
}

public function allTrash(){

 $orders =Order::orderBy('updated_at','desc')->where('ord_status',false)->get();;
 $categories =Category::orderBy('updated_at','desc')->where('status',false)->get();
 // $surveys =Survey::orderBy('updated_at','desc')->where('status',false)->get();
 $vessel_certificates =VesselCertificate::orderBy('updated_at','desc')->where('status',false)->get();
 $vessel_surveys =VesselSurvey::orderBy('updated_at','desc')->where('status',false)->get();
 $vessels =Vessel::orderBy('updated_at','desc')->where('status',false)->get();
 $items =Item::orderBy('updated_at','desc')->where('status',false)->get();
 $orderitems =OrderItem::orderBy('updated_at','desc')->where('status',false)->get();

 return view('layouts.trash-detail',compact(
  'orders',
  'categories',
  // 'surveys',
  'vessel_certificates',
  'vessel_surveys',
  'vessels',
  'items',
  'orderitems'
));
}

/**
 * Muntasir - Start
 */
private function restoreVessel($vessel_id){

  $vessel = Vessel::find($servey->vessel_id);
  $vessel->status  = true;
  $vessel->update();

  $vess_particular = VesselParticular::where('vessel_id',$vessel_id)->first();
  if(!empty($vess_particular)){
    $vess_particular->status=false;
    $vess_particular->update();
  }
  $vess_framework = FrameworkDescription::where('vessel_id',$vessel_id)->first();
  if(!empty($vess_framework)){
    $vess_framework->status=false;
    $vess_framework->update();
  }
  $vess_dimension = Dimension::where('vessel_id',$vessel_id)->first();
  if(!empty($vess_dimension)){
   $vess_dimension->status=false;
   $vess_dimension->update();
 }
 $vess_engine = Engine::where('vessel_id',$vessel_id)->first();
 if(!empty($vess_engine)){
   $vess_engine->status=false;
   $vess_engine->update();
 }
 $vess_boiler = Boiler::where('vessel_id',$vessel_id)->first();
 if(!empty($vess_boiler)){
   $vess_boiler->status=false;
   $vess_boiler->update();
 }
 return true;
}
public function restore(Request $r){
 if($r->type == 'survey'){
  $servey = VesselSurvey::find($r->id);
  $vessel = Vessel::find($servey->vessel_id);
  if(!$vessel->status){
    $this->restoreVessel($vessel->id);
  }
  $servey->status  = true;
  $servey->update();
  return response()->json(['url' => route('get.all.survey')]);
}
if($r->type == 'certificate'){

  $certificate = VesselCertificate::find($r->id);
  $vessel = Vessel::find($certificate->vessel_id);
  if(!$vessel->status){
    $this->restoreVessel($vessel->id);
  }
  $certificate->status  = true;
  $certificate->update();
  return response()->json(['url' => route('get.certificate')]);
}
if($r->type == 'order'){
  $order = Order::findOrFail($r->id);
  // An unsubmitted draft also has ord_status false, so it is listed in the
  // trash, but it was never retired: restoring it would make it a live
  // requisition without a number or an approval record, skipping
  // submission. Its author finishes and submits it from the requisition
  // screens. (This branch used to fail on an undefined $certificate, after
  // already reactivating the vessel and category.)
  if($order->status === 'draft' || empty($order->req_no)){
    return response()->json(['message' => 'This is an unsubmitted draft, not a retired requisition. Its author finishes and submits it from the requisition screens; it cannot be restored from the trash.'], 422);
  }
  $vessel = Vessel::find($order->vessel_id);
  $category = Category::find($order->category_id);
  if($vessel && !$vessel->status){
    $this->restoreVessel($vessel->id);
  }
  if($category && !$category->status){
    $category->status  = true;
    $category->update();
  }
  $order->ord_status = true;
  $order->update();
  return response()->json(['url' => route('get.all.order')]);
}
if($r->type == 'item'){
  $item = Item::find($r->id);
  $category = Category::find($item->category_id);
  if(!$category->status){
    $category->status  = true;
    $category->update();
  }
  $item->status  = true;
  $item->update();
  return response()->json(['url' => route('get.all.item')]);
}

if($r->type == 'category'){
 $category = Category::find($r->id);
 $category->status  = true;
 $category->update();

 return response()->json(['url' => route('get.all.category')]);
}

if($r->type == 'vessel'){   
  $this->restoreVessel($r->id);
  return response()->json(['url' => route('get.vessels')]);
}
return response()->json(['error' => 'Please try again.']);
}
/**
 * The trash's permanent delete. PD-60 (approved 2026-11-23): refused while
 * anything refers to the record, and for any record of a vessel that runs
 * its own server; the record then stays retired in the trash
 * (App\Support\TrashGuard).
 *
 * The trash lists vessel surveys and vessel certificates, and restores them
 * by those ids; this used to delete the survey type and the certificate
 * name with the same id instead (App\Survey, App\Certificate), fleet-wide
 * records the row on screen was not. It now deletes the row on screen.
 */
public function permanentDelete(Request $r){
  $type = (string) $r->type;
  $id = (int) $r->id;

  // GM (SRD) uses the trash, but only a Superadmin deletes a vessel.
  if ($type === 'vessel' && ! $this->isSuperAdmin()) {
    return response()->json(['deleted' => false, 'message' => 'Only a Superadmin can delete a vessel.'], 403);
  }

  $refusal = app(\App\Support\TrashGuard::class)->refusal($type, $id);
  if ($refusal !== null) {
    return response()->json(['deleted' => false, 'message' => $refusal], 422);
  }

  $model = \App\Support\TrashGuard::TYPES[$type][0];
  $delete = (bool) $model::whereKey($id)->delete();

  return response()->json(['deleted' => $delete]);
}
/**
 * Muntasir - End
 */
/**
 * ADR-004: vessel users get no user administration rights at all, so every
 * user screen and action is refused to ship roles. Only a Superadmin blocks
 * a user or sets another user's password (ADR-004), and only a Superadmin
 * creates users or changes a user's role (PD-71 A, approved 2026-11-23).
 * Other office roles who see the Users screen (gm-srd) may still correct a
 * user's name and e-mail address.
 */
private function refuseVesselUserAdministration(): void
{
  abort_if(\App\Support\DeletionPolicy::isVesselUser(auth()->user()), 403, 'Vessel users cannot administer user accounts.');
}

private function isSuperAdmin(): bool
{
  return (auth()->user()->role->role ?? null) === 'super-admin';
}

/**
 * A Superadmin's account is not in the Users list, so the others who may correct
 * a name or e-mail cannot reach it by its address either: changing its e-mail
 * would let them reset its password.
 */
private function refuseSuperAdminAccount(User $user): void
{
  abort_if(($user->role->role ?? null) === 'super-admin' && ! $this->isSuperAdmin(), 403, 'Only a Superadmin can open this account.');
}

/** The roles the user form offers: those in use, except Super Admin and Operator, which this form has never offered. */
private function rolesForUserForm()
{
  return collect(app(Access::class)->definitions() ?: \App\RoleDefinition::builtIns())
    ->filter(fn ($definition) => $definition->is_active)
    ->except(['super-admin', 'operator']);
}

/**
 * The department (user_type) of the role being given to a user. Refuses a role
 * that does not exist or is switched off, and a ship role without a vessel.
 */
private function departmentForNewRole(Request $request, ?Role $current = null): string
{
  $refuse = fn (string $field, string $message) => throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);
  $code = $request->User_Role;
  $unchanged = $current !== null && $current->role === $code;
  $definition = app(Access::class)->definition($code);

  $department = \App\Role::TYPE_BY_ROLE[$code] ?? $definition->department ?? ($unchanged ? $current->user_type : null);
  if (! $department || ($definition && ! $definition->is_active && ! $unchanged)) {
    $refuse('User_Role', 'This role does not exist or is switched off. Please choose another role.');
  }

  // The built-in roles keep the form's own rule (a vessel must be chosen there).
  if ($department === 'ship' && ! isset(\App\Role::TYPE_BY_ROLE[$code])) {
    if (! \App\Vessel::whereKey((int) $request->Vessel_Name)->exists()) {
      $refuse('Vessel_Name', 'Please choose a vessel for a ship role.');
    }
    // A ship's server on an older release would not have the role, and on
    // board this user would be able to open nothing.
    $sameAsNow = $unchanged && (int) $current->vessel_id === (int) $request->Vessel_Name;
    if (! $sameAsNow && app(\App\Support\AppMode::class)->vesselIsOfflineEnabled((int) $request->Vessel_Name)
      && ! app(\App\Sync\RoleDelivery::class)->reaches((int) $request->Vessel_Name)) {
      $refuse('User_Role', 'This vessel uses its own onboard NaviSuite server, which has not yet connected with the update that supports new roles. Please choose a built-in ship role, or update and sync the ship first.');
    }
  }

  return $department;
}

public function getUser(){
 $this->refuseVesselUserAdministration();
 $data['vessels']=Vessel::orderBy('updated_at','desc')->where('status',true)->get();
 $data['roles']=Role::where('role','!=','super-admin')->where('status',true)->orderBy('created_at','desc')->get();
 $data['roleDefinitions']=$this->rolesForUserForm();
 return view('layouts.user',compact('data'));
}
public function storeUser(UserFormVal $request){
  $this->refuseVesselUserAdministration();
  abort_unless($this->isSuperAdmin(), 403, 'Only a Superadmin can create users.');
  $userType = $this->departmentForNewRole($request);

  $user= new User;
  $user->name= $request->User_Name;
  $user->email= $request->email;
  $user->password=Hash::make($request->password);
  $user->save();
  $role= new Role;
  $role->user_id= $user->id;
  if( $request->Vessel_Name!=0){
    $role->vessel_id= $request->Vessel_Name;
  }
  $role->role=$request->User_Role;
  // The role decides the department, so a forgotten radio can't leave it blank.
  $role->user_type=$userType;
  $role->created_by=auth()->user()->name;
  $role->updated_by=auth()->user()->name;
  $role->save();
  $vessel_name=!empty($role->vessel->name)?$role->vessel->name:'';
  $role->setAttribute('role_name', app(Access::class)->roleName($role->role));
  // Readable stamps for the row the page adds without reloading - the same
  // format the table renders on load.
  $user->setAttribute('created_label', $user->created_at->format('d M Y, h:i A'));
  $user->setAttribute('updated_label', $user->updated_at->format('d M Y, h:i A'));
  $data ="New user has been created successfully.";
  return array($data,$user,$role,$vessel_name);
}

public function deleteUser(Request $req){
  // "Delete user" blocks the account (status false); nothing is removed.
  $this->refuseVesselUserAdministration();
  abort_unless($this->isSuperAdmin(), 403, 'Only a Superadmin can block a user.');
  $user=User::findOrFail($req->id);
  $user->status=false;
  $user->update();
  $role=Role::findOrFail($user->role->id);
  $role->status=false;
  $role->update();
  $data ="Requested User has been deleted successfully!";
  return array($data);
}
public function getOneUser($id){
  $this->refuseVesselUserAdministration();
  $user = User::findOrFail($id);
  $this->refuseSuperAdminAccount($user);
  $role = Role::findOrFail($user->role->id);
  $vessel_name = !empty($role->vessel->name)?$role->vessel->name:'';
  return array ($user, $role, $vessel_name);
}
public function updateOneUser(updateUserFormVal $request){
  $this->refuseVesselUserAdministration();
  abort_if($request->filled('password') && ! $this->isSuperAdmin(), 403, 'Only a Superadmin can change another user\'s password.');
  $user = User::findOrFail($request->user_id);
  $this->refuseSuperAdminAccount($user);
  // PD-71 A (approved 2026-11-23): only a Superadmin changes a user's role.
  // The role record also holds the vessel the role is for, so moving a user
  // to another vessel counts as a role change.
  if (! $this->isSuperAdmin()) {
    $current = $user->role;
    $newVessel = $request->Vessel_Name != 0 ? (int) $request->Vessel_Name : null;
    $roleChanged = ($current->role ?? null) !== $request->User_Role
      || ($current->vessel_id ? (int) $current->vessel_id : null) !== $newVessel;
    abort_if($roleChanged, 403, 'Only a Superadmin can change a user\'s role or vessel.');
  }
  $userType = $this->departmentForNewRole($request, $user->role);
  $user->email=$request->email;
  $user->name=$request->User_Name;
  if ($request->filled('password')) {
    $user->password = Hash::make($request->password);
  }
  $user->update();
  $role = Role::findOrFail($user->role->id);
  $role->role = $request->User_Role;
  if( $request->Vessel_Name!=0){
    $role->vessel_id= $request->Vessel_Name;
  }else{
    $role->vessel_id=null;
  }
  $role->user_type=$userType;
  $role->updated_by=auth()->user()->name;
  $role->update();
  $user->setAttribute('created_label', $user->created_at->format('d M Y, h:i A'));
  $user->setAttribute('updated_label', $user->updated_at->format('d M Y, h:i A'));
  $role->setAttribute('role_name', app(Access::class)->roleName($role->role));
  $data ="Requested user has been updated successfully.";
  $vessel_name = !empty($role->vessel->name)?$role->vessel->name:'';
  return array ($data,$user, $role, $vessel_name);
}
public function addDelQty(Request $req){
  // return $req->all();
  $order= Order::findOrFail($req->orderId);
  $tempReq = null;
  $colname = '';
  if(!empty($req->deliver_qty && auth()->user()->role->role=='am-ssm')){
    $tempReq = $req->deliver_qty;
    $colname ='del_item_qty';
  }  
  elseif(!empty($req->rcv_qty  && auth()->user()->role->role=='second-engineer')){
    $tempReq=$req->rcv_qty;
    $colname ='rcv_item_qty';
  }  
  elseif(!empty($req->req_qty  && auth()->user()->role->role=='am-srd')){
    $tempReq=$req->req_qty;
    $colname ='item_qty';
  }
  foreach ($tempReq as $key => $value) {
    foreach ($order->orderItems as  $orderItem) {
     if($orderItem->id==$key){
      $orderitem=OrderItem::findOrFail($key);
      $orderitem->$colname=$value;
      $orderitem->update();
    }
  }
} 
if(auth()->user()->role->role=='am-ssm'){
  $data='Delivered Quantity Updated Successfully!';
}
elseif (auth()->user()->role->role=='second-engineer') {
  $data='Received Quantity Updated Successfully!';
}
elseif (auth()->user()->role->role=='am-srd') {
  $data='Required Quantity Updated Successfully!';
}
return array($data);
}
public function addsingleDelQty(Request $r){
  // return $r->all();
 $colname = '';
 if(auth()->user()->role->role=='am-ssm'){
  $colname ='del_item_qty';
  $data='Requested Delivered Quantity Updated Successfully!';
}elseif (auth()->user()->role->role=='second-engineer') {
 $colname ='rcv_item_qty';
 $data='Requested Received Quantity Updated Successfully!';
}
// am-srd used to have a branch here (editing item_qty with no order-state
// check at all - any live order, any time), but it only ever reachable
// through a view-order-detail.blade.php bug that made an unrelated button
// render for am-srd unconditionally. That markup is gone (see
// view-order-detail.blade.php and dataForm.js #indSave), so this branch is
// removed too rather than leaving an unused door open on a real endpoint.
$orderitem=OrderItem::findOrFail($r->itemId);
$orderitem->$colname=$r->itemValue;
$orderitem->update();

return array($data);
}
// public function deliverReq(){
//   $newObj=new RoleController;
//   $orders=$newObj->ssmAMApproved();
//   return view('layouts.order',compact('orders'));
// }
public function searchOrder(Request $req){
  $items =Item::orderBy('created_at','desc')->where('status',true)->get();
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();
  // A ship user only ever searches their own vessel's requisitions.
  $this->refuseShipUserWithoutVessel();
  $ship_id=$this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $req->ship_id;
  $cat_id=$req->cat_id;
  $dateBetween=null;
  $category=null;
  $from_date=null;
  $end_date=null;
  if(!empty($cat_id)){
    $category=Category::where('id',$cat_id)->first();
  }
  if($req->from_date!='' && $req->end_date==''){
   $from_date=$req->from_date;
 }
 if($req->from_date=='' && $req->end_date!=''){
  $end_date=$req->end_date;
}
if($req->from_date!='' && $req->end_date!=''){
  $dateBetween = array('from' =>$req->from_date,'to' => $req->end_date);
}
$orders = app(\App\Support\RequisitionRaiser::class)->ownOnly(Order::where('ord_status',true), auth()->user(), \App\Support\RequisitionRaiser::ITEM)
->when($ship_id, function ($query, $ship_id) {
  return $query->where('vessel_id', $ship_id);
})
->when($cat_id, function ($query, $cat_id){
  return $query->where('category_id', $cat_id);
})
->when($dateBetween, function ($query, $dateBetween) {
  return $query->whereBetween('req_date', [$dateBetween['from'], $dateBetween['to']]);
})
->when($from_date, function ($query, $from_date) {
  return $query->whereDate('req_date', $from_date);
})
->when($end_date, function ($query, $end_date) {
  return $query->whereDate('req_date', $end_date);
})
->orderBy('created_at','desc')
->get();
// What was typed, not the query's own variables above: those are null when
// both dates were given (the range goes through $dateBetween), which blanked
// both boxes again after every range search.
$from_date=$req->from_date ?: null;
$end_date=$req->end_date ?: null;
return view('layouts.order',compact('orders','items','categories','vessels','ship_id','cat_id','from_date','end_date','category'));
}
public function getProfile(){
  $profile=User::findOrFail(auth()->id());
  // PD-34, edits: where the photo and signature are the office's to change
  // (on a vessel server), the upload is shown disabled with the reason.
  $probe = clone $profile;
  $probe->photo = '-';
  $probe->sign = '-';
  $profileFilesNote = app(\App\Sync\WrongSideEdits::class)->refusalFor($probe)
    ? 'Your photo and signature are kept in the office\'s user record. Please ask the office to change them; the change reaches this vessel by synchronisation.'
    : null;
  return view('profile',compact('profile','profileFilesNote'));
}
public function changePassword(Request $request){
  $this->validate($request,[
    'current_password' => 'required',
    'new_password' => 'required|confirmed|min:6'
  ]);
  $user=User::findOrFail(auth()->user()->id);
  if(Hash::check($request->current_password, $user['password']) && $request->new_password==$request->new_password_confirmation){
    $user->password=bcrypt($request->new_password);
    $user->update();
    return back()->with('success','Password Changed Successfully!');
  }
  else{
    return back()->with('error','Old Password does not matched!');
  }
}
/**
 * Photo and signature upload independently - the profile page posts one or
 * the other, never both, so someone who only wants to replace their
 * signature no longer has to re-pick a photo they already uploaded.
 *
 * max:5120 is kilobytes, so 5 MB each. Both are also checked as real images
 * rather than trusted by extension, which the previous version did not do at
 * all: it had no size, type or dimension rule on either field.
 */
public function changeFile(Request $request){
  $request->validate([
    'photo' => 'nullable|image|mimes:jpeg,jpg,png,gif|max:5120',
    'signature' => 'nullable|image|mimes:jpeg,jpg,png,gif|max:5120',
  ], [
    'photo.max' => 'The photo may not be larger than 5 MB.',
    'signature.max' => 'The signature may not be larger than 5 MB.',
    'photo.image' => 'The photo must be an image file (JPG, PNG or GIF).',
    'signature.image' => 'The signature must be an image file (JPG, PNG or GIF).',
  ]);

  if(! $request->hasFile('photo') && ! $request->hasFile('signature')){
    return back()->with('warning','Choose a file to upload first.');
  }

  $user=User::findOrFail(auth()->user()->id);
  $updated=[];

  // PD-34, edits: the photo and signature are the office's user record. On
  // board they would be overwritten by the office's next change, so they
  // are refused before any file is stored (App\Sync\WrongSideEdits).
  $probe = clone $user;
  if($request->hasFile('photo')){ $probe->photo = '-'; }
  if($request->hasFile('signature')){ $probe->sign = '-'; }
  app(\App\Sync\WrongSideEdits::class)->check($probe);

  if($request->hasFile('photo')){
    $name = \App\Support\Files\SafeUpload::storePublic($request->photo, 'userphoto', ['image/jpeg', 'image/png', 'image/gif'], 'photo');
    $user->photo = $name;
    $updated[]='Photo';
  }
  if($request->hasFile('signature')){
    $name = \App\Support\Files\SafeUpload::storePublic($request->signature, 'signature', ['image/jpeg', 'image/png', 'image/gif'], 'signature');
    $user->sign = $name;
    $updated[]='Signature';
  }

  $user->update();

  return back()->with('success', implode(' & ', $updated).' updated successfully!');
}
/**
 * Delivered - SSM has taken the final delivery action and the goods are
 * with the ship, still awaiting Master/Chief Engineer's receipt
 * confirmation. This used to AND together columns from every possible SRD/
 * SSM path at once (ast_m_app, agm_app, dgm_app_ssm, agm_app_ssm AND
 * am_app_ssm all non-null together) - a real requisition passes through
 * exactly ONE SRD reviewer and ONE SSM final-actor, never all of them, so
 * that condition could never be satisfied and the page was permanently
 * empty. status='delivered' is set in exactly one place
 * (RoleController@approveRequisition, the SSM delivery action), which makes
 * it the reliable thing to key off - same fix already applied to
 * rcvReqForAll() below for the equivalent 'received' bug.
 */
public function deliverReqForAll(){
  $items =Item::orderBy('created_at','desc')->where('status',true)->get();
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();

  // Paged, searched and filtered on the server like the other requisition lists.
  $roleController = app(RoleController::class);

  if(auth()->user()->role->user_type=='ship'){
    $orders = $roleController->pageOrders(
      $roleController->shipTrackingScope()
        ->where('status', 'delivered')
        ->orderBy('updated_at', 'desc')
    );
    $drafts = collect();
    $listTitle = 'Delivered Requisitions';

    return view('layouts.ship-home', compact('orders', 'drafts', 'listTitle') + $roleController->listViewData());
  }

  // Shore side sees the whole fleet's delivered requisitions.
  $orders = $roleController->pageOrders(
    Order::where('ord_status', true)
      ->where('status', 'delivered')
      ->orderBy('updated_at', 'desc')
  );

  return view('layouts.order',compact('orders','items','categories','vessels') + $roleController->listViewData());
}
/**
 * Delivered/Received - the closed loop: Master or Chief Engineer has
 * confirmed the quantities that actually arrived.
 *
 * This used to require ast_m_app, agm_app, dgm_app_ssm, agm_app_ssm AND
 * am_app_ssm to all be non-null at once. A real requisition passes through
 * exactly ONE SRD reviewer and ONE SSM final-actor, never all of them, so
 * that condition could never be satisfied and the page was permanently
 * empty for every role. status='received' is set in exactly one place
 * (RoleController@approveRequisition, Master's receipt confirmation), which
 * makes it the reliable thing to key off.
 */
public function rcvReqForAll(Request $request){
  $items =Item::orderBy('created_at','desc')->where('status',true)->get();
  $categories =Category::orderBy('created_at','desc')->where('status',true)->get();
  $vessels =Vessel::orderBy('created_at','desc')->where('status',true)->get();
  $drafts = collect();
  $q = trim((string) $request->query('q'));

  // Paged and searched on the server (15 a page by default): this list grows
  // with every requisition ever closed, and shipping all of them to the
  // browser for DataTables to page was the slow part.
  $perPageChoice = $this->requisitionPerPage($request);

  if(auth()->user()->role->user_type=='ship'){
    $orders = $this->paginateRequisitions(
      $this->searchRequisitions(app(RoleController::class)->shipTrackingScope()->where('status', 'received'), $q)
        ->with(['category', 'vessel', 'creator'])
        ->orderBy('updated_at', 'desc'),
      $perPageChoice
    );
    $listTitle = 'Delivered Requisitions';

    // A stale ?page= past the end (a result set that shrank) lands on the last page, not an empty one.
    if ($orders->isEmpty() && $orders->currentPage() > 1) {
      return redirect($orders->url($orders->lastPage()));
    }

    return view('layouts.ship-home',compact('orders','drafts','listTitle','q','perPageChoice'));
  }

  // Shore side sees the whole fleet's closed requisitions.
  $orders = $this->paginateRequisitions(
    $this->searchRequisitions(Order::where('ord_status',true)->where('status','received'), $q)
      ->with(['category', 'vessel', 'creator'])
      ->orderBy('updated_at','desc'),
    $perPageChoice
  );

  if ($orders->isEmpty() && $orders->currentPage() > 1) {
    return redirect($orders->url($orders->lastPage()));
  }

  return view('layouts.order',compact('orders','items','categories','vessels','q','perPageChoice'));
}
public function searchSurvey(Request $r)
{
  $this->refuseShipUserWithoutVessel();

  // A vessel manager's own vessel_id always wins over whatever was posted -
  // they only ever have one vessel to search within anyway.
  $shipId = $this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $r->ship_id;

  $vessel_surveys=VesselSurvey::orderBy('created_at','desc')->where('status',true)->where('vessel_id',$shipId)->get();
 $surveys=Survey::orderBy('created_at','desc')->where('status',true)->get();

 if ($this->isPinnedToVessel()) {
   return view('layouts.survey', [
     'vessel_surveys' => $vessel_surveys, 'surveys' => $surveys,
     'vessels' => null, 'lockedVessel' => auth()->user()->role->vessel,
   ]);
 }

 $vessels=Vessel::orderBy('created_at','desc')->where('status',true)->get();
 return view('layouts.survey',compact('vessel_surveys','vessels','surveys'))->with('ship_id',$r->ship_id)->with('lockedVessel', null);
}
public function searchCertificate(Request $r)
{
  $this->refuseShipUserWithoutVessel();

  $shipId = $this->isPinnedToVessel() ? auth()->user()->role->vessel_id : $r->ship_id;

  $vessel_certificates=VesselCertificate::with('category')->orderBy('created_at','desc')->where('status',true)->where('vessel_id',$shipId)->get();
 $categories=CertificateCategory::where('status',true)->orderBy('name')->get();

 if ($this->isPinnedToVessel()) {
   return view('layouts.certificate', [
     'vessel_certificates' => $vessel_certificates, 'categories' => $categories,
     'vessels' => null, 'lockedVessel' => auth()->user()->role->vessel,
   ]);
 }

 $vessels=Vessel::orderBy('created_at','desc')->where('status',true)->get();
 return view('layouts.certificate',compact('vessel_certificates','vessels','categories'))->with('ship_id',$r->ship_id)->with('lockedVessel', null);
}
}