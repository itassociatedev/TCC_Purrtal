<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Models\{User,Position,TicketFaq};
use Illuminate\Support\Facades\Schema;
class TicketFaqTest extends TestCase {
    use \Illuminate\Foundation\Testing\RefreshDatabase;
    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();
        // Keep route model binding and session middleware enabled for real HTTP workflow coverage.
    }
    private function loginPosition(string $name): void {
        $department=\App\Models\Department::firstOrCreate(['name'=>str_starts_with($name,'IT ')?'IT':'Operations']);
        $position=Position::firstOrCreate(['name'=>$name],['department_id'=>$department->id]);
        $user=User::withoutEvents(fn()=>User::factory()->create(['status'=>'Active','position_id'=>$position->id,'department_id'=>$department->id]));
        $this->actingAs($user);
    }
    private function data(): array {return ['category'=>'Hardware','question'=>'Monitor blank?','answer'=>'Check the power cable.','affected_asset'=>'Monitor','ticket_description'=>'Monitor remains blank.','published'=>true,'version'=>1];}
    public function test_non_it_cannot_manage_and_supervisor_can_create_directly(): void {
        foreach(['Receptionist','Executive Vice President'] as $position){
            $this->loginPosition($position);
            $this->post('/tickets/admin/faqs',$this->data())->assertForbidden();
            $this->get('/tickets/admin/faqs')->assertForbidden();
        }
        $this->loginPosition('IT Team Leader');
        $this->post('/tickets/admin/faqs',$this->data())->assertRedirect();
        $this->assertDatabaseCount('ticket_faqs',1);
    }
    public function test_invalid_categories_are_rejected_and_faq_can_be_unpublished(): void {
        $this->loginPosition('IT Team Leader');
        $this->post('/tickets/admin/faqs',array_replace($this->data(),['category'=>'Invalid']))->assertSessionHasErrors('category');
        $faq=TicketFaq::create($this->data());
        $this->patch('/tickets/admin/faqs/'.$faq->id,array_replace($this->data(),['published'=>false]))->assertRedirect();
        $this->get('/tickets/faq/'.$faq->id)->assertNotFound();
        $this->get('/tickets/faq/99999')->assertNotFound();
    }
    public function test_workbook_seed_is_complete_repeatable_and_preserves_supervisor_edits(): void {
        $this->seed(\Database\Seeders\TicketFaqSeeder::class);
        $this->assertDatabaseCount('ticket_faqs',50);
        foreach (config('ticketing.categories') as $category) {
            $this->assertSame(10,TicketFaq::where('category',$category)->where('published',true)->count());
        }
        $faq=TicketFaq::first();
        $faq->update(['answer'=>'Supervisor guidance','published'=>false]);
        $this->seed(\Database\Seeders\TicketFaqSeeder::class);
        $this->assertDatabaseCount('ticket_faqs',50);
        $this->assertSame('Supervisor guidance',$faq->fresh()->answer);
        $this->assertFalse($faq->fresh()->published);
    }
    public function test_faqs_follow_category_sequence_then_question_order(): void {
        foreach (array_reverse(config('ticketing.categories')) as $category) {
            TicketFaq::create(array_replace($this->data(),['category'=>$category,'question'=>'Z question']));
            TicketFaq::create(array_replace($this->data(),['category'=>$category,'question'=>'A question']));
        }
        $ordered=TicketFaq::inCategoryOrder()->get();
        $this->assertSame(config('ticketing.categories'),$ordered->pluck('category')->unique()->values()->all());
        foreach ($ordered->groupBy('category') as $questions) $this->assertSame(['A question','Z question'],$questions->pluck('question')->all());
    }

    private function proposal(TicketFaq $faq,array $extra=[]): array {
        return array_replace($faq->only(TicketFaq::CONTENT_FIELDS),['answer'=>'Updated troubleshooting guidance.','version'=>$faq->version],$extra);
    }
    public function test_all_it_positions_can_access_and_submit_edits_without_changing_live_content(): void {
        $faq=TicketFaq::create($this->data())->fresh();
        foreach (['IT Associate','IT Intern','IT Support'] as $position) {
            $this->loginPosition($position);
            $this->get('/tickets/admin/faqs')->assertOk()->assertInertia(fn($page)=>$page->where('canPublish',false)->has('faqs',1));
            $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq,['submitted_by'=>999,'status'=>'approved']))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('Check the power cable.',$faq->fresh()->answer);
            $this->assertTrue($faq->fresh()->published);
            $this->assertDatabaseHas('ticket_faq_edit_requests',['submitted_by'=>auth()->id(),'status'=>'pending','base_version'=>1]);
            $this->post('/tickets/admin/faqs',$this->data())->assertSessionHasErrors('published');
            $this->delete('/tickets/admin/faqs/'.$faq->id,['version'=>1])->assertForbidden();
            $this->get('/tickets/admin/faqs/approvals')->assertForbidden();
        }
    }
    public function test_staff_cannot_publish_or_review_their_own_request(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Intern');
        foreach ([true,false] as $published) $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq,['published'=>$published]))->assertSessionHasErrors('published');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertForbidden();
        $this->assertSame('pending',$edit->fresh()->status);
    }
    public function test_approval_applies_content_once_and_keeps_publication_unchanged(): void {
        foreach ([false,true] as $published) {
            $faq=TicketFaq::create(array_replace($this->data(),['published'=>$published]))->fresh();
            $this->loginPosition('IT Associate');
            $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
            $edit=\App\Models\TicketFaqEditRequest::latest('id')->firstOrFail();
            $this->loginPosition('IT Team Leader');
            $this->get('/tickets/admin/faqs/approvals')->assertOk()->assertInertia(fn($page)=>$page->component('Tickets/FaqApprovals')->has('requests.data',1));
            $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('Updated troubleshooting guidance.',$faq->fresh()->answer);
            $this->assertSame($published,$faq->fresh()->published);
            $this->assertSame(2,$faq->fresh()->version);
            $this->assertSame('approved',$edit->fresh()->status);
            $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertStatus(409);
            $this->assertSame(2,$faq->fresh()->version);
        }
    }
    public function test_rejection_requires_reason_and_author_can_resubmit(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Associate');$author=auth()->user();
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertSessionHasErrors('question');
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'reject'])->assertSessionHasErrors('note');
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'reject','note'=>'Please verify these steps first.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Check the power cable.',$faq->fresh()->answer);
        $this->assertSame('rejected',$edit->fresh()->status);
        $this->actingAs($author)->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ticket_faq_edit_requests',2);
    }
    public function test_supervisor_edits_supersede_pending_requests_and_stale_writes_fail(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Associate');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/'.$faq->id,array_replace($this->data(),['answer'=>'Supervisor correction']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('superseded',$edit->fresh()->status);
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertStatus(409);
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->data())->assertSessionHasErrors('version');
        $this->assertSame('Supervisor correction',$faq->fresh()->answer);
    }
    public function test_approving_one_request_supersedes_competing_edits(): void {
        $faq=TicketFaq::create($this->data())->fresh();
        foreach (['IT Associate','IT Intern'] as $position) {
            $this->loginPosition($position);$this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        }
        $edits=\App\Models\TicketFaqEditRequest::orderBy('id')->get();$this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/approvals/'.$edits[0]->id,['decision'=>'approve'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('superseded',$edits[1]->fresh()->status);
        $this->patch('/tickets/admin/faqs/approvals/'.$edits[1]->id,['decision'=>'approve'])->assertStatus(409);
    }
    public function test_deletion_hides_published_faq_and_keeps_request_audit(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Intern');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq))->assertRedirect()->assertSessionHasNoErrors();
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->loginPosition('IT Team Leader');
        $this->delete('/tickets/admin/faqs/'.$faq->id,['version'=>99])->assertSessionHasErrors('version');
        $this->delete('/tickets/admin/faqs/'.$faq->id,['version'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted('ticket_faqs',['id'=>$faq->id]);
        $this->get('/tickets/faq/'.$faq->id)->assertNotFound();
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->data())->assertNotFound();
        $this->assertSame('superseded',$edit->fresh()->status);
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertStatus(409);
        $this->assertDatabaseHas('system_logs',['module'=>'Ticket FAQs','action'=>'Delete']);
    }
    public function test_seeding_does_not_restore_deleted_faqs(): void {
        $this->seed(\Database\Seeders\TicketFaqSeeder::class);$faq=TicketFaq::first();$faq->delete();
        $this->seed(\Database\Seeders\TicketFaqSeeder::class);
        $this->assertSame(49,TicketFaq::count());$this->assertSame(50,TicketFaq::withTrashed()->count());
    }
    public function test_invalid_or_empty_edits_and_disabled_staff_are_rejected(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Associate');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq,['category'=>'invalid']))->assertSessionHasErrors('category');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq,['answer'=>'']))->assertSessionHasErrors('answer');
        $this->patch('/tickets/admin/faqs/'.$faq->id,$this->proposal($faq,['answer'=>$faq->answer]))->assertSessionHasErrors('question');
        auth()->user()->update(['status'=>'Disabled']);
        $this->get('/tickets/admin/faqs')->assertForbidden();
        $this->assertDatabaseCount('ticket_faq_edit_requests',0);
    }

    public function test_checklist_changes_require_approval_and_can_be_disabled(): void {
        $faq=TicketFaq::create($this->data())->fresh();$this->loginPosition('IT Intern');
        $proposal=$this->proposal($faq,['checklist_enabled'=>true,'troubleshooting_steps'=>['Check power.','Reconnect the display cable.']]);
        $this->patch('/tickets/admin/faqs/'.$faq->id,$proposal)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($faq->fresh()->checklist_enabled);
        $this->assertSame([],$faq->fresh()->troubleshooting_steps);
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($faq->fresh()->checklist_enabled);$this->assertSame($proposal['troubleshooting_steps'],$faq->fresh()->troubleshooting_steps);
        $this->get('/tickets/faq/'.$faq->id)->assertOk()->assertInertia(fn($page)=>$page->where('faq.checklist_enabled',true)->has('faq.troubleshooting_steps',2)->where('faq.version',2));
        $this->patch('/tickets/admin/faqs/'.$faq->id,array_replace($this->data(),['version'=>2,'checklist_enabled'=>false,'troubleshooting_steps'=>[]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($faq->fresh()->checklist_enabled);
    }
    public function test_enabled_checklists_require_nonempty_bounded_steps(): void {
        $this->loginPosition('IT Team Leader');
        foreach ([[],[''],array_fill(0,21,'Step'),[str_repeat('x',1001)],['named'=>'Step']] as $steps) {
            $this->post('/tickets/admin/faqs',array_replace($this->data(),['checklist_enabled'=>true,'troubleshooting_steps'=>$steps]))->assertSessionHasErrors();
        }
        $this->post('/tickets/admin/faqs',array_replace($this->data(),['checklist_enabled'=>true]))->assertSessionHasErrors('troubleshooting_steps');
        $this->assertDatabaseCount('ticket_faqs',0);
        $faq=TicketFaq::create(array_replace($this->data(),['checklist_enabled'=>true,'troubleshooting_steps'=>['Check power.']]))->fresh();
        $this->patch('/tickets/admin/faqs/'.$faq->id,array_replace($this->data(),['troubleshooting_steps'=>[]]))->assertSessionHasErrors('troubleshooting_steps');
        $this->assertSame(['Check power.'],$faq->fresh()->troubleshooting_steps);
    }

    public function test_members_propose_new_faqs_and_approval_creates_only_one_unpublished_draft(): void {
        $this->loginPosition('IT Associate');$payload=$this->data();unset($payload['published']);
        $this->post('/tickets/admin/faqs',$payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ticket_faqs',0);
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->assertSame('create',$edit->request_type);$this->assertNull($edit->ticket_faq_id);
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertForbidden();
        $this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertRedirect()->assertSessionHasNoErrors();
        $faq=TicketFaq::firstOrFail();$this->assertFalse($faq->published);$this->assertSame($faq->id,$edit->fresh()->ticket_faq_id);
        $this->get('/tickets/faq/'.$faq->id)->assertNotFound();
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'approve'])->assertStatus(409);$this->assertDatabaseCount('ticket_faqs',1);
    }
    public function test_rejecting_new_faq_request_does_not_create_faq(): void {
        $this->loginPosition('IT Intern');$payload=$this->data();unset($payload['published']);
        $this->post('/tickets/admin/faqs',$payload)->assertRedirect()->assertSessionHasNoErrors();
        $edit=\App\Models\TicketFaqEditRequest::firstOrFail();$this->loginPosition('IT Team Leader');
        $this->patch('/tickets/admin/faqs/approvals/'.$edit->id,['decision'=>'reject','note'=>'Needs more details.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ticket_faqs',0);$this->assertSame('rejected',$edit->fresh()->status);
    }
}
