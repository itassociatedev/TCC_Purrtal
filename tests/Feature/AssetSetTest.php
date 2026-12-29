<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AssetMissingDetailsController;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetChange;
use App\Models\AssetChangeRequest;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use App\Support\MyAccountability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A PC tower with its monitor and mouse: every asset keeps its own tag, and the set always has one holder and one place. */
class AssetSetTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $ana;

    private Asset $tower;

    private Asset $monitor;

    private Asset $mouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
        $this->lead = $this->user('IT Team Leader');
        $this->ana = $this->user('IT Associate');
        // The mouse is older than the tower, so no rule may depend on the order of the ids.
        [$this->mouse, $this->tower, $this->monitor] = array_map(fn ($name) => $this->asset($name), ['Mouse', 'PC tower', 'Monitor']);
        $this->tower->update(['unit_value' => 25000, 'total_value' => 25000, 'area' => 'Front Desk']);
        $this->actingAs($this->lead);
    }

    private function user(string $position): User
    {
        $department = Department::firstOrCreate(['name' => 'IT']);

        return User::factory()->create([
            'position_id' => Position::firstOrCreate(['name' => $position], ['department_id' => $department->id])->id,
            'department_id' => $department->id,
            'branch_id' => Branch::where('name', 'Makati')->value('id'),
        ]);
    }

    private function asset(string $name, array $attributes = []): Asset
    {
        static $number = 0;

        return Asset::create($attributes + ['name' => $name, 'asset_tag' => sprintf('MKT-%05d', ++$number), 'branch' => 'Makati', 'department' => 'IT', 'condition' => 'Good', 'asset_status' => 'In Storage', 'qty' => 1, 'unit_value' => 0]);
    }

    private function makeSet(): void
    {
        $this->post(route('admin.assets.set'), ['main_id' => $this->tower->id, 'ids' => [$this->mouse->id, $this->monitor->id]])->assertSessionHasNoErrors();
    }

    private function give(Asset $asset, User $user)
    {
        return $this->post(route('admin.assets.accountability', $asset), ['type' => 'individual', 'user_ids' => [$user->id]]);
    }

    private function holders(): array
    {
        return array_map(fn (Asset $asset) => $asset->fresh()->user_id, [$this->tower, $this->monitor, $this->mouse]);
    }

    private function inSet(): array
    {
        return $this->tower->setParts()->orderBy('name')->pluck('name')->all();
    }

    public function test_the_set_gets_the_holder_and_place_of_its_main_item_and_follows_it(): void
    {
        $this->give($this->tower, $this->ana)->assertSessionHasNoErrors();
        $this->makeSet();

        $this->assertSame([$this->ana->id, $this->ana->id, $this->ana->id], $this->holders());
        $this->assertSame('Front Desk', $this->mouse->fresh()->area);
        $this->assertSame(3, AssetAssignment::open()->where('user_id', $this->ana->id)->count());
        $this->assertSame("PC tower ({$this->tower->asset_tag})", AssetChange::where('asset_id', $this->mouse->id)->get()->pluck('details')->flatten(1)->firstWhere('label', 'Part of set')['to']);

        // The profile of the holder knows the set too.
        $mine = collect(MyAccountability::for($this->ana)->forProfile()['individual'])->pluck('set_main_id', 'name')->all();
        $this->assertEquals(['PC tower' => null, 'Monitor' => $this->tower->id, 'Mouse' => $this->tower->id], $mine);

        $ben = $this->user('IT Associate');
        $this->give($this->tower->fresh(), $ben)->assertSessionHasNoErrors();
        $this->assertSame([$ben->id, $ben->id, $ben->id], $this->holders());

        $this->tower->fresh()->update(['area' => 'Clinic 2']);
        $this->assertSame('Clinic 2', $this->monitor->fresh()->area);

        $this->post(route('admin.assets.unassign'), ['ids' => [$this->mouse->id, $this->tower->id]])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], $this->holders());
        $this->assertSame(['Monitor', 'Mouse'], $this->inSet());
    }

    public function test_a_shared_set_keeps_the_same_team(): void
    {
        $this->makeSet();
        $this->post(route('admin.assets.accountability', $this->tower), ['type' => 'shared', 'team_leader_id' => $this->lead->id, 'excluded_user_ids' => [$this->ana->id]])->assertSessionHasNoErrors();

        $service = app(AssetAccountabilityService::class);
        $this->assertSame('shared', $this->mouse->fresh()->accountability_type);
        $this->assertSame([$this->ana->id], $service->holders($this->mouse->fresh())['excluded']);
        $this->assertSame($service->holders($this->tower->fresh()), $service->holders($this->mouse->fresh()));

        $this->user('IT Associate');
        $service->refreshTeams(null, new AccountabilityContext($this->lead, 'staff_change'));
        $this->assertCount(2, $service->holders($this->tower->fresh())['ids']);
        $this->assertSame($service->holders($this->tower->fresh()), $service->holders($this->mouse->fresh()));
        $this->assertSame(['Monitor', 'Mouse'], $this->inSet());
    }

    public function test_one_asset_of_a_set_cannot_move_alone_until_it_is_removed(): void
    {
        $this->give($this->tower, $this->ana);
        $this->makeSet();
        $ben = $this->user('IT Associate');

        $this->give($this->mouse->fresh(), $ben)->assertSessionHasErrors('asset');
        $this->post(route('admin.assets.bulk-transfer'), ['ids' => [$this->mouse->id], 'user_id' => $ben->id])->assertSessionHasErrors('asset');
        $this->post(route('admin.assets.bulk-transfer'), ['ids' => [$this->mouse->id], 'department' => 'Clinic'])->assertSessionHasErrors('asset');
        $this->assertSame([$this->ana->id, $this->ana->id, $this->ana->id], $this->holders());

        // Ticked together with its main item it is fine.
        $this->post(route('admin.assets.bulk-transfer'), ['ids' => [$this->mouse->id, $this->tower->id], 'user_id' => $ben->id, 'department' => 'Clinic'])->assertSessionHasNoErrors();
        $this->assertSame([$ben->id, $ben->id, $ben->id], $this->holders());
        $this->assertSame('Clinic', $this->monitor->fresh()->department);

        $this->post(route('admin.assets.set.remove'), ['ids' => [$this->mouse->id]])->assertSessionHasNoErrors();
        $this->assertSame($ben->id, $this->mouse->fresh()->user_id);
        $this->give($this->mouse->fresh(), $this->ana)->assertSessionHasNoErrors();
        $this->assertSame([$ben->id, $ben->id, $this->ana->id], $this->holders());
    }

    public function test_a_returned_asset_leaves_its_set_and_an_archived_main_item_leaves_the_others(): void
    {
        $this->give($this->tower, $this->ana);
        $this->makeSet();
        $this->post(route('admin.assets.unassign'), ['ids' => [$this->mouse->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Monitor'], $this->inSet());
        $this->assertSame([$this->ana->id, $this->ana->id, null], $this->holders());

        app(AssetArchiver::class)->archive($this->tower->fresh(), $this->lead->id, null);
        $this->assertNull($this->tower->fresh());
        $this->assertSame($this->ana->id, $this->monitor->fresh()->user_id);
        $this->assertSame(0, DB::table('asset_set_items')->count());
    }

    public function test_wrong_sets_are_refused(): void
    {
        $this->makeSet();
        $laptop = $this->asset('Laptop');
        $far = $this->asset('Far monitor', ['branch' => 'Alabang']);
        $send = fn (Asset $main, Asset ...$parts) => $this->post(route('admin.assets.set'), ['main_id' => $main->id, 'ids' => array_map(fn ($part) => $part->id, $parts)]);

        $send($laptop, $this->mouse)->assertSessionHasErrors('asset');   // in another set
        $send($laptop, $this->tower)->assertSessionHasErrors('asset');   // has its own set
        $send($this->mouse, $laptop)->assertSessionHasErrors('asset');   // a set inside a set
        $send($laptop, $far)->assertSessionHasErrors('asset');           // another branch
        $send($laptop, $laptop)->assertSessionHasErrors('asset');        // itself
        $this->assertSame(2, DB::table('asset_set_items')->count());
    }

    public function test_it_staff_ask_first_and_approving_makes_the_set(): void
    {
        $this->actingAs($this->ana);
        $this->makeSet();
        $this->assertSame([], $this->inSet());
        $change = AssetChangeRequest::firstOrFail();
        $this->assertStringContainsString('PC tower', $change->summary);

        $this->actingAs($this->lead)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame('approved', $change->fresh()->status);
        $this->assertSame(['Monitor', 'Mouse'], $this->inSet());
    }

    public function test_only_the_main_item_can_miss_a_price(): void
    {
        $this->makeSet();
        $none = collect(AssetMissingDetailsController::rows(Asset::query()))->pluck('none', 'name');

        $this->assertSame(['unit_value'], $none['Mouse']);
        $this->assertSame([], $none['PC tower']);
    }

    private function addNew(array $extra = [])
    {
        return $this->post(route('admin.assets.store'), $extra + ['name' => 'Keyboard', 'condition' => 'Good', 'asset_status' => 'New', 'branch' => 'Makati', 'set_main_id' => $this->tower->id]);
    }

    public function test_new_assets_can_be_added_straight_into_a_set(): void
    {
        $this->give($this->tower, $this->ana);
        // The set decides the holder, whatever else the form sent.
        $this->addNew(['qty' => 2, 'user_id' => $this->lead->id, 'area' => 'Elsewhere'])->assertSessionHasNoErrors();

        $this->assertSame(['Keyboard', 'Keyboard'], $this->inSet());
        foreach ($this->tower->setParts()->get() as $part) {
            $this->assertSame([$this->ana->id, 'IT', 'Front Desk'], [$part->user_id, $part->department, $part->area]);
        }

        $before = Asset::count();
        $this->tower->update(['branch' => 'Alabang']);
        $this->addNew()->assertSessionHasErrors('set_main_id');
        $this->assertSame($before, Asset::count());
    }

    public function test_it_staff_ask_first_to_add_a_new_asset_into_a_set(): void
    {
        $this->actingAs($this->ana);
        $this->addNew()->assertSessionHasNoErrors();
        $this->assertSame([], $this->inSet());
        $change = AssetChangeRequest::firstOrFail();
        $this->assertStringContainsString('part of PC tower', $change->summary);

        $this->actingAs($this->lead)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame(['Keyboard'], $this->inSet());
    }

    public function test_a_new_asset_with_a_photo_joins_the_set_when_the_photo_is_approved(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $upload = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload->shouldReceive('upload')->andReturn(['item_id' => 'item', 'url' => 'https://example.test/photo']);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);
        $this->give($this->tower, $this->ana);

        $this->actingAs($this->user('President'));
        $this->addNew(['image' => UploadedFile::fake()->image('keyboard.jpg', 10, 10)])->assertSessionHasNoErrors();
        $this->assertSame([], $this->inSet());
        $this->actingAs($this->lead);
        $this->post(route('asset-photo-review.decide', AssetPhotoSubmission::firstOrFail()), ['decision' => 'approved'])->assertSessionHasNoErrors();

        $this->assertSame(['Keyboard'], $this->inSet());
        $this->assertSame($this->ana->id, Asset::firstWhere('name', 'Keyboard')->user_id);
    }

    private function edit(Asset $asset, array $changes = [])
    {
        $asset = $asset->fresh();

        return $this->put(route('admin.assets.update', $asset), $changes + [
            ...$asset->only(['name', 'asset_tag', 'condition', 'asset_status', 'branch', 'department', 'area', 'user_id', 'accountability_type', 'qty']),
            'set_main_id' => $asset->setMain()->first()?->id,
        ]);
    }

    public function test_the_edit_form_puts_an_asset_into_a_set_and_takes_it_out(): void
    {
        $this->give($this->tower, $this->ana);
        $this->give($this->mouse, $this->lead);

        // The main item decides the holder and place, whatever else the form sent.
        $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => $this->tower->id, 'color' => 'Black', 'user_id' => $this->lead->id, 'changes_accountability' => true, 'accountability_type' => 'shared'])->assertSessionHasNoErrors();
        $this->assertSame(['Mouse'], $this->inSet());
        $mouse = $this->mouse->fresh();
        $this->assertSame([$this->ana->id, 'individual', 'Front Desk', 'Black'], [$mouse->user_id, $mouse->accountability_type, $mouse->area, $mouse->color]);

        // Taken out, it can get its own place and holder in the same save.
        $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => '', 'area' => 'Storage', 'user_id' => $this->lead->id])->assertSessionHasNoErrors();
        $this->assertSame([], $this->inSet());
        $this->assertSame([$this->lead->id, 'Storage'], [$this->mouse->fresh()->user_id, $this->mouse->fresh()->area]);
    }

    public function test_other_edits_never_change_the_set(): void
    {
        $this->makeSet();
        $this->edit($this->mouse, ['color' => 'Black'])->assertSessionHasNoErrors();
        // An old or changed form without the mark.
        $this->edit($this->mouse, ['color' => 'White', 'set_main_id' => ''])->assertSessionHasNoErrors();
        $this->edit($this->tower, ['color' => 'White'])->assertSessionHasNoErrors();

        $this->assertSame(['Monitor', 'Mouse'], $this->inSet());
        $this->assertSame('White', $this->mouse->fresh()->color);
    }

    public function test_the_edit_form_moves_an_asset_to_another_set_and_refuses_wrong_ones(): void
    {
        $this->makeSet();
        $other = $this->asset('Second tower', ['area' => 'Back Office']);
        $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => $other->id])->assertSessionHasNoErrors();
        $this->assertSame(['Monitor'], $this->inSet());
        $this->assertSame($other->id, $this->mouse->setMain()->first()->id);
        $this->assertSame('Back Office', $this->mouse->fresh()->area);

        $far = $this->asset('Far tower', ['branch' => 'Alabang']);
        $wrong = [[$this->mouse, $far], [$this->mouse, $this->mouse], [$this->mouse, $this->monitor], [$this->tower, $other]];
        foreach ($wrong as [$asset, $main]) {
            $this->edit($asset, ['changes_set' => true, 'set_main_id' => $main->id, 'color' => 'Pink'])->assertSessionHasErrors('set_main_id');
            $this->assertNull($asset->fresh()->color);
        }
        $this->assertSame($other->id, $this->mouse->setMain()->first()->id);
    }

    public function test_changing_the_set_on_the_edit_form_waits_for_approval_and_needs_the_right_to_assign(): void
    {
        $this->actingAs($this->ana);
        $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => $this->tower->id])->assertSessionHasNoErrors();
        $this->assertSame([], $this->inSet());
        $change = AssetChangeRequest::sole();
        $this->assertSame([['label' => 'Part of set', 'now' => '', 'then' => "PC tower ({$this->tower->asset_tag})"]], $change->comparison[0]['changes']);
        $this->actingAs($this->lead)->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame(['Mouse'], $this->inSet());

        $this->actingAs($this->user('Inventory Assistant'));
        $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => ''])->assertForbidden();
        $this->edit($this->mouse, ['color' => 'Black'])->assertSessionHasNoErrors();
        $this->assertSame(['Mouse'], $this->inSet());
    }

    public function test_a_photo_sent_with_the_set_change_applies_it_when_the_photo_is_approved(): void
    {
        Storage::fake('local');
        config(['services.onedrive.enabled' => true]);
        $upload = \Mockery::mock(OneDriveAssetPhotoService::class);
        $upload->shouldReceive('upload')->andReturn(['item_id' => 'item', 'url' => 'https://example.test/photo']);
        $this->app->instance(OneDriveAssetPhotoService::class, $upload);
        $this->give($this->tower, $this->ana);

        foreach ([$this->tower->id => ['Mouse'], '' => []] as $mainId => $expected) {
            $before = $this->inSet();
            $this->actingAs($this->user('President'));
            $this->edit($this->mouse, ['changes_set' => true, 'set_main_id' => $mainId, 'image' => UploadedFile::fake()->image('mouse.jpg', 10, 10)])->assertSessionHasNoErrors();
            $this->assertSame($before, $this->inSet());
            $this->actingAs($this->lead);
            $this->post(route('asset-photo-review.decide', AssetPhotoSubmission::where('status', 'pending')->sole()), ['decision' => 'approved'])->assertSessionHasNoErrors();
            $this->assertSame($expected, $this->inSet());
        }
        $this->assertSame($this->ana->id, $this->mouse->fresh()->user_id);
    }
}
