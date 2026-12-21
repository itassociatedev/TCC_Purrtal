<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class TicketFaqEditRequest extends Model
{
    protected $guarded = [];
    protected function casts(): array {
        return ['original'=>'array','proposed'=>'array','base_version'=>'integer','reviewed_at'=>'datetime'];
    }
    // Deleted FAQs remain available to the approval audit, never to employee help.
    public function faq() { return $this->belongsTo(TicketFaq::class,'ticket_faq_id')->withTrashed(); }
    public function author() { return $this->belongsTo(User::class,'submitted_by'); }
    public function reviewer() { return $this->belongsTo(User::class,'reviewed_by'); }
}
