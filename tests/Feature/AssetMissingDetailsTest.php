<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AssetTestPositions;
use Tests\TestCase;

/** Missing Details fills blanks on many assets and must never replace what someone else entered. */
class AssetMissingDetailsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'admin.assets.missing-details.fill';

    private function user(string $position = 'IT Team Leader', string $department = 'IT', string $branch = 'Makati'): User
    {
        return User::factory()->create([...AssetTestPositions::team($department, $branch, $position), 'role_id' => Role::firstOrCreate(['name' => 'Employee'])->id]);
    }

    private function asset(string $tag, array $values = []): Asset
    {
        return Asset::create([...['name' => 'Towel', 'asset_tag' => $tag, 'branch' => 'Makati', 'area' => 'Laundry', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 2], ...$values]);
    }

    private function fill(array ...$entries)
    {
        return $this->postJson(route(self::URL), ['entries' => $entries]);
    }

    public function test_it_fills_blanks_and_leaves_existing_details_alone(): void
    {
        $this->actingAs($this->user());
        [$blank, $priced] = [$this->asset('MKT-1'), $this->asset('MKT-2', ['unit_value' => 50])];

        $this->fill(['ids' => [$blank->id, $priced->id], 'field' => 'unit_value', 'value' => '99.50'])
            ->assertOk()->assertJson(['saved' => [$blank->id], 'skipped' => 1]);

        $this->assertEquals([99.5, 199], [$blank->fresh()->unit_value, $blank->fresh()->total_value]);
        $this->assertEquals(50, $priced->fresh()->unit_value);
    }

    public function test_a_wrong_entry_can_be_corrected_and_undone_but_not_after_someone_else_changed_it(): void
    {
        $this->actingAs($this->user());
        $asset = $this->asset('MKT-1');
        $this->fill(['ids' => [$asset->id], 'field' => 'unit_value', 'value' => '95'])->assertOk();
        $this->fill(['ids' => [$asset->id], 'field' => 'unit_value', 'value' => '99', 'was' => '95'])->assertJson(['skipped' => 0]);

        $asset->fresh()->update(['unit_value' => 500]);
        $this->fill(['ids' => [$asset->id], 'field' => 'unit_value', 'value' => null, 'was' => '99'])->assertJson(['skipped' => 1]);
        $this->assertEquals(500, $asset->fresh()->unit_value);

        $this->fill(['ids' => [$asset->id], 'field' => 'unit_value', 'value' => null, 'was' => '500'])->assertJson(['skipped' => 0]);
        $this->assertEquals([0, 0], [$asset->fresh()->unit_value, $asset->fresh()->total_value]);
    }

    public function test_sending_the_same_request_again_does_not_add_a_second_one_to_approvals(): void
    {
        $this->actingAs($this->user('IT Associate'));
        $asset = $this->asset('MKT-1');
        $send = fn (string $price) => $this->post(route(self::URL), ['entries' => [['ids' => [$asset->id], 'field' => 'unit_value', 'value' => $price]]])->assertSessionHasNoErrors()->assertSessionHas('success');

        $send('95');
        $send('95');
        $this->assertSame(1, AssetChangeRequest::count());

        $send('96');
        $this->assertSame(2, AssetChangeRequest::count(), 'a different request is still saved');

        AssetChangeRequest::query()->update(['status' => 'rejected']);
        $send('95');
        $this->assertSame(3, AssetChangeRequest::count(), 'it can be sent again after a decision');
    }

    public function test_none_counts_as_answered_until_a_value_is_entered(): void
    {
        $this->actingAs($this->user());
        $asset = $this->asset('MKT-1');

        $this->fill(['ids' => [$asset->id], 'field' => 'serial_no', 'none' => true])->assertJsonPath('assets.0.none', ['serial_no']);
        $this->fill(['ids' => [$asset->id], 'field' => 'serial_no', 'value' => 'SN-1'])->assertJsonPath('assets.0.none', [])->assertJsonPath('assets.0.serial_no', 'SN-1');
        $this->fill(['ids' => [$asset->id], 'field' => 'department', 'none' => true])->assertUnprocessable();
    }

    public function test_wrong_values_are_refused_and_nothing_is_saved(): void
    {
        $this->actingAs($this->user());
        AssetDropdownOption::firstOrCreate(['type' => 'status', 'value' => 'In Storage']);
        $this->asset('MKT-9', ['sticker_code' => 'ST-9', 'branch' => 'Makati']);
        [$one, $two] = [$this->asset('MKT-1', ['purchase_date' => '2026-01-10']), $this->asset('MKT-2')];
        $one->forceFill(['asset_status' => ''])->save();

        foreach ([
            ['field' => 'unit_value', 'value' => '-1'],
            ['field' => 'unit_value', 'value' => '0.001'],
            ['field' => 'purchase_date', 'value' => '2999-01-01'],
            ['field' => 'purchase_date', 'value' => '2026-02-31'],
            ['field' => 'warranty_expiration', 'value' => '2025-01-01'],
            ['field' => 'category', 'value' => 'Not a category'],
            ['field' => 'department', 'value' => 'Not a department'],
            ['field' => 'asset_status', 'value' => 'In Storage'],
            ['field' => 'sticker_code', 'value' => 'st-9'],
            ['field' => 'name', 'value' => 'Other'],
            ['field' => 'accountability', 'type' => 'individual', 'user_id' => 999],
            ['field' => 'accountability', 'type' => 'shared', 'department' => ''],
        ] as $entry) {
            $this->fill(['ids' => [$one->id], ...$entry])->assertUnprocessable();
        }
        $this->fill(['ids' => [$one->id, $two->id], 'field' => 'sticker_code', 'value' => 'ST-1'])->assertUnprocessable();
        $this->fill(['ids' => [$one->id], 'field' => 'sticker_code', 'value' => 'ST-1'], ['ids' => [$two->id], 'field' => 'sticker_code', 'value' => 'ST-1'])->assertUnprocessable();

        $this->assertNull($one->fresh()->sticker_code);
        $this->assertSame(0, DB::table('asset_detail_marks')->count());
    }

    public function test_different_assets_can_have_the_same_serial_number(): void
    {
        $this->actingAs($this->user());
        $this->asset('MKT-9', ['serial_no' => 'SN-9']);
        [$one, $two] = [$this->asset('MKT-1'), $this->asset('MKT-2')];
        $this->fill(['ids' => [$one->id], 'field' => 'serial_no', 'value' => 'SN-9'], ['ids' => [$two->id], 'field' => 'serial_no', 'value' => 'SN-9'])->assertOk();

        $this->assertSame(['SN-9', 'SN-9'], [$one->fresh()->serial_no, $two->fresh()->serial_no]);
    }

    public function test_a_shared_asset_goes_to_the_whole_department_without_a_notice_per_asset(): void
    {
        Notification::fake();
        $leader = $this->user('Veterinary Technician Team Leader', 'Veterinary Technicians');
        $tech = $this->user('Veterinary Technician', 'Veterinary Technicians');
        $this->actingAs($this->user());
        // The masterlist writes "Vet Tech"; the portal's department is "Veterinary Technicians".
        $asset = $this->asset('MKT-1', ['department' => 'Vet Tech']);

        $this->fill(['ids' => [$asset->id], 'field' => 'accountability', 'type' => 'shared', 'department' => 'Vet Tech', 'leader_id' => $tech->id])->assertOk();

        $asset->refresh();
        $this->assertSame(['shared', $leader->id, 'Vet Tech'], [$asset->accountability_type, (int) $asset->user_id, $asset->department]);
        $this->assertEqualsCanonicalizing([$leader->id, $tech->id], $asset->accountableUsers->pluck('id')->all());
        // Only the team leader has to accept it, and many at once still make one request.
        Notification::assertSentToTimes($leader, AssetAssignedNotification::class, 1);
        Notification::assertNotSentTo($tech, AssetAssignedNotification::class);
    }

    public function test_an_individual_asset_goes_to_one_person_and_a_held_asset_is_left_alone(): void
    {
        Notification::fake();
        [$anna, $ben] = [$this->user('Cashier', 'Cashier'), $this->user('Cashier', 'Cashier')];
        $this->actingAs($this->user());
        $asset = $this->asset('MKT-1');

        $this->fill(['ids' => [$asset->id], 'field' => 'accountability', 'type' => 'individual', 'user_id' => $anna->id])->assertJson(['skipped' => 0])->assertJsonPath('assets.0.held', 'individual');
        $this->fill(['ids' => [$asset->id], 'field' => 'accountability', 'type' => 'individual', 'user_id' => $ben->id])->assertJson(['skipped' => 1]);

        $this->assertEquals($anna->id, $asset->fresh()->user_id);
        Notification::assertSentTo($anna, AssetAssignedNotification::class);
    }

    public function test_many_individual_assets_can_become_shared_or_stay_individual(): void
    {
        [$leader, $other] = [$this->user('Cashier Team Leader', 'Cashier'), $this->user('Cashier', 'Cashier')];
        $this->actingAs($this->user());
        [$one, $two] = [$this->asset('MKT-1'), $this->asset('MKT-2')];
        $this->fill(['ids' => [$one->id, $two->id], 'field' => 'accountability', 'type' => 'individual', 'user_id' => $leader->id])->assertOk();

        $share = ['ids' => [$one->id], 'field' => 'accountability', 'type' => 'shared', 'department' => 'Cashier', 'leader_id' => $leader->id];
        $this->fill([...$share, 'from' => $other->id])->assertJson(['skipped' => 1]);
        $this->fill([...$share, 'from' => $leader->id])->assertJson(['skipped' => 0])->assertJsonPath('assets.0.held', 'shared');

        $this->fill(['ids' => [$two->id], 'field' => 'keep_individual', 'from' => $leader->id])->assertJsonPath('assets.0.kept', true);
        $two->fresh()->forceFill(['user_id' => $other->id])->save();
        $this->get(route('admin.assets.missing-details'))->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/AssetMissingDetails')->where('assets.1.kept', false));
    }

    public function test_an_interns_entries_wait_for_approval_as_one_request(): void
    {
        $asset = $this->asset('MKT-1');
        $taken = $this->asset('MKT-2');
        $this->actingAs($this->user('IT Intern'));
        $this->post(route(self::URL), ['entries' => [['ids' => [$asset->id], 'field' => 'unit_value', 'value' => 'abc']]])->assertSessionHasErrors('entries');
        $this->post(route(self::URL), ['entries' => [
            ['ids' => [$asset->id, $taken->id], 'field' => 'unit_value', 'value' => '75'],
            ['ids' => [$asset->id], 'field' => 'serial_no', 'none' => true],
        ]])->assertSessionHasNoErrors();

        $change = AssetChangeRequest::sole();
        $this->assertSame('Fill missing details: 2 assets (Price, Serial no.)', $change->summary);
        $this->assertEquals(0, $asset->fresh()->unit_value);
        $this->get(route('admin.assets.missing-details'))->assertInertia(fn (AssertableInertia $page) => $page->where('needsApproval', true)->where('waiting', ["{$asset->id}:unit_value", "{$taken->id}:unit_value", "{$asset->id}:serial_no"]));

        $taken->update(['unit_value' => 20]); // entered by someone else while the request waited
        $this->actingAs($this->user());
        $this->get(route('admin.assets.approvals.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.payload.units.0.new_value', '75')->where('requests.data.0.payload.units.0.assets', '2: Towel x2'));
        $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();

        $this->assertEquals([75, 20], [$asset->fresh()->unit_value, $taken->fresh()->unit_value]);
        $this->assertSame('approved', $change->fresh()->status);
    }

    public function test_more_assets_than_one_save_takes_are_one_request_with_every_asset_listed(): void
    {
        Asset::insert(array_map(fn ($n) => ['name' => 'Staples', 'asset_tag' => sprintf('MKT-%05d', $n), 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New', 'qty' => 1], range(1, 620)));
        $ids = Asset::orderBy('id')->pluck('id')->all();
        $entries = ['entries' => [['ids' => $ids, 'field' => 'color', 'value' => 'Blue']]];
        $this->actingAs($intern = $this->user('IT Intern'))->post(route(self::URL), $entries)->assertSessionHasNoErrors();
        $change = AssetChangeRequest::sole();
        $list = fn (array $query = []) => $this->getJson(route('admin.assets.approvals.index', ['assets_of' => $change->id, 'entry' => 0, ...$query]));
        $list()->assertOk()->assertJson(['total' => 620, 'found' => 620, 'pages' => 13])->assertJsonCount(50, 'assets')->assertJsonPath('assets.0.asset_tag', 'MKT-00001');
        $list(['page' => 13])->assertJsonCount(20, 'assets');
        $list(['search' => '00619'])->assertJson(['found' => 1, 'total' => 620]);
        $this->actingAs($this->user('IT Intern'))->getJson(route('admin.assets.approvals.index', ['assets_of' => $change->id]))->assertForbidden();

        // The same thing asked for other assets is grouped with it; another value is not.
        $this->actingAs($intern)->post(route(self::URL), ['entries' => [['ids' => [$ids[0]], 'field' => 'color', 'value' => 'Blue']]]);
        $this->post(route(self::URL), ['entries' => [['ids' => [$ids[0]], 'field' => 'color', 'value' => 'Red']]]);
        [$same, $again, $other] = AssetChangeRequest::orderBy('id')->get()->map(fn ($row) => \App\Services\AssetChangeApprovalService::sameKey($row))->all();
        $this->assertSame([true, false], [$same === $again, $same === $other]);

        $this->actingAs($this->user());
        $this->postJson(route(self::URL), $entries)->assertJsonValidationErrors('entries'); // a direct save stays short
        $this->post(route('admin.assets.approvals.approve', $change))->assertSessionHasNoErrors();
        $this->assertSame(620, Asset::where('color', 'Blue')->count());
    }

    public function test_a_large_request_is_approved_in_the_background(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \App\Support\AssetTask::workerSeen();
        $ids = array_map(fn ($n) => $this->asset("MKT-{$n}")->id, range(1, 101));
        $this->actingAs($this->user('IT Intern'));
        foreach ([$ids, [$ids[0]]] as $some) {
            $this->post(route(self::URL), ['entries' => [['ids' => $some, 'field' => 'color', 'value' => 'Blue']]])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->user())->post(route('admin.assets.approvals.bulk-approve'), ['ids' => AssetChangeRequest::pluck('id')->all()])->assertSessionHasNoErrors();

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunAssetApproval::class, 1);
        $this->assertSame(['pending', 'approved'], AssetChangeRequest::orderBy('id')->pluck('status')->all());
    }

    public function test_access_follows_the_asset_matrix(): void
    {
        $asset = $this->asset('MKT-1');
        $elsewhere = $this->asset('GH-1', ['branch' => 'Greenhills']);
        $price = fn (Asset $of) => ['ids' => [$of->id], 'field' => 'unit_value', 'value' => '75'];

        foreach (['Cashier' => 'Cashier', 'Accounting' => 'Accountant'] as $department => $position) {
            $this->actingAs($this->user($position, $department));
            $this->get(route('admin.assets.missing-details'))->assertRedirect(route('dashboard'));
            $this->fill($price($asset))->assertForbidden();
        }

        $this->actingAs($holder = $this->user('Inventory Assistant', 'Inventory'));
        $this->get(route('admin.assets.missing-details'))->assertInertia(fn (AssertableInertia $page) => $page->has('assets', 1)->where('canAssign', false));
        $this->fill($price($elsewhere))->assertForbidden();
        $this->fill(['ids' => [$asset->id], 'field' => 'accountability', 'type' => 'individual', 'user_id' => $holder->id])->assertForbidden();
        $this->assertSame(0, AssetChangeRequest::count());
    }
}
