<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Models\{User,Position,TicketFaq};
use Illuminate\Support\Facades\Schema;
class TicketFaqTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        (require database_path('migrations/2026_11_26_000001_create_ticket_faqs_table.php'))->up();
        $this->withoutMiddleware();
    }
    private function loginPosition(string $name): void {
        $user=new User; $user->id=1; $position=new Position; $position->name=$name;
        $user->setRelation('position',$position); $this->actingAs($user);
    }
    private function data(): array {return ['category'=>'Hardware','question'=>'Monitor blank?','answer'=>'Check the power cable.','affected_asset'=>'Monitor','ticket_description'=>'Monitor remains blank.','published'=>true];}
    public function test_only_supervisor_can_manage_faqs(): void {
        foreach(['IT Associate','IT Intern','Receptionist','Executive Vice President'] as $position){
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
}
