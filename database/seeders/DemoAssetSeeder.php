<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetArchiver;
use App\Services\AssetChangeApprovalService;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Add clearly marked examples to the local asset database.
 *
 * This seeder is deliberately not called by DatabaseSeeder. Run it explicitly in a local environment.
 */
class DemoAssetSeeder extends Seeder
{
    private const MARKER = '[DEMO ASSET DATA]';

    public function run(): void
    {
        $branch = Branch::where('name', 'Makati')->firstOrFail();
        $department = Department::firstOrCreate(['name' => 'DEMO Asset Team']);
        $employeeRole = Role::whereRaw('LOWER(name) = ?', ['employee'])->firstOrFail();
        $leaderPosition = Position::firstOrCreate(['name' => 'DEMO Asset Team Leader', 'department_id' => $department->id]);
        $staffPosition = Position::firstOrCreate(['name' => 'DEMO Asset Staff', 'department_id' => $department->id]);

        $staff = $this->demoUser(
            'demo.assets.staff@local.test',
            'DEMO Asset Staff',
            $employeeRole,
            $branch,
            $department,
            $staffPosition
        );
        $teammate = $this->demoUser(
            'demo.assets.teammate@local.test',
            'DEMO Asset Teammate',
            $employeeRole,
            $branch,
            $department,
            $leaderPosition
        );

        $assets = [];
        foreach ($this->examples() as $tag => $details) {
            if ($tag === 'DEMO-EXAMPLE-013' && DB::table('archived_assets')->where('asset_tag', $tag)->exists()) {
                continue;
            }

            $assets[$tag] = $this->demoAsset($tag, $details, $department->name);
        }

        $this->makeSet($assets['DEMO-EXAMPLE-003'], [
            $assets['DEMO-EXAMPLE-004'],
            $assets['DEMO-EXAMPLE-005'],
        ]);

        AssetAssignment::firstOrCreate(
            [
                'asset_id' => $assets['DEMO-EXAMPLE-001']->id,
                'user_id' => $teammate->id,
                'assigned_at' => Carbon::parse('2026-01-15 09:00:00'),
            ],
            [
                'asset_tag' => $assets['DEMO-EXAMPLE-001']->asset_tag,
                'user_name' => $teammate->name,
                'accountability_type' => 'individual',
                'is_team_leader' => false,
                'released_at' => Carbon::parse('2026-05-20 17:00:00'),
                'release_reason' => 'transferred',
                'source' => 'edit',
            ]
        );

        $laptopAssignment = $this->assign($assets['DEMO-EXAMPLE-001'], [$staff], $staff, 'individual', Carbon::parse('2026-05-21 09:00:00'));
        $this->assign($assets['DEMO-EXAMPLE-002'], [$staff, $teammate], $teammate, 'shared');
        $issueAssignment = $this->assign($assets['DEMO-EXAMPLE-006'], [$staff], $staff, 'individual');
        $returnAssignment = $this->assign($assets['DEMO-EXAMPLE-007'], [$teammate], $teammate, 'individual');

        $this->request($issueAssignment, 'issue', 'damaged', 'DEMO: the laptop keyboard has one sticky key; please inspect it.');
        $this->request($returnAssignment, 'return', null, 'DEMO: the employee is ready to return this laptop.');

        if (isset($assets['DEMO-EXAMPLE-013'])) {
            $this->archiveExample($assets['DEMO-EXAMPLE-013']);
        }
        $this->pendingApproval($staff, $department->name);

        $this->command?->info('Demo asset examples are ready. Search the Assets page for DEMO-EXAMPLE-.');
        $this->command?->info('Demo staff login: demo.assets.staff@local.test / DemoAsset2026!');
        $this->command?->info('Shared team login: demo.assets.teammate@local.test / DemoAsset2026!');
    }

    private function demoUser(
        string $email,
        string $name,
        Role $role,
        Branch $branch,
        Department $department,
        Position $position
    ): User {
        $user = User::where('email', $email)->first();
        if ($user) {
            if ($user->name !== $name || (int) $user->role_id !== (int) $role->id) {
                throw new RuntimeException("The demo email {$email} already belongs to a different account.");
            }

            return $user;
        }

        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => 'DemoAsset2026!',
            'email_verified_at' => now(),
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'status' => 'Active',
            'is_rotating' => false,
            'device_limit' => 20,
            'authorized_device_ids' => [],
            'failed_login_attempts' => 0,
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function examples(): array
    {
        $today = now()->startOfDay();

        return [
            'DEMO-EXAMPLE-001' => [
                'name' => 'DEMO | Individual laptop with assignment history',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-14', 'serial_no' => 'DEMO-SN-LAP-001', 'color' => 'Silver',
                'purchase_date' => '2024-01-15', 'warranty_expiration' => '2027-01-15', 'unit_value' => 55000,
                'remarks' => 'Assigned to the demo staff account; includes a previous holder in accountability history.',
            ],
            'DEMO-EXAMPLE-002' => [
                'name' => 'DEMO | Shared tablet for the demo team',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Excellent', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-TAB-10', 'serial_no' => 'DEMO-SN-TAB-002', 'color' => 'Graphite',
                'purchase_date' => '2025-07-10', 'warranty_expiration' => '2027-07-10', 'unit_value' => 28000,
                'remarks' => 'Shared with both demo staff accounts; the team leader is shown in accountability.',
            ],
            'DEMO-EXAMPLE-003' => [
                'name' => 'DEMO | Workstation tower — set main item',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-TOWER-01', 'serial_no' => 'DEMO-SN-PC-003', 'color' => 'Black',
                'purchase_date' => '2025-05-12', 'warranty_expiration' => '2028-05-12', 'unit_value' => 72000,
                'remarks' => 'Main item in a set with a monitor and docking station.',
            ],
            'DEMO-EXAMPLE-004' => [
                'name' => 'DEMO | Workstation monitor — set part',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-MON-24', 'serial_no' => 'DEMO-SN-MON-004', 'color' => 'Black',
                'purchase_date' => '2025-05-12', 'warranty_expiration' => '2028-05-12', 'unit_value' => 14500,
                'remarks' => 'Follows the workstation tower as part of the demo asset set.',
            ],
            'DEMO-EXAMPLE-005' => [
                'name' => 'DEMO | Workstation docking station — set part',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-DOCK-01', 'serial_no' => 'DEMO-SN-DOCK-005', 'color' => 'Black',
                'purchase_date' => '2025-05-12', 'warranty_expiration' => '2028-05-12', 'unit_value' => 6400,
                'remarks' => 'Follows the workstation tower as part of the demo asset set.',
            ],
            'DEMO-EXAMPLE-006' => [
                'name' => 'DEMO | Laptop with open issue request',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-13', 'serial_no' => 'DEMO-SN-LAP-006', 'color' => 'Blue',
                'purchase_date' => '2024-09-01', 'warranty_expiration' => '2026-09-01', 'unit_value' => 49000,
                'remarks' => 'Assigned to demo staff; has an open sample issue request.',
            ],
            'DEMO-EXAMPLE-007' => [
                'name' => 'DEMO | Laptop with open return request',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Fair', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-15', 'serial_no' => 'DEMO-SN-LAP-007', 'color' => 'Gray',
                'purchase_date' => '2023-03-08', 'warranty_expiration' => '2025-03-08', 'unit_value' => 42000,
                'remarks' => 'Assigned to the demo teammate; has an open sample return request.',
            ],
            'DEMO-EXAMPLE-008' => [
                'name' => 'DEMO | Office printer under maintenance',
                'category' => 'Office Equipment', 'classification' => 'Capex', 'condition' => 'For Repair', 'asset_status' => 'Maintenance',
                'model_no' => 'DEMO-PRINT-01', 'serial_no' => 'DEMO-SN-PRN-008', 'color' => 'White',
                'purchase_date' => '2022-10-02', 'warranty_expiration' => '2024-10-02', 'unit_value' => 18500,
                'remarks' => 'Sample repair state for condition and status filters.',
            ],
            'DEMO-EXAMPLE-009' => [
                'name' => 'DEMO | Camera with missing details',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => null, 'serial_no' => null, 'color' => 'Black',
                'purchase_date' => null, 'warranty_expiration' => null, 'unit_value' => 32000,
                'remarks' => 'Intentionally missing model, serial, purchase, and warranty details for the Missing Details page.',
            ],
            'DEMO-EXAMPLE-010' => [
                'name' => 'DEMO | Camera with warranty expiring soon',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Excellent', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-CAM-02', 'serial_no' => 'DEMO-SN-CAM-010', 'color' => 'Black',
                'purchase_date' => $today->copy()->subMonths(11)->toDateString(), 'warranty_expiration' => $today->copy()->addDays(30)->toDateString(), 'unit_value' => 38000,
                'remarks' => 'Warranty expiry is 30 days from the seed date.',
            ],
            'DEMO-EXAMPLE-011' => [
                'name' => 'DEMO | Obsolete laptop with expired warranty',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Obsolete', 'asset_status' => 'Inactive',
                'model_no' => 'DEMO-OLD-01', 'serial_no' => 'DEMO-SN-OLD-011', 'color' => 'Black',
                'purchase_date' => '2020-04-15', 'warranty_expiration' => '2023-04-15', 'unit_value' => 30000,
                'remarks' => 'Sample inactive asset with an expired warranty.',
            ],
            'DEMO-EXAMPLE-012' => [
                'name' => 'DEMO | Broken monitor',
                'category' => 'Electronics', 'classification' => 'Capex', 'condition' => 'Broken', 'asset_status' => 'Maintenance',
                'model_no' => 'DEMO-MON-OLD', 'serial_no' => 'DEMO-SN-MON-012', 'color' => 'Black',
                'purchase_date' => '2021-05-20', 'warranty_expiration' => '2023-05-20', 'unit_value' => 9000,
                'remarks' => 'Sample broken device; no real photo or repair ticket is attached.',
            ],
            'DEMO-EXAMPLE-013' => [
                'name' => 'DEMO | Retired projector in Archived Assets',
                'category' => 'Office Equipment', 'classification' => 'Capex', 'condition' => 'Fair', 'asset_status' => 'Disposed',
                'model_no' => 'DEMO-PROJ-01', 'serial_no' => 'DEMO-SN-PROJ-013', 'color' => 'White',
                'purchase_date' => '2019-02-10', 'warranty_expiration' => '2021-02-10', 'unit_value' => 24000,
                'remarks' => 'Archived demo record; can be restored from Archived Assets.',
            ],
            'DEMO-EXAMPLE-014' => [
                'name' => 'DEMO | Reusable tools kit',
                'category' => 'Tools', 'classification' => 'Non-Capex', 'condition' => 'Good', 'asset_status' => 'In Storage',
                'model_no' => 'DEMO-TOOL-01', 'serial_no' => 'DEMO-SN-TOOL-014', 'color' => 'Red',
                'purchase_date' => '2025-11-04', 'warranty_expiration' => null, 'unit_value' => 4200,
                'remarks' => 'Example non-capital item with no warranty expiry.',
            ],
        ];
    }

    /** @param array<string, mixed> $details */
    private function demoAsset(string $tag, array $details, string $department): Asset
    {
        $existing = Asset::where('asset_tag', $tag)->first();
        if ($existing) {
            if (!str_contains((string) $existing->remarks, self::MARKER)) {
                throw new RuntimeException("The asset tag {$tag} is already in use by a non-demo asset.");
            }

            return $existing;
        }

        return Asset::create([
            ...$details,
            'asset_tag' => $tag,
            'branch' => 'Back Office',
            'department' => $department,
            'area' => 'Office Area',
            'supplier_name' => 'DEMO Sample Supplier',
            'qty' => 1,
            'total_value' => $details['unit_value'],
            'accountability_type' => 'individual',
            'remarks' => self::MARKER.' '.($details['remarks'] ?? ''),
        ]);
    }

    /** @param list<User> $users */
    private function assign(Asset $asset, array $users, User $leader, string $type, ?Carbon $assignedAt = null): AssetAssignment
    {
        $asset->forceFill([
            'user_id' => $leader->id,
            'assigned_personnel' => $leader->name,
            'accountability_type' => $type,
            'asset_status' => 'Assigned',
        ])->save();

        foreach ($users as $user) {
            $isLeader = (int) $user->id === (int) $leader->id;
            DB::table('asset_user')->updateOrInsert(
                ['asset_id' => $asset->id, 'user_id' => $user->id],
                [
                    'accountability_type' => $type,
                    'is_team_leader' => $isLeader,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            if (!AssetAssignment::open()->where('asset_id', $asset->id)->where('user_id', $user->id)->exists()) {
                AssetAssignment::create([
                    'asset_id' => $asset->id,
                    'user_id' => $user->id,
                    'assigned_at' => $assignedAt ?? now(),
                    'asset_tag' => $asset->asset_tag,
                    'user_name' => $user->name,
                    'accountability_type' => $type,
                    'is_team_leader' => $isLeader,
                    'source' => 'edit',
                ]);
            }
        }

        return AssetAssignment::where('asset_id', $asset->id)
            ->where('user_id', $leader->id)
            ->whereNull('released_at')
            ->latest('id')
            ->firstOrFail();
    }

    /** @param list<Asset> $parts */
    private function makeSet(Asset $main, array $parts): void
    {
        foreach ($parts as $part) {
            DB::table('asset_set_items')->insertOrIgnore([
                'asset_id' => $part->id,
                'main_asset_id' => $main->id,
            ]);
        }
    }

    private function request(AssetAssignment $assignment, string $kind, ?string $issueType, string $description): void
    {
        AssetStaffRequest::firstOrCreate(
            [
                'assignment_id' => $assignment->id,
                'kind' => $kind,
            ],
            [
                'asset_id' => $assignment->asset_id,
                'user_id' => $assignment->user_id,
                'issue_type' => $issueType,
                'description' => $description,
                'status' => 'open',
            ]
        );
    }

    private function archiveExample(Asset $asset): void
    {
        if (DB::table('archived_assets')->where('asset_tag', $asset->asset_tag)->exists()) {
            return;
        }

        app(AssetArchiver::class)->archive($asset, null, null, AssetArchiver::REASON_ARCHIVED);
    }

    private function pendingApproval(User $requester, string $department): void
    {
        $payload = [
            'name' => 'DEMO | Asset awaiting approval',
            'asset_tag' => 'DEMO-APPROVAL-001',
            'category' => 'Electronics',
            'classification' => 'Capex',
            'department' => $department,
            'branch' => 'Back Office',
            'area' => 'Office Area',
            'purchase_date' => now()->subDays(10)->toDateString(),
            'supplier_name' => 'DEMO Sample Supplier',
            'warranty_expiration' => now()->addYear()->toDateString(),
            'condition' => 'Good',
            'unit_value' => 26000,
            'qty' => 1,
            'asset_status' => 'In Storage',
            'model_no' => 'DEMO-PENDING-01',
            'serial_no' => 'DEMO-SN-PENDING-001',
            'color' => 'Black',
            'remarks' => self::MARKER.' Pending-create example for the Asset Approvals page.',
            'accountability_type' => 'individual',
        ];

        $approvedExample = Asset::where('asset_tag', $payload['asset_tag'])->first();
        if ($approvedExample) {
            if (str_contains((string) $approvedExample->remarks, self::MARKER)) {
                return;
            }

            throw new RuntimeException('The demo approval asset tag is already in use.');
        }

        Notification::fake();
        $request = Request::create('/admin/assets', 'POST', $payload);
        $request->setUserResolver(fn () => $requester);
        app(AssetChangeApprovalService::class)->submit($request, 'admin.assets.store');
    }
}
