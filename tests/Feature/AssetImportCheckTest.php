<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AssetImportController;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\AssetImportBatch;
use App\Models\Branch;
use App\Models\User;
use App\Services\AssetArchiver;
use App\Services\OneDriveAssetPhotoService;
use App\Support\ImportRowCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** An import says first what it will do, and never saves a row it cannot read. */
class AssetImportCheckTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Asset Tag,Asset Name,Branch,Condition,Purchased Date,Warranty Exp.,Qty,Unit Value,Serial No.,Sticker Code,T-Number';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]);
        $this->actingAs($this->admin);
        Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        foreach (['Good', 'Fair'] as $condition) {
            AssetDropdownOption::firstOrCreate(['type' => 'condition', 'value' => $condition]);
        }
    }

    private function file(string ...$rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('list.csv', self::HEADER."\n".implode("\n", $rows)."\n");
    }

    private function check(string ...$rows)
    {
        return $this->postJson(route('admin.assets.import-check'), ['file' => $this->file(...$rows), 'fallback_branch' => 'Makati'])->assertOk();
    }

    private function import(array $data)
    {
        return $this->post(route('admin.assets.import-workbook'), $data);
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_read_as_written(string $kind, string $typed, int|float|null $read): void
    {
        $this->assertEquals($read, ImportRowCheck::$kind($typed));
    }

    public static function numbers(): array
    {
        return [
            ['quantity', '', 1], ['quantity', '3', 3], ['quantity', '3.0', 3], ['quantity', '1,000', 1000], ['quantity', '3 pcs', 3], ['quantity', '0', 1],
            ['quantity', '1.5', null], ['quantity', '-2', null], ['quantity', '1/2', null], ['quantity', '1,5', null], ['quantity', 'set', 1],
            ['price', '', 0], ['price', 'TBA', 0], ['price', '1250.50', 1250.5], ['price', '₱1,250.50', 1250.5], ['price', 'PHP 1,250', 1250], ['price', '1.250,50', 1250.5],
            ['price', '1250,50', 1250.5], ['price', '1,250,000', 1250000], ['price', '-500', -500], ['price', '₱-500', -500], ['price', '10 to 20', null], ['price', '1.2.3', null],
        ];
    }

    public function test_a_column_named_asset_status_is_read_too(): void
    {
        $file = UploadedFile::fake()->createWithContent('list.csv', "Asset Tag,Name,Condition,Asset Status\n,Drill,Good,In Storage\n");
        $this->import(['file' => $file, 'fallback_branch' => 'Makati'])->assertSessionHasNoErrors();
        $this->assertSame('In Storage', Asset::where('name', 'Drill')->firstOrFail()->asset_status);
    }

    public function test_every_row_to_correct_is_named_and_nothing_is_saved(): void
    {
        $response = $this->check(
            ',Chair,,,,,1.5,,,,', ',Desk,,,,,1,-500,,,', ',Lamp,,Banana,,,,,,,', ',Sofa,,,2099-01-01,,,,,,', ',Fan,,,2024-05-01,2023-05-01,,,,,',
            ',Aircon,,,,,501,,,,', ',Printer,,,,,1,99999999999,,,', ','.str_repeat('x', 256).',,,,,,,,,', 'MKT-00500,Safe,,,,,,,,,', 'mkt-00500,Safe two,,,,,,,,,', ',Good one,,fair,2024-05-01,2025-05-01,2,"1,250.50",,,'
        );

        $response->assertJsonPath('created', 3)->assertJsonPath('updated', 0)->assertJsonPath('problem_count', 9);
        $text = collect($response->json('problems'))->mapWithKeys(fn ($row) => [$row['row'] => implode(' ', $row['problems'])]);
        foreach ([2 => '"1.5" is not a whole number', 3 => 'below 0', 4 => '"Banana" is not in Asset Settings', 5 => 'in the future', 6 => 'before the purchase date', 7 => 'too many', 8 => 'too large', 9 => 'longer than 255', 11 => 'same asset as row 10'] as $row => $words) {
            $this->assertStringContainsString($words, $text[$row]);
        }
        $this->assertSame([0, 0], [Asset::count(), AssetImportBatch::count()]);
    }

    public function test_a_checked_file_is_imported_without_sending_it_again_and_leaves_out_the_wrong_rows(): void
    {
        $checked = $this->check(',Chair,,,,,1.5,,,,', ',Good one,,fair,,,2,"1.250,50",,,')->json('checked');

        $this->import(['checked' => $checked, 'fallback_branch' => 'Makati'])->assertSessionHasErrors('file');
        $this->assertSame(0, Asset::count());

        $this->import(['checked' => $checked, 'fallback_branch' => 'Makati', 'skip_problems' => true])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, '2 created') && str_contains($message, 'Row 2 (Chair)'));
        $this->assertSame([['MKT-00001', 'Fair', '1250.50'], ['MKT-00002', 'Fair', '1250.50']], Asset::orderBy('id')->get()->map(fn ($asset) => [$asset->asset_tag, $asset->condition, number_format((float) $asset->unit_value, 2, '.', '')])->all());
        $this->assertSame('list.csv', AssetImportBatch::where('status', 'completed')->sole()->original_filename);

        $this->actingAs(User::factory()->create(['position_id' => AssetTestPositions::idFor('Admin')]));
        $this->import(['checked' => $checked])->assertSessionHasErrors(['file' => 'The checked file is no longer on the server. Add the file again.']);
    }

    public function test_it_shows_what_would_change_and_can_keep_newer_edits(): void
    {
        $row = ',Chair,,Fair,,,1,900,,A-1,T-1';
        $this->import(['file' => $this->file($row)])->assertSessionHasErrors('file'); // no branch at all
        $this->import(['file' => $this->file($row), 'fallback_branch' => 'Makati'])->assertSessionHasNoErrors();
        $this->check($row)->assertJson(['created' => 0, 'updated' => 0, 'same' => 1]);
        Asset::sole()->update(['unit_value' => 500, 'condition' => 'Good']);

        $this->check($row)->assertJson(['created' => 0, 'updated' => 1, 'same' => 0])
            ->assertJsonPath('changes.0.asset_tag', 'MKT-00001')
            ->assertJsonPath('changes.0.changes', [['label' => 'Condition', 'now' => 'Good', 'then' => 'Fair'], ['label' => 'Unit value', 'now' => (string) Asset::sole()->getRawOriginal('unit_value'), 'then' => '900']]);
        $this->assertEquals(500, Asset::sole()->unit_value);

        $this->import(['file' => $this->file($row, ',Desk,,,,,,,,A-2,T-2'), 'fallback_branch' => 'Makati', 'existing' => 'skip'])
            ->assertSessionHas('success', fn ($message) => str_contains($message, '1 created, 0 updated') && str_contains($message, '1 asset(s) already in Purrtal were left'));
        $this->assertEquals(500, Asset::where('name', 'Chair')->sole()->unit_value);

        $this->import(['file' => $this->file($row), 'fallback_branch' => 'Makati', 'existing' => 'update'])->assertSessionHasNoErrors();
        $this->assertEquals(900, Asset::where('name', 'Chair')->sole()->unit_value);
    }

    public function test_an_archived_asset_is_not_imported_a_second_time(): void
    {
        $row = ',Chair,,,,,,,,A-1,T-1';
        $this->import(['file' => $this->file($row), 'fallback_branch' => 'Makati']);
        DB::transaction(fn () => app(AssetArchiver::class)->archive(Asset::sole(), $this->admin->id, null));

        $this->check($row)->assertJson(['created' => 0, 'problem_count' => 1])->assertJsonPath('problems.0.problems.0', 'This asset is archived as MKT-00001. Restore it in Archived Assets instead.');
        $this->check('MKT-00001,Chair,,,,,,,,,')->assertJsonPath('problem_count', 1);
        $this->assertSame([0, 1], [Asset::count(), ArchivedAsset::count()]);
    }

    public function test_it_tells_about_big_quantities_unknown_places_and_repeated_serial_numbers(): void
    {
        Asset::create(['name' => 'Old', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'serial_no' => 'SN-1']);
        $notes = implode(' ', $this->check(',Chair,Quezon,,,,300,,,,', ',Laptop,,,,,,,sn-1,,', ',Pen,,,,,,,N/A,,', ',Cap,,,,,,,N/A,,')->assertJson(['created' => 303, 'problem_count' => 0])->json('notes'));

        $this->assertStringContainsString('"Quezon" is not a branch in Purrtal, so 1 row(s) go to Makati.', $notes);
        $this->assertStringContainsString('makes 300 separate assets', $notes);
        $this->assertStringContainsString('Serial number SN-1 is on more than one asset (row 3, MKT-00001). That is allowed', $notes);
        $this->assertStringNotContainsString('N/A', $notes);

        $this->import(['file' => $this->file(',Chair,Quezon,,,,,,,,')])->assertSessionHasErrors(['file' => "Nothing was imported. Correct this row first:\nRow 2 (Chair): Branch \"Quezon\" is not in Purrtal."]);
    }

    public function test_assets_with_one_serial_number_stay_separate_when_imported_again(): void
    {
        $rows = ['MKT-00001,Mouse A,Makati,,,,,100,SN-1,,', 'MKT-00002,Mouse B,Makati,,,,,200,SN-1,,'];
        $this->import(['file' => $this->file(...$rows)])->assertSessionHasNoErrors();
        $rows[1] = str_replace('200', '250', $rows[1]);
        $this->import(['file' => $this->file(...$rows)])->assertSessionHasNoErrors();
        // A row without a tag is a new asset, also with a known serial number.
        $this->import(['file' => $this->file(',Mouse C,Makati,,,,,300,SN-1,,')])->assertSessionHasNoErrors();

        $this->assertSame(['Mouse A' => 100.0, 'Mouse B' => 250.0, 'Mouse C' => 300.0], Asset::where('serial_no', 'SN-1')->orderBy('asset_tag')->pluck('unit_value', 'name')->map(fn ($value) => (float) $value)->all());
    }

    public function test_assigned_without_a_person_is_not_saved_as_assigned(): void
    {
        $this->import(['file' => UploadedFile::fake()->createWithContent('list.csv', "Asset Name,Branch,Area,Status\nChair,Makati,Lobby,Assigned\n")])->assertSessionHasNoErrors();
        $this->assertSame('New', Asset::sole()->asset_status);
    }

    public function test_files_that_cannot_be_read_are_refused_in_plain_words(): void
    {
        foreach ([UploadedFile::fake()->createWithContent('empty.xlsx', ''), UploadedFile::fake()->createWithContent('text.xlsx', 'not a workbook'), UploadedFile::fake()->createWithContent('empty.csv', ''), UploadedFile::fake()->createWithContent('other.csv', "Nothing,Useful\n1,2\n")] as $file) {
            $checked = $this->postJson(route('admin.assets.import-check'), ['file' => $file])->assertStatus(422)->json('errors.file.0');
            $this->import(['file' => $file])->assertSessionHasErrors('file');
            foreach ([$checked, session('errors')->first('file')] as $message) {
                $this->assertDoesNotMatchRegularExpression('/SQLSTATE|Exception|zip|null|undefined|validation\./i', $message);
            }
        }
        $this->assertSame('The database could not save this file, so nothing was imported. Try again, and tell IT if it happens again.', AssetImportController::failureMessage(new \PDOException('SQLSTATE[22001]')));
    }

    public function test_staff_send_the_checked_file_for_approval_with_their_choices(): void
    {
        $associate = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Associate')]);
        $this->actingAs($associate);
        $checked = $this->check(',Chair,,,,,1.5,,,,', ',Desk,,,,,,,,,')->json('checked');
        $this->import(['checked' => $checked, 'fallback_branch' => 'Makati', 'skip_problems' => '1', 'existing' => 'skip'])->assertSessionHasNoErrors();
        $change = AssetChangeRequest::sole();
        $this->assertSame([0, 'list.csv'], [Asset::count(), $change->files['file']['name']]);
        $this->assertArrayNotHasKey('checked', $change->payload);

        $this->actingAs($this->admin)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame(['Desk'], Asset::pluck('name')->all());

        $this->actingAs(User::factory()->create())->postJson(route('admin.assets.import-check'), ['file' => $this->file(',Desk,,,,,,,,,')])->assertForbidden();
    }

    public function test_archiving_an_import_leaves_assets_that_were_changed_later(): void
    {
        $this->mock(OneDriveAssetPhotoService::class, fn ($mock) => $mock->shouldReceive('archiveMasterlist')->once()->andReturn(['item_id' => 'x', 'url' => 'https://example.test']));
        $this->import(['file' => $this->file(',Chair,,,,,,,,,', ',Desk,,,,,,,,,'), 'fallback_branch' => 'Makati']);
        $batch = AssetImportBatch::sole();
        Asset::where('name', 'Desk')->sole()->update(['area' => 'Lobby']);

        $this->post(route('admin.assets.import-batches.reverse', $batch))->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, '1 asset(s) were changed after the import') && str_contains($message, 'MKT-00002'));
        $this->assertSame([['Desk'], ['Chair'], 'reversed'], [Asset::pluck('name')->all(), ArchivedAsset::pluck('name')->all(), $batch->fresh()->status]);
    }

    public function test_an_import_with_only_changed_assets_says_why_it_cannot_be_archived(): void
    {
        $this->mock(OneDriveAssetPhotoService::class, fn ($mock) => $mock->shouldNotReceive('archiveMasterlist'));
        $this->import(['file' => $this->file(',Chair,,,,,,,,,'), 'fallback_branch' => 'Makati']);
        Asset::sole()->update(['area' => 'Lobby']);

        $this->post(route('admin.assets.import-batches.reverse', AssetImportBatch::sole()))
            ->assertSessionHasErrors(['batch' => 'Every asset of this import was changed or archived after it, so there is nothing left to archive. Nothing was changed.']);
        $this->assertSame('completed', AssetImportBatch::sole()->status);
    }

    public function test_only_our_own_branch_codes_have_tag_ranges(): void
    {
        $check = $this->check('IT-2024-050,Laptop,Makati,Good,,,1,100,,,', 'MKT-00004-00006,Chair,Makati,Good,,,1,100,,,')->assertJson(['created' => 4, 'problem_count' => 0]);
        $this->assertStringContainsString('Row 3 has the tag MKT-00004-00006, a range, so it makes 3 assets: MKT-00004 to MKT-00006.', implode(' ', $check->json('notes')));

        $this->import(['file' => $this->file('IT-2024-050,Laptop,Makati,Good,,,1,100,,,', 'MKT-00004-00006,Chair,Makati,Good,,,1,100,,,')])->assertSessionHasNoErrors();
        $this->assertSame(['IT-2024-050', 'MKT-00004', 'MKT-00005', 'MKT-00006'], Asset::orderBy('asset_tag')->pluck('asset_tag')->all());
    }

    public function test_a_word_is_not_a_price_and_never_replaces_one(): void
    {
        Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00001', 'branch' => 'Makati', 'condition' => 'Good', 'qty' => 1, 'unit_value' => 556]);
        $this->assertStringContainsString('Unit value "abc" is not a price.', $this->check('MKT-00001,Laptop,Makati,Good,,,1,abc,,,')->assertJson(['problem_count' => 1, 'updated' => 0])->json('problems.0.problems.0'));

        $this->check('MKT-00001,Laptop,Makati,Good,,,1,TBA,,,', 'MKT-00002,Mouse,Makati,Good,,,1,Included,,,')->assertJson(['problem_count' => 0, 'updated' => 0, 'same' => 1, 'created' => 1]);
        $this->import(['file' => $this->file('MKT-00001,Laptop,Makati,Good,,,1,TBA,,,')])->assertSessionHasNoErrors();
        $this->assertEquals(556, Asset::sole()->unit_value);
    }

    public function test_the_check_names_the_rows_that_are_saved_differently_and_statuses_are_written_as_in_the_settings(): void
    {
        foreach (['In Storage', 'Disposed', 'Assigned'] as $status) {
            AssetDropdownOption::firstOrCreate(['type' => 'status', 'value' => $status]);
        }
        $csv = UploadedFile::fake()->createWithContent('list.csv', "Asset Tag,Asset Name,Branch,Purchased Date,Status,Assigned Personnel\n"
            ."MKT-00001,,Makati,,in storage,\nMKT-00002,Chair,Makati,hello,,\nMKT-00003,Desk,Makati,N/A,disposed,Nobody Known\n");
        $warnings = $this->postJson(route('admin.assets.import-check'), ['file' => $csv, 'fallback_branch' => 'Makati'])->assertOk()->assertJson(['created' => 3, 'problem_count' => 0])->json('warnings');
        $this->assertSame([
            'No name, so the asset is saved as "Unnamed Asset", in 1 row(s): row 2.',
            'The date is not a full date, so it is not saved, in 1 row(s): row 3 ("hello").',
            'The person is not found among the employees, so the name is saved as text only, in 1 row(s): row 4 ("Nobody Known").',
            'The row names a person, so its status becomes Assigned, in 1 row(s): row 4 ("Disposed").',
        ], $warnings);
        $this->assertSame(0, Asset::count());

        $this->import(['file' => $csv])->assertSessionHasNoErrors();
        $this->assertSame(['In Storage', 'New', 'Assigned'], Asset::orderBy('asset_tag')->pluck('asset_status')->all());
    }
}
