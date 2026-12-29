<?php

namespace Tests\Feature;

use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Sets that come back from the archive, broken new assets, repeated requests, one approval, own people and whole new sets. */
class AssetApprovedFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $associate;

    private User $ana;

    private User $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');
        Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        $this->lead = User::factory()->create(['position_id' => AssetTestPositions::idFor('IT Supervisor')]);
        [$this->associate, $this->ana, $this->ben] = array_map(
            fn () => User::factory()->create(['status' => 'Active'] + AssetTestPositions::team('IT', 'Makati', 'IT Associate')), range(1, 3));
        $this->actingAs($this->lead);
    }

    private function photo(int $size = 20): UploadedFile
    {
        return UploadedFile::fake()->image('a.jpg', $size, $size);
    }

    private function add(array $data)
    {
        return $this->post(route('admin.assets.store'), $data + ['name' => 'Laptop', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New']);
    }

    private function approve(?AssetChangeRequest $change = null)
    {
        return $this->actingAs($this->lead)->post(route('admin.assets.approvals.approve', $change ?? AssetChangeRequest::latest('id')->first()));
    }

    private function oneDriveWorks(): void
    {
        config(['services.onedrive.enabled' => true]);
        $drive = \Mockery::mock(OneDriveAssetPhotoService::class);
        $drive->shouldReceive('upload')->andReturnUsing(fn ($asset, $contents, $mime, $extension, $id) => ['item_id' => "item-{$id}", 'url' => 'https://example.test/photo']);
        $this->app->instance(OneDriveAssetPhotoService::class, $drive);
    }

    // ---- Sets and the archive

    /** @return array{0: Asset, 1: Asset, 2: Asset} */
    private function pcSet(): array
    {
        $items = array_map(fn ($name, $tag) => Asset::create(['name' => $name, 'asset_tag' => $tag, 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'In Storage', 'qty' => 1, 'unit_value' => 0]),
            ['PC', 'Monitor', 'Mouse'], ['MKT-00901', 'MKT-00902', 'MKT-00903']);
        $people = app(AssetAccountabilityService::class);
        $ctx = new AccountabilityContext($this->lead, 'test');
        $people->assign($items[0], 'individual', [$this->ana->id], $this->ana->id, $ctx);
        $people->addToSet($items[0]->fresh(), [$items[1]->id, $items[2]->id], $ctx);

        return $items;
    }

    private function archive(Asset ...$assets): void
    {
        foreach ($assets as $asset) {
            app(AssetArchiver::class)->archive($asset->fresh(), $this->lead->id, null);
        }
    }

    private function restore(string $tag)
    {
        return $this->post(route('admin.assets.archived.restore', ArchivedAsset::firstWhere('asset_tag', $tag)))->assertSessionHasNoErrors();
    }

    /** @return list<string> */
    private function partsOf(string $tag): array
    {
        return Asset::firstWhere('asset_tag', $tag)->setParts()->orderBy('asset_tag')->pluck('asset_tag')->all();
    }

    public static function orders(): array
    {
        return [
            'only the main item' => [[0], ['MKT-00901']],
            'only a part' => [[1], ['MKT-00902']],
            'all, main item back first' => [[0, 1, 2], ['MKT-00901', 'MKT-00902', 'MKT-00903']],
            'all, main item back last' => [[0, 1, 2], ['MKT-00903', 'MKT-00902', 'MKT-00901']],
            'parts archived first' => [[2, 1, 0], ['MKT-00902', 'MKT-00901', 'MKT-00903']],
        ];
    }

    #[DataProvider('orders')]
    public function test_a_restored_asset_is_back_in_its_set(array $archived, array $restored): void
    {
        $set = $this->pcSet();
        $this->archive(...array_map(fn (int $i) => $set[$i], $archived));
        foreach ($restored as $tag) {
            $this->restore($tag);
        }

        $this->assertSame(['MKT-00902', 'MKT-00903'], $this->partsOf('MKT-00901'));
        $this->assertSame([$this->ana->id], Asset::pluck('user_id')->unique()->values()->all());
        $this->assertSame(0, ArchivedAsset::count());
    }

    public function test_a_part_given_to_someone_else_meanwhile_stays_with_them(): void
    {
        [$pc, $monitor] = $this->pcSet();
        $this->archive($pc);
        app(AssetAccountabilityService::class)->assign($monitor->fresh(), 'individual', [$this->ben->id], $this->ben->id, new AccountabilityContext($this->lead, 'test'));

        $this->restore('MKT-00901');
        $this->assertStringContainsString('given to someone else or changed: MKT-00902', session('success'));
        $this->assertSame(['MKT-00903'], $this->partsOf('MKT-00901'));
        $this->assertSame($this->ben->id, $monitor->fresh()->user_id);
    }

    // ---- Broken new assets

    public function test_a_new_broken_asset_needs_a_photo(): void
    {
        $this->add(['condition' => 'Broken'])->assertSessionHasErrors('image');
        $this->add(['qty' => 2, 'units' => [['condition' => 'Good'], ['condition' => 'For Repair']]])->assertSessionHasErrors('units.1.image')->assertSessionDoesntHaveErrors('units.0.image');
        $this->add(['parts' => [['name' => 'Mouse', 'condition' => 'Defective']]])->assertSessionHasErrors('parts.0.image');
        $this->assertSame(0, Asset::count());

        $this->actingAs($this->associate);
        $this->add(['condition' => 'Broken'])->assertSessionHasErrors('image');
        $this->assertSame(0, AssetChangeRequest::count());
        $this->add(['condition' => 'Broken', 'image' => $this->photo()])->assertSessionHasNoErrors();
        $this->assertSame(1, AssetChangeRequest::count());
    }

    // ---- Repeated requests and one approval

    public function test_the_same_request_with_the_same_photo_is_kept_once(): void
    {
        $this->actingAs($this->associate);
        $photo = $this->photo();
        $this->add(['image' => $photo]);
        $this->add(['image' => new UploadedFile($photo->getRealPath(), 'a.jpg', 'image/jpeg', null, true)])->assertSessionHasNoErrors();
        $this->assertSame(1, AssetChangeRequest::count());

        $this->add(['image' => $this->photo(40)]);
        $this->assertSame(2, AssetChangeRequest::count());
        $this->add([]);
        $this->assertSame(3, AssetChangeRequest::count());
    }

    public function test_approving_a_new_asset_approves_its_photo_too(): void
    {
        $this->oneDriveWorks();
        $this->actingAs($this->associate);
        $this->add(['image' => $this->photo(), 'user_id' => $this->ana->id])->assertSessionHasNoErrors();
        $this->approve()->assertSessionHasNoErrors();

        $asset = Asset::sole();
        $photo = AssetPhotoSubmission::sole();
        $this->assertSame(['approved', $this->associate->id, $this->lead->id, $asset->id], [$photo->status, $photo->submitted_by, $photo->reviewed_by, $photo->asset_id]);
        $this->assertSame($this->ana->id, $asset->user_id);
        $this->assertNotNull($asset->image_path);
        $this->assertStringNotContainsString('could not be saved to OneDrive', session('success'));
    }

    // ---- Own person per asset

    public function test_each_asset_of_a_quantity_can_have_its_own_person(): void
    {
        $this->add(['qty' => 3, 'units' => [['user_id' => $this->ana->id], ['user_id' => ''], ['user_id' => $this->ben->id]]])->assertSessionHasNoErrors();

        $this->assertSame([$this->ana->id, null, $this->ben->id], Asset::orderBy('asset_tag')->pluck('user_id')->all());
        $this->assertSame(['Assigned', 'New', 'Assigned'], Asset::orderBy('asset_tag')->pluck('asset_status')->all());
        $this->assertSame(2, DB::table('asset_user')->count());

        // Without own people the one person still gets all of them.
        $this->add(['name' => 'Chair', 'qty' => 2, 'user_id' => $this->ana->id, 'units' => [['serial_no' => 'A'], ['serial_no' => 'B']]])->assertSessionHasNoErrors();
        $this->assertSame([$this->ana->id, $this->ana->id], Asset::where('name', 'Chair')->pluck('user_id')->all());
    }

    public function test_own_people_survive_an_approval_and_the_approver_sees_them(): void
    {
        $this->actingAs($this->associate);
        $this->add(['qty' => 2, 'units' => [['user_id' => $this->ana->id], ['user_id' => $this->ben->id]]])->assertSessionHasNoErrors();
        $this->actingAs($this->lead)->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('requests.data.0.related_users', fn ($users) => collect($users)->pluck('id')->sort()->values()->all() === [$this->ana->id, $this->ben->id]
                && collect($users)->pluck('role')->unique()->all() === ['Assignee']));

        $this->approve()->assertSessionHasNoErrors();
        $this->assertSame([$this->ana->id, $this->ben->id], Asset::orderBy('asset_tag')->pluck('user_id')->all());
    }

    // ---- A whole new set

    private const PARTS = [
        ['name' => 'Monitor', 'category' => 'IT', 'serial_no' => 'M-1', 'condition' => 'Good', 'unit_value' => 5000],
        ['name' => 'Mouse', 'condition' => 'Fair'],
    ];

    public static function senders(): array
    {
        return ['the supervisor' => [false], 'by request' => [true]];
    }

    #[DataProvider('senders')]
    public function test_a_whole_set_is_added_at_once(bool $asks): void
    {
        $this->oneDriveWorks();
        if ($asks) {
            $this->actingAs($this->associate);
        }
        $parts = self::PARTS;
        $parts[1]['image'] = $this->photo();
        $this->add(['name' => 'PC', 'serial_no' => 'PC-1', 'unit_value' => 20000, 'area' => 'Front Desk', 'user_id' => $this->ana->id, 'parts' => $parts])->assertSessionHasNoErrors();
        if ($asks) {
            $this->assertSame(0, Asset::count());
            $this->assertStringContainsString('Monitor', AssetChangeRequest::sole()->summary);
            $this->approve()->assertSessionHasNoErrors();
        }

        $pc = Asset::firstWhere('name', 'PC');
        $this->assertSame(['Monitor', 'Mouse'], $pc->setParts()->orderBy('asset_tag')->pluck('name')->all());
        $this->assertSame([[$this->ana->id, 'Front Desk', 'Assigned']], Asset::get()->map(fn ($asset) => [$asset->user_id, $asset->area, $asset->asset_status])->unique()->values()->all());
        [$monitor, $mouse] = [Asset::firstWhere('name', 'Monitor'), Asset::firstWhere('name', 'Mouse')];
        $this->assertSame(['M-1', 5000.0], [$monitor->serial_no, (float) $monitor->unit_value]);
        $this->assertSame([null, 'Fair', 0.0], [$mouse->serial_no, $mouse->condition, (float) $mouse->unit_value]);
        $this->assertSame([$mouse->id, 'approved'], [AssetPhotoSubmission::sole()->asset_id, AssetPhotoSubmission::sole()->status]);
        $this->assertNotNull($mouse->image_path);
    }

    public function test_a_wrong_new_set_saves_nothing(): void
    {
        $main = Asset::create(['name' => 'Tower', 'asset_tag' => 'MKT-00500', 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1, 'unit_value' => 0]);
        $this->add(['parts' => self::PARTS, 'qty' => 2])->assertSessionHasErrors('parts');
        $this->add(['parts' => self::PARTS, 'set_main_id' => $main->id])->assertSessionHasErrors('parts');
        $this->add(['parts' => [['name' => '', 'condition' => 'Good']]])->assertSessionHasErrors('parts.0.name');
        $this->assertSame(1, Asset::count());
    }

    // ---- The branch of an import

    public function test_an_import_refuses_a_branch_that_does_not_exist(): void
    {
        $file = fn () => UploadedFile::fake()->createWithContent('list.csv', "Asset Name,Branch,Condition\nChair,,Broken\n");
        $this->postJson(route('admin.assets.import-check'), ['file' => $file(), 'fallback_branch' => 'Nowhere'])->assertJsonValidationErrors('fallback_branch');
        $this->post(route('admin.assets.import-workbook'), ['file' => $file(), 'fallback_branch' => 'Nowhere'])->assertSessionHasErrors('fallback_branch');
        $this->assertSame(0, Asset::count());

        $warnings = $this->postJson(route('admin.assets.import-check'), ['file' => $file(), 'fallback_branch' => 'Makati'])->assertOk()->json('warnings');
        $this->assertStringContainsString('Submit Photo', json_encode($warnings));
    }
}
