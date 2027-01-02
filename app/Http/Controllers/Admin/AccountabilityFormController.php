<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountabilityForm;
use App\Models\AccountabilityFormItem;
use App\Models\AssetAssignment;
use App\Models\Branch;
use App\Models\Department;
use App\Models\User;
use App\Services\AccountabilityForms;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Accountability Forms: who signed for which assets, IT's uploads of the signed paper, and the supervisor's approval. */
class AccountabilityFormController extends Controller
{
    /** Rows sent at a time; the page asks for more while scrolling. */
    private const ROWS = 30;
    private const MOST_ROWS = 200;

    public function __construct(private AccountabilityForms $forms)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewSignedForms($user), 403);
        $filters = $this->filters($request);
        $tab = $filters['tab'];

        return Inertia::render('Admin/AccountabilityForms', [
            'filters' => $filters,
            'departments' => fn () => Department::orderBy('name')->pluck('name')->unique()->values(),
            'branches' => fn () => Branch::orderBy('name')->pluck('name')->unique()->values(),
            'way' => AccountabilityForms::way(),
            'waitingCount' => AccountabilityForm::where('status', AccountabilityForm::WAITING)->count(),
            'people' => $tab === 'people' ? $this->people($filters) : null,
            'forms' => $tab === 'people' ? null : $this->formList($filters),
            'totals' => fn () => $this->totals(),
            'canUpload' => AssetAccess::canUploadSignedForms($user),
            'canDecide' => AssetAccess::canDecideSignedForms($user),
            'uploadsWithoutApproval' => AccountabilityForms::uploadsWithoutApproval($user),
        ]);
    }

    /** The next rows of the list on screen. */
    public function more(Request $request)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403);
        $filters = $this->filters($request);
        ['offset' => $offset, 'limit' => $limit] = $request->validate(['offset' => ['required', 'integer', 'min:0'], 'limit' => ['required', 'integer', 'min:1', 'max:'.self::MOST_ROWS]]);

        return response()->json($filters['tab'] === 'people' ? $this->people($filters, (int) $offset, (int) $limit) : $this->formList($filters, (int) $offset, (int) $limit));
    }

    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['people', 'waiting', 'forms'])],
            'search' => ['nullable', 'string', 'max:120'],
            'show' => ['nullable', Rule::in(['to_accept', 'accepted', 'not_signed', 'waiting', 'signed', 'printed', 'approved', 'history', 'returned'])],
            'department' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tab = $filters['tab'] ?? 'people';
        $filters = [
            'tab' => $tab, 'search' => trim($filters['search'] ?? ''), 'show' => $filters['show'] ?? '',
            'department' => $filters['department'] ?? '', 'branch' => $filters['branch'] ?? '', 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '',
        ];
        // Way 1 has no history, so after a switch this filter would only show an empty list.
        if ($filters['show'] === 'history' && AccountabilityForms::way() === AccountabilityForms::KEEP) {
            $filters['show'] = '';
        }

        return $filters;
    }

    /** Everyone who holds an asset, with how much of it is signed. */
    private function people(array $filters, int $offset = 0, int $limit = self::ROWS): array
    {
        ['search' => $search, 'show' => $show] = $filters;

        $query = DB::query()->fromSub($this->rows(), 'held')
            ->join('users', 'users.id', '=', 'held.user_id')
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->leftJoin('branches', 'branches.id', '=', 'users.branch_id')
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => collect(['users.name', 'departments.name', 'branches.name'])
                ->each(fn ($column) => $match->orWhere($column, 'like', "%{$search}%"))
                ->pipe(fn () => $match->orWhereIn('users.id', DB::table('asset_assignments as a')->join('assets', 'assets.id', '=', 'a.asset_id')
                    ->whereNull('a.released_at')->whereNotNull('a.user_id')->where(fn ($asset) => $asset->where('assets.asset_tag', 'like', "%{$search}%")->orWhere('assets.serial_no', 'like', "%{$search}%"))
                    ->select('a.user_id')))))
            ->when($filters['department'] !== '', fn ($query) => $query->where('departments.name', $filters['department']))
            ->when($filters['branch'] !== '', fn ($query) => $query->where('branches.name', $filters['branch']))
            ->groupBy('users.id', 'users.name', 'users.status', 'departments.name', 'branches.name')
            ->select(['users.id', 'users.name', 'users.status', 'departments.name as department', 'branches.name as branch'])
            ->selectRaw($this->sums())
            // Shared assets someone else signs for are not counted.
            ->havingRaw(match ($show) {
                'to_accept' => $this->sum('to_accept').' > 0',
                'accepted' => $this->sum('to_accept').' = 0 and '.$this->sum('leader_signs').' < count(*)',
                'not_signed' => $this->sum('not_signed').' > 0',
                'waiting' => $this->sum('waiting').' > 0',
                'signed' => $this->sum('signed').' > 0 and '.$this->sum('to_accept').' = 0 and '.$this->sum('not_signed').' = 0 and '.$this->sum('waiting').' = 0',
                default => $this->sum('leader_signs').' < count(*)',
            })
            // Ready to print first, then whoever still has something to do.
            ->orderByRaw('case when '.$this->sum('to_accept').' > 0 then 1 when '.$this->sum('not_signed').' > 0 then 0 when '.$this->sum('waiting').' > 0 then 2 else 3 end')
            ->orderByRaw($this->sum('not_signed').' + '.$this->sum('to_accept').' desc')->orderBy('users.name')->orderBy('users.id');

        return ['total' => $query->getCountForPagination(), 'data' => $query->offset($offset)->limit($limit)->get()];
    }

    private function rows()
    {
        return DB::table('asset_assignments as r')->whereNull('r.released_at')->whereNotNull('r.user_id')
            ->selectRaw('r.user_id, '.AccountabilityForms::stateSql().' as state');
    }

    private function sum(string $state): string
    {
        return "sum(case when held.state = '{$state}' then 1 else 0 end)";
    }

    private function sums(): string
    {
        return collect(['signed', 'waiting', 'not_signed', 'to_accept'])->map(fn ($state) => $this->sum($state)." as {$state}")->implode(', ');
    }

    private function totals(): array
    {
        $totals = DB::query()->fromSub($this->rows(), 'held')->selectRaw($this->sums())->first();

        return collect((array) $totals)->map(fn ($count) => (int) $count)->all();
    }

    private function formList(array $filters, int $offset = 0, int $limit = self::ROWS): array
    {
        ['tab' => $tab, 'search' => $search, 'show' => $show] = $filters;
        // The date each row shows: when it was printed, uploaded, or decided.
        $date = DB::raw("case status when '".AccountabilityForm::PRINTED."' then printed_at when '".AccountabilityForm::WAITING."' then uploaded_at else decided_at end");

        $history = AccountabilityForms::historySql();
        $query = AccountabilityForm::with(['uploadedBy:id,name', 'decidedBy:id,name'])->withCount('items')->selectRaw("{$history} as is_history")
            ->when($tab === 'waiting', fn ($query) => $query->where('status', AccountabilityForm::WAITING)->orderBy('uploaded_at')->orderBy('id'),
                fn ($query) => $query->latest('id')->when(in_array($show, ['printed', 'waiting', 'approved', 'returned'], true), fn ($match) => $match->where('status', $show))
                    ->when($show === 'approved', fn ($match) => $match->whereRaw("not {$history}"))->when($show === 'history', fn ($match) => $match->whereRaw($history)))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $this->matchForm($match, $search)))
            ->when($filters['department'] !== '', fn ($query) => $query->where('department', $filters['department']))
            ->when($filters['branch'] !== '', fn ($query) => $query->where('branch', $filters['branch']))
            ->when($filters['from'] !== '', fn ($query) => $query->where($date, '>=', "{$filters['from']} 00:00:00"))
            ->when($filters['to'] !== '', fn ($query) => $query->where($date, '<', Carbon::parse($filters['to'])->addDay()->format('Y-m-d 00:00:00')));
        $total = $query->toBase()->getCountForPagination();
        $page = $query->offset($offset)->limit($limit)->get();
        $covers = $this->covers($page);
        $newest = AccountabilityForm::whereIn('user_id', $page->where('is_history', true)->pluck('user_id')->unique())
            ->where('status', AccountabilityForm::APPROVED)->groupBy('user_id')->selectRaw('user_id, max(id) as newest')->pluck('newest', 'user_id');

        return ['total' => $total, 'data' => $page->map(fn (AccountabilityForm $form) => [
            ...$this->summary($form),
            'covers' => $covers->get($form->id, []),
            'replaced_by' => $form->is_history ? AccountabilityForm::numberFor((int) $newest[$form->user_id]) : null,
        ])->values()];
    }

    /** By form number, by person, or by an asset on the paper. Plain digits can be a form number or a whole serial number. */
    private function matchForm($query, string $search): void
    {
        $number = AccountabilityForm::idFrom($search);
        if ($number && !ctype_digit($search)) {
            $query->whereKey($number);

            return;
        }
        [$operator, $text] = $number ? ['=', $search] : ['like', "%{$search}%"];
        $query->where('user_name', $operator, $text)->when($number, fn ($match) => $match->orWhere('id', $number))
            ->orWhereIn('id', AccountabilityFormItem::where(fn ($item) => collect(['asset_tag', 'name', 'serial_no'])
                ->each(fn ($column) => $item->orWhere($column, $operator, $text)))->select('form_id'));
    }

    /** Names of the assets that are under each approved form now. */
    private function covers($forms)
    {
        $items = AccountabilityFormItem::whereIn('form_id', $forms->where('status', AccountabilityForm::APPROVED)->pluck('id'))
            ->whereHas('assignment', fn ($row) => $row->whereNull('released_at'))->orderBy('asset_tag')->get(['form_id', 'assignment_id', 'name']);
        $current = AccountabilityForms::currentForms($items->pluck('assignment_id')->unique());

        return $items->filter(fn ($item) => (int) $current->get($item->assignment_id) === (int) $item->form_id)
            ->groupBy('form_id')->map(fn ($group) => $group->pluck('name')->all());
    }

    /** Switches between the two ways for older forms. Nothing that is saved changes. */
    public function way(Request $request)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403);
        AccountabilityForms::useWay($request->validate(['way' => ['required', Rule::in([AccountabilityForms::KEEP, AccountabilityForms::MOVE])]])['way']);

        return back();
    }

    private function summary(AccountabilityForm $form): array
    {
        return [
            'id' => $form->id,
            'number' => $form->number(),
            'person' => $form->user_name,
            'department' => $form->department,
            'branch' => $form->branch,
            'status' => $form->is_history ? 'history' : $form->status,
            'assets' => $form->items_count,
            'printed_at' => $form->printed_at?->toIso8601String(),
            'uploaded_at' => $form->uploaded_at?->toIso8601String(),
            'uploaded_by' => $form->uploadedBy?->name,
            'decided_at' => $form->decided_at?->toIso8601String(),
            'decided_by' => $form->decidedBy?->name,
            'return_reason' => $form->return_reason,
        ];
    }

    /** One form, with its scan and what became of each asset since it was printed. */
    public function show(Request $request, AccountabilityForm $form)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403);
        $form->load(['items.assignment', 'uploadedBy:id,name', 'decidedBy:id,name'])->loadCount('items');
        $form->is_history = AccountabilityForm::whereKey($form->id)->whereRaw(AccountabilityForms::historySql())->exists();
        $current = AccountabilityForms::currentForms($form->items->pluck('assignment_id'));

        return response()->json([
            ...$this->summary($form),
            'scans' => AccountabilityForms::scanUrls($form),
            'items' => $form->items->map(fn ($item) => [
                'id' => $item->id,
                'tag' => $item->asset_tag,
                'name' => $item->name,
                'serial_no' => $item->serial_no,
                'type' => $item->accountability_type,
                'still_held' => $item->assignment->released_at === null,
                // The other form this asset is signed on.
                'other_form' => ($other = (int) $current->get($item->assignment_id)) && $other !== $form->id ? AccountabilityForm::numberFor($other) : null,
            ])->sortBy('tag', SORT_NATURAL)->values(),
            // Given after printing, so not on this paper.
            'missing' => $form->user_id && $form->status !== AccountabilityForm::APPROVED
                ? AccountabilityForms::states($form->user_id)->intersect([AccountabilityForms::NOT_SIGNED, AccountabilityForms::TO_ACCEPT])
                    ->except($form->items->pluck('assignment_id')->all())->count()
                : 0,
        ]);
    }

    /** Form number typed from the paper. */
    public function find(Request $request)
    {
        abort_unless(AssetAccess::canUploadSignedForms($request->user()), 403);
        $id = AccountabilityForm::idFrom((string) $request->query('number'));
        $form = $id ? AccountabilityForm::find($id) : null;

        return $form
            ? $this->show($request, $form)
            : response()->json(['message' => 'No form has this number. Check the number at the bottom of the paper.'], 404);
    }

    /** What one employee holds now, in groups, and whether their form can be printed. */
    public function person(Request $request, User $user)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403);
        $states = AccountabilityForms::states($user->id);
        $forms = AccountabilityForms::formsOf($states->keys());

        return response()->json([
            'to_accept' => AccountabilityForms::toAccept($user),
            'assets' => AssetAssignment::with('asset:id,name,serial_no')->whereIn('id', $states->keys())->get()
                ->map(fn (AssetAssignment $row) => [
                    'id' => $row->id,
                    'tag' => $row->asset_tag,
                    'name' => $row->asset?->name,
                    'serial_no' => $row->asset?->serial_no,
                    'type' => $row->accountability_type,
                    'assigned_at' => $row->assigned_at?->toIso8601String(),
                    'accepted_at' => $row->acknowledged_at?->toIso8601String(),
                    'state' => $states[$row->id],
                    'form' => $forms->get($row->id),
                ])->sortBy('tag', SORT_NATURAL)->values(),
        ]);
    }

    public function remind(Request $request, User $user)
    {
        abort_unless(AssetAccess::canUploadSignedForms($request->user()), 403);

        return response()->json(['asked' => AccountabilityForms::askToAccept($user)]);
    }

    public function print(Request $request, User $user)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403, 'Only IT can print the accountability form of someone else.');
        abort_if(AccountabilityForms::toAccept($user) > 0, 409, "{$user->name} has to accept their assets on the site first. Then the form can be printed.");
        $form = $this->forms->print($user, $request->user());
        abort_unless($form, 404, "{$user->name} is not accountable for any asset now.");

        return $this->paper($form);
    }

    /** The same paper again, for example when it got lost. */
    public function printAgain(Request $request, AccountabilityForm $form)
    {
        abort_unless(AssetAccess::canViewSignedForms($request->user()), 403);

        return $this->paper($form);
    }

    private function paper(AccountabilityForm $form)
    {
        return response($this->forms->pdf($form), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$form->number().'-'.Str::slug($form->user_name).'.pdf"',
        ]);
    }

    public function upload(Request $request, AccountabilityForm $form)
    {
        abort_unless(AssetAccess::canUploadSignedForms($request->user()), 403, 'Only IT can upload signed forms.');
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'files.required' => 'Choose the scan of the signed form.',
            'files.max' => 'Send at most 10 files at once.',
            'files.*.mimes' => 'Only PDF, JPG, PNG and WebP files can be used.',
            'files.*.max' => 'Each file can be at most 10 MB.',
            'files.*.uploaded' => 'A file did not arrive complete. It may be too large for the server.',
        ]);
        $form = $this->forms->upload($form, array_values($request->file('files')), $request->user());

        return back()->with('success', $form->status === AccountabilityForm::APPROVED
            ? "{$form->number()} is saved. Its assets are now signed."
            : "{$form->number()} is uploaded and waits for the supervisor.");
    }

    public function approve(Request $request, AccountabilityForm $form)
    {
        $this->authorizeDecision($request);
        $this->forms->approve($form, $request->user(), $request->validate(['seen' => ['required', 'string']])['seen']);

        return back()->with('success', "{$form->number()} is approved. Its assets are now signed.");
    }

    public function returnToIt(Request $request, AccountabilityForm $form)
    {
        $this->authorizeDecision($request);
        $data = $request->validate(['seen' => ['required', 'string'], 'reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Write what has to be fixed.']);
        $this->forms->returnToIt($form, $request->user(), trim($data['reason']), $data['seen']);

        return back()->with('success', "{$form->number()} is returned to IT.");
    }

    private function authorizeDecision(Request $request): void
    {
        abort_unless(AssetAccess::canDecideSignedForms($request->user()), 403, 'Only the IT Supervisor can approve signed forms.');
    }

    /** A page of the signed paper: for IT, whoever approves, and the employee it belongs to. */
    public function scan(Request $request, AccountabilityForm $form, int $index)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewSignedForms($user) || ($form->user_id && (int) $form->user_id === (int) $user->id), 403);
        $scan = ($form->scans ?? [])[$index] ?? null;
        abort_unless($scan && Storage::disk('local')->exists($scan['path']), 404);

        return Storage::disk('local')->response($scan['path'], $form->number().'-'.($index + 1).'.'.pathinfo($scan['path'], PATHINFO_EXTENSION), [
            'Content-Type' => $scan['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
