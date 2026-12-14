<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** Who has signed off a service requisition - see the table's migration. */
class ServiceRequisitionApproval extends Model
{
    /**
     * PD-56 (approved 2026-12-05): only the sign-off columns may be mass
     * assigned; id, sync_uuid, sync_version and the timestamps never are.
     */
    protected $fillable = [
        'service_requisition_id',
        'cheif_ofcr_app', 'second_eng_app', 'master_app', 'chief_eng_app', 'gm_app',
        'assigned_to_srd', 'forwarded_to_dgm_srd', 'dgm_srd_app', 'forwarded_to_agm_by_gm_srd', 'agm_app',
        'forwarded_to_am_by_agm_srd', 'ast_m_app', 'forwarded_to_superintendent_srd', 'superintendent_srd_app',
    ];

    public function serviceRequisition()
    {
        return $this->belongsTo(ServiceRequisition::class);
    }
}
