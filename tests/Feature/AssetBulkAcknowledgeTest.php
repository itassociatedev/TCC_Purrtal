<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetChangeRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Asset Approvals: the IT Supervisor acknowledges (approves) everything IT staff, Inventory and
 * Procurement do, in bulk. Employees no longer acknowledge anything themselves.
 */
class AssetBulkAcknowledgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
    }

    private function userWithPosition(string $position, string $department = 'IT'): User
    {
        $department = Department::firstOrCreate(['name' => $department]);
        $position = Position::firstOrCreate(['name' => $position], ['department_id' => $department->id]);

        return User::factory()->create(['position_id' => $position->id, 'department_id' => $department->id]);
    }

    private function queueAdditions(User $requester, int $count): void
    {
        $this->actingAs($requester);
        for ($i = 1; $i <= $count; $i++) {
            $this->post(route('admin.assets.store'), ['name' => "Queued Asset {$i}", 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New'])
                ->assertSessionHasNoErrors();
        }
    }

    public function test_supervisor_acknowledges_many_requests_at_once(): void
    {
        $associate = $this->userWithPosition('IT Associate');
        $supervisor = $this->userWithPosition('IT Team Leader');
        $this->queueAdditions($associate, 3);
        $ids = AssetChangeRequest::where('status', 'pending')->pluck('id')->all();
        $this->assertCount(3, $ids);

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => $ids])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, AssetChangeRequest::where('status', 'approved')->where('reviewed_by', $supervisor->id)->count());
        $this->assertSame(3, Asset::where('name', 'like', 'Queued Asset %')->count());
    }

    public function test_bulk_acknowledge_skips_requests_that_are_no_longer_pending(): void
    {
        $associate = $this->userWithPosition('IT Associate');
        $supervisor = $this->userWithPosition('IT Team Leader');
        $this->queueAdditions($associate, 2);
        $first = AssetChangeRequest::orderBy('id')->first();
        $first->update(['status' => 'rejected', 'reviewed_by' => $supervisor->id, 'reviewed_at' => now(), 'review_note' => 'no']);

        $this->actingAs($supervisor)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => AssetChangeRequest::pluck('id')->all()])
            ->assertSessionHasNoErrors();

        $this->assertSame('rejected', $first->fresh()->status);
        $this->assertSame(1, Asset::where('name', 'like', 'Queued Asset %')->count());
    }

    public function test_only_approvers_can_bulk_acknowledge(): void
    {
        $associate = $this->userWithPosition('IT Associate');
        $this->queueAdditions($associate, 1);
        $ids = AssetChangeRequest::pluck('id')->all();

        // The requester (an IT Associate with no handoff) can open the page but decides nothing.
        $this->actingAs($associate)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => $ids]);
        $this->assertSame('pending', AssetChangeRequest::first()->status);
        $this->assertSame(0, Asset::where('name', 'like', 'Queued Asset %')->count());

        $outsider = User::factory()->create();
        $this->actingAs($outsider)->post(route('admin.assets.approvals.bulk-approve'), ['ids' => $ids])->assertForbidden();
    }

    public function test_supervisor_and_evp_apply_their_own_changes_without_approval(): void
    {
        foreach (['IT Team Leader', 'Executive Vice President'] as $position) {
            $user = $this->userWithPosition($position, $position === 'IT Team Leader' ? 'IT' : 'Executive');
            $this->actingAs($user)->post(route('admin.assets.store'), ['name' => "Direct {$position}", 'branch' => 'Makati', 'condition' => 'Good', 'asset_status' => 'New'])
                ->assertSessionHasNoErrors();
            $this->assertDatabaseHas('assets', ['name' => "Direct {$position}"]);
        }
        $this->assertSame(0, AssetChangeRequest::count());
    }

    public function test_employees_have_nothing_to_acknowledge(): void
    {
        $employee = User::factory()->create();
        $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => 'MKT-00001', 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$employee->id], $employee->id, new AccountabilityContext(null, 'test'));
        $assignment = AssetAssignment::open()->firstOrFail();

        $this->assertFalse($assignment->isPendingAcknowledgment());
        $this->assertSame(0, AssetAssignment::pendingAcknowledgment()->count());
        $this->actingAs($employee)->post(route('staff.assets.acknowledge', $assignment), ['condition' => 'good'])->assertNotFound();
        $this->assertNull($assignment->fresh()->acknowledged_at);
    }
}
