<?php
namespace App\Http\Controllers;
use App\Models\TicketFaq;
use App\Services\TicketAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
class TicketFaqController extends Controller
{
    private function supervisor(Request $request): void {
        // FAQ publishing follows the same position-based authority as ticket administration.
        abort_unless(TicketAccess::role($request->user()) === 'leader', 403);
    }
    public function show(TicketFaq $faq) {
        abort_unless($faq->published, 404);
        return Inertia::render('Tickets/FaqAnswer', ['faq'=>$faq->only(['id','category','question','answer']),
            'questions'=>TicketFaq::where('published',true)->orderBy('category')->orderBy('question')->get(['id','category','question'])]);
    }
    public function index(Request $request) {
        $this->supervisor($request);
        return Inertia::render('Tickets/FaqAdmin', ['faqs'=>TicketFaq::orderBy('category')->orderBy('question')->get(), 'categories'=>config('ticketing.categories')]);
    }
    private function data(Request $request): array {
        return $request->validate(['category'=>['required',Rule::in(config('ticketing.categories'))],
            'question'=>['required','string','max:255'], 'answer'=>['required','string','max:20000'],
            'affected_asset'=>['nullable','string','max:255'], 'ticket_description'=>['nullable','string','max:10000'],
            'published'=>['required','boolean']]);
    }
    public function store(Request $request) {
        $this->supervisor($request); TicketFaq::create($this->data($request)); return back();
    }
    public function update(Request $request, TicketFaq $faq) {
        $this->supervisor($request); $faq->update($this->data($request)); return back();
    }
}
