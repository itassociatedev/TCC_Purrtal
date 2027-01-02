<?php

use App\Models\AccountabilityForm;
use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetAssignment;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountabilityForms;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use App\Support\MyAccountability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;

uses(RefreshDatabase::class);

/** Signed accountability forms: print, sign on paper, IT uploads the scan, the supervisor approves. */
beforeEach(function () {
    Storage::fake('local');
    $it = fn (string $role) => User::factory()->create([
        'department_id' => Department::firstOrCreate(['name' => 'IT'])->id,
        'role_id' => Role::firstOrCreate(['name' => $role])->id,
        'position_id' => AssetTestPositions::idFor($role),
    ]);
    $this->supervisor = $it('IT Supervisor');
    $this->associate = $it('IT Associate');
    $this->ana = User::factory()->create(['name' => 'Ana Cruz']);
    $this->ben = User::factory()->create(['name' => 'Ben Reyes']);
});

/** Given to these people, who accept it at once unless the test is about accepting. */
function formAssetFor(string $tag, array $people, ?User $leader = null, bool $accepted = true): Asset
{
    $asset = Asset::create(['name' => "Laptop {$tag}", 'asset_tag' => $tag, 'serial_no' => "SN-{$tag}", 'condition' => 'Good']);
    $ids = array_map(fn ($person) => $person->id, $people);
    app(AssetAccountabilityService::class)->assign($asset, $leader ? 'shared' : 'individual', $ids, $leader?->id, new AccountabilityContext(null, 'test'));
    if ($accepted) {
        AssetAssignment::where('asset_id', $asset->id)->update(['acknowledged_at' => now(), 'acknowledgment_method' => 'in_app']);
    }

    return $asset;
}

function signingOf(User $user): array
{
    return MyAccountability::for($user->fresh())->assets->mapWithKeys(fn ($asset) => [$asset->asset_tag => $asset->my_accountability['signing']])->all();
}

function pdfScan(string $name = 'scan.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< >>\nendobj\ntrailer\n<< >>\n%%EOF");
}

function uploadScan($test, AccountabilityForm $form, User $by, ?array $files = null)
{
    return $test->actingAs($by)->post(route('admin.assets.forms.upload', $form), ['files' => $files ?? [pdfScan()]]);
}

function seen(AccountabilityForm $form): string
{
    return $form->fresh()->uploaded_at->toIso8601String();
}

test('the whole flow: printed, uploaded by IT, approved by the supervisor, signed', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    formAssetFor('MKT-00002', [$this->ana]);

    $pdf = $this->actingAs($this->associate)->get(route('admin.assets.forms.print', $this->ana))->assertOk()->getContent();
    $form = AccountabilityForm::sole();
    expect($pdf)->toContain("Form No. {$form->number()}")->toContain('MKT-00001')->toContain('MKT-00002')
        ->and(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed', 'MKT-00002' => 'not_signed']);

    uploadScan($this, $form, $this->associate)->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'waiting', 'MKT-00002' => 'waiting'])
        ->and($this->supervisor->notifications()->count())->toBe(1);
    $this->actingAs($this->supervisor)->get(route('admin.assets.forms.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('waitingSignedForms', 1)->where('people.data.0.waiting', 2)->etc());

    $this->post(route('admin.assets.forms.approve', $form), ['seen' => seen($form)])->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'signed'])
        ->and($form->fresh()->decided_by)->toBe($this->supervisor->id)
        ->and($this->ana->notifications()->latest()->first()->data['message'])->toContain('approved');
});

test('an asset added later is the only one not signed, and the next form still prints everything', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $first = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    formAssetFor('MKT-00002', [$this->ana]);
    // Uploaded after the list changed: it covers only what the paper shows.
    uploadScan($this, $first, $this->supervisor);

    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'not_signed']);
    $pdf = $this->actingAs($this->associate)->get(route('admin.assets.forms.print', $this->ana))->getContent();
    $second = AccountabilityForm::latest('id')->first();
    expect($pdf)->toContain($second->number())->toContain('MKT-00001')->toContain('MKT-00002');

    // What was signed stays signed on its own form while the new form waits, when it is returned, and after it is approved.
    uploadScan($this, $second, $this->associate);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'waiting']);
    $this->getJson(route('admin.assets.forms.show', $second))->assertJsonPath('items.0.other_form', $first->number())->assertJsonPath('items.1.other_form', null);
    $this->actingAs($this->supervisor)->post(route('admin.assets.forms.return', $second), ['seen' => seen($second), 'reason' => 'Blurred']);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'not_signed']);
    uploadScan($this, $second, $this->supervisor);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'signed'])
        ->and(AssetAssignment::where('asset_tag', 'MKT-00001')->sole()->signed_form_id)->toBe($first->id);

    // Nothing left to sign: the approved paper prints again, without a new number.
    expect(app(AccountabilityForms::class)->print($this->ana, $this->ana)->id)->toBe($second->id);

    // Undoing the first approval leaves its asset signed, because the second paper lists it too.
    $this->post(route('admin.assets.forms.return', $first), ['seen' => seen($first), 'reason' => 'Wrong scan'])->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'signed']);
    $this->post(route('admin.assets.forms.return', $second), ['seen' => seen($second), 'reason' => 'Wrong scan']);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed', 'MKT-00002' => 'not_signed']);
});

test('a transferred asset leaves the signed list, keeps its old signature, and the new holder has to sign', function () {
    $asset = formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->supervisor);

    app(AssetAccountabilityService::class)->assign($asset->fresh(), 'individual', [$this->ben->id], $this->ben->id, new AccountabilityContext(null, 'test'));

    expect(signingOf($this->ana))->toBe([])->and(signingOf($this->ben))->toBe(['MKT-00001' => 'to_accept'])
        ->and(AssetAssignment::where('user_id', $this->ana->id)->sole()->signed_form_id)->toBe($form->id);

    // Given back to Ana later: a new period, so they accept and sign again.
    app(AssetAccountabilityService::class)->assign($asset->fresh(), 'individual', [$this->ana->id], $this->ana->id, new AccountabilityContext(null, 'test'));
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'to_accept']);
});

test('the same list keeps its form number and a changed list gets a new one', function () {
    $asset = formAssetFor('MKT-00001', [$this->ana]);
    $forms = app(AccountabilityForms::class);
    $first = $forms->print($this->ana, $this->ana);
    expect($forms->print($this->ana, $this->associate)->id)->toBe($first->id);

    $asset->fresh()->update(['serial_no' => 'SN-NEW']);
    $second = $forms->print($this->ana, $this->ana);
    expect($second->id)->not->toBe($first->id)
        ->and($forms->pdf($first))->toContain('SN-MKT-00001')
        ->and($forms->pdf($second))->toContain('SN-NEW');
});

test('the leader signs for a shared asset, and each member when there is no leader', function () {
    $asset = formAssetFor('MKT-00001', [$this->ana, $this->ben], $this->ana);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed'])->and(signingOf($this->ben))->toBe(['MKT-00001' => 'leader_signs']);

    uploadScan($this, app(AccountabilityForms::class)->print($this->ana, $this->ana), $this->supervisor);
    expect(signingOf($this->ben))->toBe(['MKT-00001' => 'leader_signs']);
    // A member's own form lists the shared asset, and does not count as the leader's signature.
    $own = app(AccountabilityForms::class)->print($this->ben, $this->ben);
    uploadScan($this, $own, $this->associate);
    expect($own->items->pluck('asset_tag')->all())->toBe(['MKT-00001'])->and(signingOf($this->ben))->toBe(['MKT-00001' => 'leader_signs']);
    $this->actingAs($this->supervisor)->post(route('admin.assets.forms.return', $own), ['seen' => seen($own), 'reason' => 'x']);

    app(AssetAccountabilityService::class)->releaseUser($asset->fresh(), $this->ana, 'offboarded', new AccountabilityContext(null, 'test'));
    expect(signingOf($this->ben))->toBe(['MKT-00001' => 'not_signed']);

    config(['asset-accountability.signed_forms.shared_signer' => 'everyone']);
    formAssetFor('MKT-00002', [$this->ana, $this->ben], $this->ana);
    expect(signingOf($this->ben)['MKT-00002'])->toBe('not_signed');
});

test('a returned form can be uploaded again and its assets stay not signed', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->associate);
    $old = $form->fresh()->scans[0]['path'];
    uploadScan($this, $form, $this->associate)->assertSessionHasErrors('files');

    $this->actingAs($this->supervisor)->post(route('admin.assets.forms.return', $form), ['seen' => seen($form)])->assertSessionHasErrors('reason');
    $this->post(route('admin.assets.forms.return', $form), ['seen' => seen($form), 'reason' => 'No IT signature'])->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed'])
        ->and($this->associate->notifications()->latest()->first()->data['details'])->toContain('No IT signature');

    uploadScan($this, $form, $this->associate)->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($old);
    expect(Storage::disk('local')->allFiles('accountability-forms'))->toHaveCount(1)
        ->and(signingOf($this->ana))->toBe(['MKT-00001' => 'waiting']);
});

test('an approval of a scan that changed meanwhile is refused, and an approval can be undone', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->associate);
    $this->actingAs($this->supervisor)->post(route('admin.assets.forms.approve', $form), ['seen' => now()->subHour()->toIso8601String()])->assertSessionHasErrors('form');
    expect($form->fresh()->status)->toBe('waiting');

    $this->post(route('admin.assets.forms.approve', $form), ['seen' => seen($form)]);
    $this->post(route('admin.assets.forms.return', $form), ['seen' => seen($form), 'reason' => 'Wrong person'])->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed']);
});

test('only IT uploads, only the supervisor or a delegate approves', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);

    uploadScan($this, $form, $this->ana)->assertForbidden();
    $this->get(route('admin.assets.forms.show', $form))->assertRedirect();
    expect($form->fresh()->status)->toBe('printed');

    uploadScan($this, $form, $this->associate);
    $this->post(route('admin.assets.forms.approve', $form), ['seen' => seen($form)])->assertForbidden();
    $this->post(route('admin.assets.forms.return', $form), ['seen' => seen($form), 'reason' => 'x'])->assertForbidden();

    AssetApprovalDelegation::create(['supervisor_id' => $this->supervisor->id, 'associate_id' => $this->associate->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $this->post(route('admin.assets.forms.approve', $form), ['seen' => seen($form)])->assertSessionHasNoErrors();
    expect($form->fresh()->decided_for)->toBe($this->supervisor->id);
});

test('the supervisor can be made to wait for approval too', function () {
    config(['asset-accountability.signed_forms.supervisor_upload_needs_approval' => true]);
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->supervisor);
    expect($form->fresh()->status)->toBe('waiting');
});

test('a scan opens for its employee and IT, not for other employees', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->associate, [pdfScan(), UploadedFile::fake()->image('page2.png', 300, 400)])->assertSessionHasNoErrors();
    $url = fn (int $page) => route('accountability-forms.scan', ['form' => $form, 'index' => $page]);

    $this->actingAs($this->ana)->get($url(0))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get($url(1))->assertOk()->assertHeader('content-type', 'image/jpeg');
    $this->get($url(2))->assertNotFound();
    $this->actingAs($this->associate)->get($url(0))->assertOk();
    $this->actingAs($this->ben)->get($url(0))->assertForbidden();
});

test('a file that is not a scan is refused', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    // A real file: fake ones take their type from the name.
    file_put_contents($path = tempnam(sys_get_temp_dir(), 'scan'), '<script>alert(1)</script>');
    uploadScan($this, $form, $this->associate, [new UploadedFile($path, 'scan.pdf', 'application/pdf', null, true)])->assertSessionHasErrors('files.0');
    uploadScan($this, $form, $this->associate, [])->assertSessionHasErrors('files');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('IT finds a form by the number on the paper, and sees what was given after printing', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    formAssetFor('MKT-00002', [$this->ana]);

    $this->actingAs($this->associate);
    foreach ([$form->number(), strtolower($form->number()), (string) $form->id] as $typed) {
        $this->getJson(route('admin.assets.forms.find', ['number' => $typed]))->assertOk()
            ->assertJson(['number' => $form->number(), 'missing' => 1, 'items' => [['tag' => 'MKT-00001', 'still_held' => true]]]);
    }
    $this->getJson(route('admin.assets.forms.find', ['number' => 'AF-99999']))->assertNotFound();
    $this->getJson(route('admin.assets.forms.find', ['number' => 'hello']))->assertNotFound();
});

test('the employee list counts and filters by what is signed', function () {
    formAssetFor('MKT-00001', [$this->ana]);
    formAssetFor('MKT-00002', [$this->ben]);
    formAssetFor('MKT-00003', [$this->ana, $this->ben], $this->ana);
    uploadScan($this, app(AccountabilityForms::class)->print($this->ana, $this->ana), $this->supervisor);

    $names = fn (array $query) => collect($this->get(route('admin.assets.forms.index', $query))->assertOk()->viewData('page')['props']['people']['data'])
        ->mapWithKeys(fn ($row) => [$row->name ?? $row['name'] => [(int) (is_array($row) ? $row['signed'] : $row->signed), (int) (is_array($row) ? $row['not_signed'] : $row->not_signed)]])->all();
    expect($names([]))->toBe(['Ben Reyes' => [0, 1], 'Ana Cruz' => [2, 0]])
        ->and($names(['show' => 'not_signed']))->toBe(['Ben Reyes' => [0, 1]])
        ->and($names(['show' => 'signed']))->toBe(['Ana Cruz' => [2, 0]])
        ->and($names(['search' => 'ana']))->toBe(['Ana Cruz' => [2, 0]]);
    $this->getJson(route('admin.assets.forms.person', $this->ben))->assertOk()->assertJsonCount(2, 'assets');
    $this->get(route('admin.assets.forms.index', ['tab' => 'forms', 'search' => 'AF-00001']))->assertInertia(fn ($page) => $page->where('forms.total', 1)->etc());
    $this->getJson(route('admin.assets.accountability-history', Asset::where('asset_tag', 'MKT-00001')->first()))
        ->assertJsonPath('history.0.signed_form.number', 'AF-00001');
});

test('the switch shows older forms in two ways and can be switched back', function () {
    $forms = app(AccountabilityForms::class);
    $old = formAssetFor('MKT-00001', [$this->ana]);
    $first = $forms->print($this->ana, $this->ana);
    uploadScan($this, $first, $this->supervisor);
    formAssetFor('MKT-00002', [$this->ana]);
    $second = $forms->print($this->ana, $this->ana);
    uploadScan($this, $second, $this->associate);
    $saved = fn () => AssetAssignment::orderBy('id')->pluck('signed_form_id', 'id')->all();

    // id => [status, number of assets it covers, form that replaced it]
    $list = fn (array $query = []) => collect($this->actingAs($this->associate)->get(route('admin.assets.forms.index', ['tab' => 'forms', ...$query]))->assertOk()->viewData('page')['props']['forms']['data'])
        ->mapWithKeys(fn ($form) => [$form['id'] => [$form['status'], count($form['covers']), $form['replaced_by']]])->all();
    $number = fn () => $this->getJson(route('admin.assets.accountability-history', $old))->json('history.0.signed_form.number');
    $switch = fn (string $way) => $this->actingAs($this->associate)->post(route('admin.assets.forms.way'), ['way' => $way])->assertSessionHasNoErrors();

    // A new form that still waits replaces nothing.
    $switch('move');
    expect($list())->toBe([$second->id => ['waiting', 0, null], $first->id => ['approved', 1, null]]);
    $this->actingAs($this->supervisor)->post(route('admin.assets.forms.approve', $second), ['seen' => seen($second)]);
    $before = $saved();

    expect($list())->toBe([$second->id => ['approved', 2, null], $first->id => ['history', 0, $second->number()]])
        ->and($list(['show' => 'history']))->toHaveKeys([$first->id])->toHaveCount(1)
        ->and($list(['show' => 'approved']))->toHaveKeys([$second->id])->toHaveCount(1)
        ->and($number())->toBe($second->number());
    $this->getJson(route('admin.assets.forms.show', $first))->assertJsonPath('status', 'history')->assertJsonPath('items.0.other_form', $second->number());

    $switch('keep');
    expect($list())->toBe([$second->id => ['approved', 1, null], $first->id => ['approved', 1, null]])
        ->and($number())->toBe($first->number())->and($saved())->toBe($before);
    $this->getJson(route('admin.assets.forms.show', $second))->assertJsonPath('items.0.other_form', $first->number());
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'signed', 'MKT-00002' => 'signed']);

    $this->actingAs($this->ana)->post(route('admin.assets.forms.way'), ['way' => 'move']);
    expect(AccountabilityForms::way())->toBe('keep');
});

test('forms are found by number, person, asset, department, branch, status and date', function () {
    $sales = Department::create(['name' => 'Sales']);
    $this->ana->update(['department_id' => $sales->id, 'branch_id' => \App\Models\Branch::create(['name' => 'Makati', 'code' => 'MKT'])->id]);
    formAssetFor('MKT-00001', [$this->ana]);
    formAssetFor('MKT-00002', [$this->ben])->update(['serial_no' => '987654']);
    $this->travelTo('2026-12-01 23:30:00');
    $first = app(AccountabilityForms::class)->print($this->ana->fresh(), $this->ana);
    $this->travelTo('2026-12-15 09:00:00');
    $second = app(AccountabilityForms::class)->print($this->ben->fresh(), $this->ben);

    $found = function (array $filters, string $list = 'forms') {
        $rows = null;
        $this->actingAs($this->associate)->get(route('admin.assets.forms.index', ['tab' => $list, ...$filters]))->assertOk()
            ->assertInertia(function ($page) use (&$rows, $list) { $rows = collect($page->toArray()['props'][$list]['data'])->pluck('id')->sort()->values()->all(); });

        return $rows;
    };
    expect($found([]))->toBe([$first->id, $second->id])
        ->and($found(['search' => $first->number()]))->toBe([$first->id])
        ->and($found(['search' => (string) $second->id]))->toBe([$second->id])
        ->and($found(['search' => '987654']))->toBe([$second->id])
        ->and($found(['search' => 'MKT-00001']))->toBe([$first->id])
        ->and($found(['search' => 'Ben']))->toBe([$second->id])
        ->and($found(['department' => 'Sales']))->toBe([$first->id])
        ->and($found(['branch' => 'Makati']))->toBe([$first->id])
        ->and($found(['from' => '2026-12-01', 'to' => '2026-12-01']))->toBe([$first->id])
        ->and($found(['from' => '2026-12-02']))->toBe([$second->id])
        ->and($found(['search' => 'Ben', 'department' => 'Sales']))->toBe([])
        ->and($found(['show' => 'history']))->toBe([$first->id, $second->id])
        ->and($found(['department' => 'Sales'], 'people'))->toBe([$this->ana->id])
        ->and($found(['branch' => 'Makati'], 'people'))->toBe([$this->ana->id])
        ->and($found(['search' => '987654'], 'people'))->toBe([$this->ben->id]);
    $this->get(route('admin.assets.forms.index', ['from' => '2026-12-05', 'to' => '2026-12-01']))->assertSessionHasErrors('to');
});

test('an IT Intern cannot open, print for others, upload or approve, and cannot print their own form', function () {
    $intern = User::factory()->create([
        'department_id' => Department::firstOrCreate(['name' => 'IT'])->id,
        'role_id' => Role::firstOrCreate(['name' => 'IT Intern'])->id,
        'position_id' => AssetTestPositions::idFor('IT Intern'),
    ]);
    $asset = formAssetFor('MKT-00001', [$this->ana]);
    formAssetFor('MKT-00002', [$intern]);
    $form = app(AccountabilityForms::class)->print($this->ana, $this->ana);
    uploadScan($this, $form, $this->associate);
    AssetApprovalDelegation::create(['supervisor_id' => $this->supervisor->id, 'associate_id' => $intern->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);

    $blocked = fn ($response) => expect($response->status())->toBeIn([302, 403]);
    $this->actingAs($intern);
    foreach ([route('admin.assets.forms.index'), route('admin.assets.forms.show', $form), route('admin.assets.forms.find', ['number' => $form->number()]), route('admin.assets.forms.person', $this->ana),
        route('admin.assets.forms.print', $this->ana), route('admin.assets.forms.print-again', $form)] as $url) {
        $blocked($this->get($url));
        $blocked($this->getJson($url));
    }
    $this->get(route('accountability-forms.scan', ['form' => $form, 'index' => 0]))->assertForbidden();
    $blocked($this->post(route('admin.assets.forms.way'), ['way' => 'move']));
    $blocked($this->post(route('admin.assets.forms.approve', $form), ['seen' => seen($form)]));
    $own = app(AccountabilityForms::class)->print($intern, $intern);
    $blocked(uploadScan($this, $own, $intern));
    expect(AccountabilityForms::way())->toBe('keep')->and($form->fresh()->status)->toBe('waiting')->and($own->fresh()->status)->toBe('printed')
        ->and(App\Support\AssetAccess::capabilities($intern->fresh())['canViewSignedForms'])->toBeFalse()
        ->and($this->getJson(route('admin.assets.accountability-history', $asset))->getContent())->not->toContain('scans/');
    $blocked($this->get(route('admin.assets.forms.print', $intern)));
    $blocked($this->post(route('admin.assets.forms.remind', $this->ana)));
    $blocked($this->getJson(route('admin.assets.forms.more', ['offset' => 0, 'limit' => 5])));

    uploadScan($this, $own, $this->associate);
    $this->actingAs($intern)->get(route('accountability-forms.scan', ['form' => $own, 'index' => 0]))->assertOk();
});

test('the person accepts first, IT is told, and only then the form can be printed', function () {
    $intern = User::factory()->create(['department_id' => $this->associate->department_id, 'position_id' => AssetTestPositions::idFor('IT Intern')]);
    formAssetFor('MKT-00001', [$this->ana], accepted: false);
    formAssetFor('MKT-00002', [$this->ana], accepted: false);

    // One request for both, and it opens the list to accept.
    $asked = $this->ana->notifications()->get();
    expect($asked)->toHaveCount(1)->and($asked[0]->data['message'])->toBe('Accept your accountability for 2 assets');
    $this->actingAs($this->ana)->get($asked[0]->data['action_url'])->assertRedirect(route('profile.edit', ['accept' => 1]));
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'to_accept', 'MKT-00002' => 'to_accept']);

    $print = fn () => $this->actingAs($this->associate)->get(route('admin.assets.forms.print', $this->ana));
    $print()->assertStatus(409);
    expect(AccountabilityForm::count())->toBe(0);

    // Given after the list was opened, so it is not accepted with it. Somebody else's assignment never is.
    $shown = AssetAssignment::where('user_id', $this->ana->id)->pluck('id')->all();
    formAssetFor('MKT-00003', [$this->ana], accepted: false);
    formAssetFor('MKT-00004', [$this->ben], accepted: false);
    $foreign = AssetAssignment::where('user_id', $this->ben->id)->value('id');
    $this->actingAs($this->ana)->post(route('staff.assets.accept'), ['assignments' => [...$shown, $foreign]])->assertSessionHasNoErrors();
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'not_signed', 'MKT-00002' => 'not_signed', 'MKT-00003' => 'to_accept'])
        ->and(signingOf($this->ben))->toBe(['MKT-00004' => 'to_accept'])
        ->and($this->associate->notifications()->sole()->data['message'])->toBe('Ana Cruz accepted 2 assets')
        ->and($this->supervisor->notifications()->count())->toBe(1)
        ->and($intern->notifications()->count())->toBe(0)
        ->and($this->ana->unreadNotifications()->count())->toBe(1);
    $print()->assertStatus(409);

    $this->actingAs($this->ana)->post(route('staff.assets.accept'), ['assignments' => [AssetAssignment::where('asset_tag', 'MKT-00003')->value('id')]]);
    expect($this->ana->unreadNotifications()->count())->toBe(0);
    expect($print()->assertOk()->getContent())->toContain('MKT-00001')->toContain('MKT-00003');
    $this->actingAs($this->ana)->post(route('staff.assets.accept'), ['assignments' => $shown])->assertSessionHasErrors('assignments');
    $this->get(route('admin.assets.forms.print', $this->ana))->assertRedirect();
});

test('only the team leader accepts a shared asset, and a new leader is asked', function () {
    $asset = formAssetFor('MKT-00001', [$this->ana, $this->ben], $this->ana, accepted: false);
    expect(signingOf($this->ana))->toBe(['MKT-00001' => 'to_accept'])->and(signingOf($this->ben))->toBe(['MKT-00001' => 'leader_signs'])
        ->and($this->ana->notifications()->sole()->data)->toHaveKey('to_accept')
        ->and($this->ben->notifications()->sole()->data)->not->toHaveKey('to_accept');

    app(AssetAccountabilityService::class)->assign($asset->fresh(), 'shared', [$this->ana->id, $this->ben->id], $this->ben->id, new AccountabilityContext(null, 'test'));
    expect(signingOf($this->ben))->toBe(['MKT-00001' => 'to_accept'])
        ->and($this->ben->unreadNotifications()->where('data', 'like', '%"to_accept":true%')->count())->toBe(1);
});

test('IT filters who accepted and who did not, reminds them, and a disabled account does not block printing', function () {
    formAssetFor('MKT-00001', [$this->ana], accepted: false);
    formAssetFor('MKT-00002', [$this->ben]);
    $names = function (string $show) {
        $found = null;
        $this->actingAs($this->associate)->get(route('admin.assets.forms.index', ['show' => $show]))->assertOk()
            ->assertInertia(function ($page) use (&$found) { $found = collect($page->toArray()['props']['people']['data'])->pluck('name')->all(); });

        return $found;
    };
    expect($names('to_accept'))->toBe(['Ana Cruz'])->and($names('accepted'))->toBe(['Ben Reyes'])->and($names('not_signed'))->toBe(['Ben Reyes'])
        ->and($names(''))->toBe(['Ben Reyes', 'Ana Cruz']);

    $this->postJson(route('admin.assets.forms.remind', $this->ana))->assertOk()->assertJson(['asked' => true]);
    $this->postJson(route('admin.assets.forms.remind', $this->ben))->assertJson(['asked' => false]);
    $this->artisan('assets:ask-to-accept')->expectsOutput('1 people were asked to accept their assets.')->assertSuccessful();
    expect($this->ana->notifications()->count())->toBe(1);

    $this->ana->update(['status' => 'Disabled']);
    $this->get(route('admin.assets.forms.print', $this->ana))->assertOk();
});

test('the lists come in parts while scrolling, in the same order and with the same filters', function () {
    foreach (range(1, 33) as $number) {
        formAssetFor(sprintf('MKT-%05d', $number), [$person = User::factory()->create(['name' => sprintf('Person %02d', $number)])]);
        app(AccountabilityForms::class)->print($person, $this->associate);
    }
    $this->actingAs($this->associate);
    foreach (['people', 'forms'] as $tab) {
        $first = null;
        $this->get(route('admin.assets.forms.index', ['tab' => $tab]))->assertInertia(function ($page) use (&$first, $tab) { $first = $page->toArray()['props'][$tab]; });
        $rest = $this->getJson(route('admin.assets.forms.more', ['tab' => $tab, 'offset' => 30, 'limit' => 30]))->assertOk()->json();
        expect($first['total'])->toBe(33)->and($rest['total'])->toBe(33)->and($first['data'])->toHaveCount(30)->and($rest['data'])->toHaveCount(3)
            ->and(collect([...$first['data'], ...$rest['data']])->pluck('id')->unique())->toHaveCount(33);
    }
    $this->getJson(route('admin.assets.forms.more', ['search' => 'Person 07', 'offset' => 0, 'limit' => 30]))->assertJsonPath('total', 1);
    $this->getJson(route('admin.assets.forms.more', ['offset' => 0, 'limit' => 5000]))->assertUnprocessable();
    $this->actingAs($this->ana)->getJson(route('admin.assets.forms.more', ['offset' => 0, 'limit' => 5]))->assertRedirect();
});
