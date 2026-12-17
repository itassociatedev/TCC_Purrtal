<?php
namespace App\Http\Controllers;
use App\Models\{TicketFaq,TicketFaqEditRequest};
use App\Services\{TicketAccess,LoggerService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule,ValidationException};
use Inertia\Inertia;

class TicketFaqController extends Controller
{
    private function staff(Request $request): string {
        $role=TicketAccess::role($request->user());
        abort_unless(in_array($role,['leader','member'],true),403);
        abort_if(preg_match('/disabled|inactive|terminated/i',$request->user()->status ?? ''),403);
        return $role;
    }
    private function supervisor(Request $request): void {
        abort_unless($this->staff($request)==='leader',403);
    }
    public function show(Request $request,TicketFaq $faq) {
        abort_unless($faq->published,404);
        return Inertia::render('Tickets/FaqAnswer',['canViewLeaderboard'=>TicketAccess::canViewLeaderboard($request->user()),'faq'=>$faq->only(['id','category','question','answer','version','checklist_enabled','troubleshooting_steps']),
            'questions'=>TicketFaq::where('published',true)->inCategoryOrder()->get(['id','category','question'])]);
    }
    public function index(Request $request) {
        $supervisor=$this->staff($request)==='leader';
        return Inertia::render('Tickets/FaqAdmin',[
            'faqs'=>TicketFaq::inCategoryOrder()->get(), 'categories'=>config('ticketing.categories'),
            'canPublish'=>$supervisor,
            'editRequests'=>TicketFaqEditRequest::with(['faq:id,question,deleted_at','reviewer:id,name'])
                ->where('submitted_by',$request->user()->id)->latest('id')->limit(20)->get(),
            'pendingCount'=>$supervisor ? TicketFaqEditRequest::where('status','pending')->count() : 0,
        ]);
    }
    private function data(Request $request,bool $publish,?TicketFaq $faq=null): array {
        $enabled=$request->has('checklist_enabled') ? $request->boolean('checklist_enabled') : (bool)$faq?->checklist_enabled;
        return $request->validate(['category'=>['required',Rule::in(config('ticketing.categories'))],
            'question'=>['required','string','max:255'], 'answer'=>['required','string','max:20000'],
            'affected_asset'=>['nullable','string','max:255'], 'ticket_description'=>['nullable','string','max:10000'],
            // Optional steps are content: member changes are proposed, never applied directly.
            'checklist_enabled'=>['sometimes','boolean'],
            'troubleshooting_steps'=>[Rule::requiredIf($enabled),'array','list','max:20'],
            'troubleshooting_steps.*'=>['required','string','max:1000'],
            // Publication is never part of a member's proposed change.
            'published'=>$publish ? ['required','boolean'] : ['missing']]);
    }
    private function checkVersion(TicketFaq $faq,int $version): void {
        if ($faq->version!==$version) throw ValidationException::withMessages(['version'=>'This FAQ changed. Reload it before continuing.']);
    }
    private function supersede(TicketFaq $faq,Request $request,?int $except=null): void {
        TicketFaqEditRequest::where('ticket_faq_id',$faq->id)->where('status','pending')
            ->when($except,fn($query)=>$query->where('id','!=',$except))
            ->update(['status'=>'superseded','reviewed_by'=>$request->user()->id,'reviewed_at'=>now(),
                'review_note'=>'The FAQ was changed or deleted. Submit a new edit against the latest version.','updated_at'=>now()]);
    }
    public function store(Request $request) {
        $supervisor=$this->staff($request)==='leader';
        $data=$this->data($request,$supervisor);
        DB::transaction(function () use ($data,$request,$supervisor) {
            if ($supervisor) {
                $faq=TicketFaq::create($data);
                LoggerService::log('Ticket FAQs','Create','Created FAQ #'.$faq->id,userId:$request->user()->id);
            } else {
                // A proposal has no FAQ ID until approval; it cannot appear in the library or help.
                $edit=TicketFaqEditRequest::create(['request_type'=>'create','ticket_faq_id'=>null,'submitted_by'=>$request->user()->id,
                    'base_version'=>0,'original'=>[],'proposed'=>$data]);
                LoggerService::log('Ticket FAQs','Submit Creation','Submitted new FAQ request #'.$edit->id,userId:$request->user()->id);
            }
        });
        return back()->with('success',$supervisor?'FAQ saved.':'New FAQ submitted for supervisor approval.');
    }
    public function update(Request $request,TicketFaq $faq) {
        $supervisor=$this->staff($request)==='leader';
        $data=$this->data($request,$supervisor,$faq);
        $version=$request->validate(['version'=>['required','integer','min:1']])['version'];
        DB::transaction(function () use ($request,$faq,$supervisor,$data,$version) {
            // Lock the FAQ before its requests in every write path to avoid lost updates.
            $locked=TicketFaq::whereKey($faq->id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($locked,(int)$version);
            if ($supervisor) {
                $locked->fill($data);$locked->version++;$locked->save();
                $this->supersede($locked,$request);
                LoggerService::log('Ticket FAQs','Update','Updated FAQ #'.$locked->id,userId:$request->user()->id);
                return;
            }
            $original=$locked->only(TicketFaq::CONTENT_FIELDS);
            $proposed=array_replace($original,$data);
            if ($original===$proposed) throw ValidationException::withMessages(['question'=>'Change at least one FAQ field before requesting approval.']);
            if (TicketFaqEditRequest::where('ticket_faq_id',$locked->id)->where('submitted_by',$request->user()->id)->where('status','pending')->exists()) {
                throw ValidationException::withMessages(['question'=>'You already have a pending edit for this FAQ. Wait for its review.']);
            }
            $edit=TicketFaqEditRequest::create(['ticket_faq_id'=>$locked->id,'submitted_by'=>$request->user()->id,
                'base_version'=>$locked->version,'original'=>$original,'proposed'=>$proposed]);
            LoggerService::log('Ticket FAQs','Submit Edit','Submitted FAQ edit #'.$edit->id.' for FAQ #'.$locked->id,userId:$request->user()->id);
        });
        return back()->with('success',$supervisor ? 'FAQ saved.' : 'Edit submitted for supervisor approval. The current FAQ is unchanged.');
    }
    public function destroy(Request $request,TicketFaq $faq) {
        $this->supervisor($request);
        $version=$request->validate(['version'=>['required','integer','min:1']])['version'];
        DB::transaction(function () use ($faq,$version,$request) {
            $locked=TicketFaq::whereKey($faq->id)->lockForUpdate()->firstOrFail();
            $this->checkVersion($locked,(int)$version);
            $locked->delete();$this->supersede($locked,$request);
            LoggerService::log('Ticket FAQs','Delete','Deleted FAQ #'.$locked->id.': '.$locked->question,userId:$request->user()->id);
        });
        return back()->with('success','FAQ deleted.');
    }
    public function approvals(Request $request) {
        $this->supervisor($request);
        $status=$request->validate(['status'=>['nullable',Rule::in(['pending','approved','rejected','superseded','all'])]])['status'] ?? 'pending';
        return Inertia::render('Tickets/FaqApprovals',[
            'requests'=>TicketFaqEditRequest::with(['faq','author:id,name','reviewer:id,name'])
                ->when($status!=='all',fn($query)=>$query->where('status',$status))->latest('id')->paginate(10)->withQueryString(),
            'status'=>$status,
        ]);
    }
    public function review(Request $request,TicketFaqEditRequest $edit) {
        $this->supervisor($request);
        $data=$request->validate(['decision'=>['required',Rule::in(['approve','reject'])],
            'note'=>[$request->input('decision')==='reject' ? 'required' : 'nullable','string','max:5000']]);
        DB::transaction(function () use ($request,$edit,$data) {
            $faq=$edit->ticket_faq_id ? TicketFaq::withTrashed()->whereKey($edit->ticket_faq_id)->lockForUpdate()->firstOrFail() : null;
            $locked=TicketFaqEditRequest::whereKey($edit->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status==='pending',409,'This request has already been reviewed or superseded.');
            if ($data['decision']==='approve') {
                if ($locked->request_type==='create') {
                    // Approval creates a draft only; publication still requires the supervisor checkbox.
                    $faq=TicketFaq::create(\Illuminate\Support\Arr::only($locked->proposed,TicketFaq::CONTENT_FIELDS)+['published'=>false]);
                    $locked->ticket_faq_id=$faq->id;
                } else {
                abort_if($faq->trashed(),409,'This FAQ was deleted.');
                $this->checkVersion($faq,$locked->base_version);
                // Only content is approved. Publication stays exactly as the supervisor last set it.
                $faq->fill(\Illuminate\Support\Arr::only($locked->proposed,TicketFaq::CONTENT_FIELDS));
                $faq->version++;$faq->save();
                $this->supersede($faq,$request,$locked->id);
                }
            }
            $locked->update(['status'=>$data['decision']==='approve' ? 'approved' : 'rejected',
                'reviewed_by'=>$request->user()->id,'reviewed_at'=>now(),'review_note'=>$data['note'] ?? null]);
            LoggerService::log('Ticket FAQs','Review Edit',ucfirst($locked->status).' FAQ edit #'.$locked->id.' for FAQ #'.($faq?->id ?? 'new'),userId:$request->user()->id);
        });
        return back()->with('success',$data['decision']==='approve' ? 'FAQ edit approved and saved.' : 'FAQ edit rejected.');
    }
}
