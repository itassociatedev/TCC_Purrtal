<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetImportBatch;
use App\Models\User;
use App\Services\AssetArchiver;
use App\Support\AccountabilityContext;
use App\Services\AssetAccountabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** The "GH Merged Asset Masterlist" format: Sticker Code + T-Number, no asset tags, and a corrected copy of the list. */
class AssetMasterlistImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = [null, 'Sticker Code', 'T-Number', 'Asset Name', 'Serial No.', 'NONCURRENT/SUPPLIES', 'Branch', 'Department', 'Area', 'Assigned Personnel', 'Assigned/Unassigned', 'Status', 'Condition', 'Purchased Date', 'Qty', 'Unit Value', 'Total Value', 'Verification Flag', 'Remarks'];

    private ?User $admin = null;

    private function row(string $sticker, string $t, ?string $name, array $extra = []): array
    {
        return array_values(array_replace([
            null, $sticker, $t, $name, null, 'SUPPLIES', 'Greenhills', null, 'Treatment Room', null,
            '=IF(D3="","",IF(J3="","Unassigned","Assigned"))', 'Active', 'Good', null, 1, null, '=IF(OR(O3="",P3=""),"",O3*P3)', '', '',
        ], $extra));
    }

    private function import(array $corrected, array $original = []): void
    {
        Storage::fake('local');
        $this->admin ??= User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]);
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Masterlist')->fromArray([self::HEADERS, ...($original ?: $corrected)], null, 'A2');
        $book->createSheet()->setTitle('Review Flags')->fromArray([[null, 'Priority', 'Issue', 'Sticker Code', 'T-Number', 'Asset Name', 'Area']], null, 'A2');
        $book->createSheet()->setTitle('Masterlist (Corrected)')->fromArray([self::HEADERS, ...$corrected], null, 'A2');
        $path = tempnam(sys_get_temp_dir(), 'gh');
        (new Xlsx($book))->save($path);

        $this->actingAs($this->admin)->post(route('admin.assets.import-workbook'), [
            'file' => new UploadedFile($path, 'masterlist.xlsx', null, null, true),
        ])->assertSessionHasNoErrors();
    }

    public function test_it_imports_the_corrected_sheet_with_codes_and_new_tags(): void
    {
        Asset::create(['name' => 'Old', 'asset_tag' => 'GH-00377', 'branch' => 'Greenhills']);

        $this->import(
            [$this->row('A-1', 'T-1', 'Aircon', [18 => 'Classification was NONCURRENT, now SUPPLIES']), $this->row('V-3', 'T-2', null, [6 => null]), $this->row('A-3', 'T-3', 'Sink')],
            [$this->row('A-1', 'T-1', 'Wrong name')],
        );

        $this->assertSame(['GH-00377', 'GH-00378', 'GH-00379'], Asset::orderBy('id')->pluck('asset_tag')->all());
        $asset = Asset::where('asset_tag', 'GH-00378')->firstOrFail();
        $this->assertSame(['Aircon', 'A-1', 'T-1', 'SUPPLIES', 'Greenhills', 'Treatment Room'], [$asset->name, $asset->sticker_code, $asset->t_number, $asset->classification, $asset->branch, $asset->area]);
        $this->assertNull($asset->remarks, 'checker notes are not asset remarks');
    }

    public function test_a_sub_location_written_with_its_branch_in_brackets_still_gets_a_numbered_tag(): void
    {
        $makati = \App\Models\Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        \App\Models\AssetBranchLocation::firstOrCreate(['code' => 'MBO'], ['branch_id' => $makati->id, 'name' => 'Back Office']);
        $this->import([$this->row('A-1', 'T-1', 'Cabinet Shelves', [6 => 'Back Office (Makati)']), $this->row('A-2', 'T-2', 'Monitor', [6 => 'Back Office (Makati)'])]);

        $tags = Asset::orderBy('id')->pluck('asset_tag')->all();
        $this->assertSame(['MBO-00001', 'MBO-00002'], $tags);
        $this->assertStringNotContainsString('AST-', implode(',', $tags));
    }

    public function test_the_chosen_branch_wins_over_the_title_of_the_file_but_not_over_a_row(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]))->post(route('admin.assets.import-workbook'), [
            'file' => UploadedFile::fake()->createWithContent('list.csv', "Branch:,Greenhills,\nAsset Name,Branch,Area\nChair,,Lobby\nDesk,Alabang,Lobby\n"),
            'fallback_branch' => 'Makati',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Chair' => 'Makati', 'Desk' => 'Alabang'], Asset::orderBy('name')->pluck('branch', 'name')->all());
        $this->assertStringStartsWith('MKT-', Asset::firstWhere('name', 'Chair')->asset_tag);
    }

    public function test_a_place_the_site_does_not_know_goes_to_the_chosen_branch(): void
    {
        Storage::fake('local');
        $makati = \App\Models\Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        \App\Models\AssetBranchLocation::firstOrCreate(['code' => 'MPF'], ['branch_id' => $makati->id, 'name' => 'FPV Facility']);
        $rows = ['Locker' => 'PIF (Makati)', 'Crate' => 'PIF', 'Desk' => 'Makati', 'Lamp' => 'Annex (Greenhills)', 'Sofa' => ''];
        $csv = "Asset Name,Branch,Area\n".collect($rows)->map(fn ($branch, $name) => "$name,$branch,Lobby")->implode("\n")."\n";
        $this->actingAs(User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]))->post(route('admin.assets.import-workbook'), [
            'file' => UploadedFile::fake()->createWithContent('list.csv', $csv), 'fallback_branch' => 'FPV Facility',
        ])->assertSessionHasNoErrors();

        $this->assertEquals(['Locker' => 'FPV Facility', 'Crate' => 'FPV Facility', 'Desk' => 'Makati', 'Lamp' => 'Greenhills', 'Sofa' => 'FPV Facility'], Asset::pluck('branch', 'name')->all());
        $this->assertStringStartsWith('MPF-', Asset::firstWhere('name', 'Locker')->asset_tag);
    }

    public function test_importing_the_list_again_updates_and_keeps_what_the_list_leaves_blank(): void
    {
        $this->import([$this->row('A-1', 'T-1', 'Aircon'), $this->row('A-2', 'T-2', 'Stool')]);
        $holder = User::factory()->create();
        $asset = Asset::where('t_number', 'T-1')->firstOrFail();
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$holder->id], $holder->id, new AccountabilityContext($this->admin, 'test'));
        $asset->refresh()->update(['serial_no' => 'SN1', 'unit_value' => 500, 'purchase_date' => '2026-01-02']);

        $this->import([$this->row('A-1', 'T-1', 'Aircon (renamed)', [8 => 'Lobby']), $this->row('A-2', 'T-2', 'Stool')]);

        $this->assertSame(2, Asset::count());
        $asset->refresh();
        $this->assertSame(['Aircon (renamed)', 'Lobby', 'SN1', $holder->id, 'Assigned'], [$asset->name, $asset->area, $asset->serial_no, $asset->user_id, $asset->asset_status]);
        $this->assertEquals(500, $asset->total_value);
        $this->assertSame('2026-01-02', substr((string) $asset->purchase_date, 0, 10));
        $this->assertSame(1, DB::table('asset_user')->count());
        $this->assertSame([0, 2], [AssetImportBatch::latest('id')->first()->created_count, AssetImportBatch::latest('id')->first()->updated_count]);
    }

    public function test_a_renumbered_or_other_branch_row_is_not_matched(): void
    {
        $this->import([$this->row('A-1', 'T-1', 'Aircon')]);
        $this->import([$this->row('A-1', 'T-9', 'Other')]);
        $this->import([$this->row('A-1', 'T-1', 'Makati aircon', [6 => 'Makati'])]);

        $this->assertSame(['Aircon', 'Other', 'Makati aircon'], Asset::orderBy('id')->pluck('name')->all());
    }

    public function test_generated_tags_never_land_on_a_tag_written_in_the_same_file(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]);
        $this->actingAs($admin)->post(route('admin.assets.import-workbook'), [
            'file' => UploadedFile::fake()->createWithContent('list.csv', "Asset Tag,Asset Name,Branch,Remarks\n,Chair,Greenhills,Scratched\nGH-00001,Desk,Greenhills,\n"),
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Chair' => 'GH-00002', 'Desk' => 'GH-00001'], Asset::orderBy('name')->pluck('asset_tag', 'name')->all());
        $this->assertSame('Scratched', Asset::where('name', 'Chair')->value('remarks'));
    }

    public function test_an_imported_asset_can_be_archived_with_its_codes(): void
    {
        $this->import([$this->row('A-1', 'T-1', 'Aircon')]);
        $archived = DB::transaction(fn () => app(AssetArchiver::class)->archive(Asset::firstOrFail(), $this->admin->id, null));

        $this->assertSame(['A-1', 'T-1'], [$archived->sticker_code, $archived->t_number]);
    }

    public function test_importing_our_own_export_keeps_a_shared_asset_with_its_whole_team(): void
    {
        $leader = User::factory()->create(['name' => 'Leader Cruz', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier Team Leader')]);
        $member = User::factory()->create(['name' => 'Member Reyes', ...AssetTestPositions::team('Cashier', 'Makati', 'Cashier')]);
        $asset = Asset::create(['name' => 'Drawer', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'department' => 'Cashier', 'sticker_code' => 'A-1', 'condition' => 'Good', 'qty' => 1]);
        app(AssetAccountabilityService::class)->assignTeam($asset, $leader->id, AccountabilityContext::fromRequest(request(), 'create'));

        $path = tempnam(sys_get_temp_dir(), 'out');
        (new Xlsx(app(\App\Services\AssetMasterlistWorkbook::class)->build(Asset::with(['user', 'supplier', 'accountableUsers', 'photoSubmissions'])->get())))->save($path);
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]))
            ->post(route('admin.assets.import-workbook'), ['file' => new UploadedFile($path, 'export.xlsx', null, null, true)])
            ->assertSessionHasNoErrors();

        $asset = Asset::sole();
        $this->assertSame(['shared', $leader->id, 'A-1'], [$asset->accountability_type, (int) $asset->user_id, $asset->sticker_code]);
        $this->assertEqualsCanonicalizing([$leader->id, $member->id], $asset->accountableUsers->pluck('id')->all());
    }
}
