<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\User;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Accountability plan, Phase 6: Profile and My Assets read one source (MyAccountability). */
class AssetMyAccountabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Employee acknowledgment is retired by default; these tests cover the legacy flow behind its switch.
        config(['asset-accountability.acknowledgment_enabled' => true]);
    }

    private function give(User $user, string $tag): Asset
    {
        $asset = Asset::create(['name' => 'Item '.$tag, 'asset_tag' => $tag, 'condition' => 'Good']);
        app(AssetAccountabilityService::class)->assign($asset, 'individual', [$user->id], $user->id, new AccountabilityContext(null, 'test'));

        return $asset;
    }

    /** 2 personal (one acknowledged), 1 shared where the user leads, 1 open request. */
    private function employeeWithAssets(): array
    {
        $employee = User::factory()->create(['name' => 'Ana Cruz']);
        $member = User::factory()->create(['name' => 'Ben Dy']);
        $laptop = $this->give($employee, 'MKT-00001');
        $phone = $this->give($employee, 'MKT-00002');
        $printer = Asset::create(['name' => 'Printer', 'asset_tag' => 'MKT-00003']);
        app(AssetAccountabilityService::class)->assign($printer, 'shared', [$employee->id, $member->id], $employee->id, new AccountabilityContext(null, 'test'));

        AssetAssignment::open()->where('user_id', $employee->id)->whereIn('asset_id', [$phone->id, $printer->id])
            ->update(['acknowledged_at' => now(), 'acknowledgment_method' => 'in_app']);
        AssetStaffRequest::create(['asset_id' => $phone->id, 'user_id' => $employee->id, 'kind' => 'issue', 'issue_type' => 'damaged', 'description' => 'x', 'status' => 'open']);

        return compact('employee', 'member', 'laptop', 'phone', 'printer');
    }

    public function test_profile_shows_correct_counts_and_rows(): void
    {
        ['employee' => $employee, 'laptop' => $laptop] = $this->employeeWithAssets();

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(function ($page) use ($laptop) {
                $props = $page->toArray()['props'];
                $this->assertSame(['individual' => 2, 'shared' => 1, 'pending' => 1, 'open_requests' => 1], $props['accountability']['summary']);
                $personal = collect($props['accountability']['individual'])->keyBy('asset_tag');
                $this->assertTrue($personal['MKT-00001']['pending']);
                $this->assertSame($laptop->id, $personal['MKT-00001']['id']);
                $this->assertFalse($personal['MKT-00002']['pending']);
                $shared = $props['accountability']['shared'][0];
                $this->assertTrue($shared['is_team_leader']);
                $this->assertSame('Ana Cruz', $shared['leader_name']);
                $this->assertArrayNotHasKey('assets', $props['auth']['user']);
            });
    }

    public function test_member_sees_the_leader_name(): void
    {
        ['member' => $member] = $this->employeeWithAssets();

        $this->actingAs($member)->get(route('profile.edit'))
            ->assertInertia(function ($page) {
                $shared = $page->toArray()['props']['accountability']['shared'][0];
                $this->assertFalse($shared['is_team_leader']);
                $this->assertSame('Ana Cruz', $shared['leader_name']);
            });
    }

    public function test_acknowledging_from_the_profile_removes_it_from_pending(): void
    {
        ['employee' => $employee, 'laptop' => $laptop] = $this->employeeWithAssets();
        $row = AssetAssignment::open()->where('asset_id', $laptop->id)->firstOrFail();

        $this->actingAs($employee)->from(route('profile.edit'))
            ->post(route('staff.assets.acknowledge', $row), ['condition' => 'good'])
            ->assertRedirect(route('profile.edit'));

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertInertia(fn ($page) => $page->where('accountability.summary.pending', 0)->etc());
    }

    public function test_my_assets_lists_only_own_assets_with_details(): void
    {
        ['employee' => $employee] = $this->employeeWithAssets();
        $this->give(User::factory()->create(), 'MKT-00099');

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $assets = collect([...$props['accountability']['individual'], ...$props['accountability']['shared']])->keyBy('asset_tag');
                $this->assertSame(['MKT-00001', 'MKT-00002', 'MKT-00003'], $assets->keys()->sort()->values()->all());
                $this->assertCount(2, $props['accountability']['individual']);
                $this->assertCount(1, $props['accountability']['shared']);

                $printer = $assets['MKT-00003']['my_accountability'];
                $this->assertSame('shared', $printer['type']);
                $this->assertTrue($printer['can_request_return']);
                $this->assertSame(['Ana Cruz', 'Ben Dy'], collect($printer['members'])->pluck('name')->all());
                // Members see names, leader flag and acknowledgment only.
                $this->assertSame(['name', 'is_you', 'is_team_leader', 'acknowledged'], array_keys($printer['members'][1]));
                $this->assertFalse($printer['members'][1]['acknowledged']);

                $phone = $assets['MKT-00002']['my_accountability'];
                $this->assertTrue($phone['has_open_issue']);
                $this->assertSame('open', $phone['requests'][0]['status']);
                $this->assertCount(1, $phone['history']);
            });
    }

    public function test_the_old_my_assets_address_opens_the_profile_section(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->get(route('staff.assets.index'))->assertRedirect(route('profile.edit', ['assets' => 1]));
        $this->actingAs($employee)->get(route('staff.assets.index', ['asset' => 12]))->assertRedirect(route('profile.edit', ['asset' => 12]));
        // The asset module sends people without access there too.
        $this->actingAs($employee)->get(route('admin.assets.index'))->assertRedirect(route('staff.assets.index'));
    }

    public function test_shared_member_cannot_request_a_return_in_the_props(): void
    {
        ['member' => $member] = $this->employeeWithAssets();

        $this->actingAs($member)->get(route('profile.edit'))
            ->assertInertia(function ($page) {
                $printer = $page->toArray()['props']['accountability']['shared'][0]['my_accountability'];
                $this->assertFalse($printer['can_request_return']);
            });
    }

    public function test_my_history_only_contains_the_users_own_rows(): void
    {
        ['employee' => $employee, 'member' => $member, 'laptop' => $laptop] = $this->employeeWithAssets();
        $service = app(AssetAccountabilityService::class);
        $service->assign($laptop, 'individual', [$member->id], $member->id, new AccountabilityContext(null, 'test'));
        $service->assign($laptop, 'individual', [$employee->id], $employee->id, new AccountabilityContext(null, 'test'));

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertInertia(function ($page) {
                $laptop = collect($page->toArray()['props']['accountability']['individual'])->firstWhere('asset_tag', 'MKT-00001')['my_accountability'];
                $this->assertCount(2, $laptop['history']);
                $this->assertSame('transferred', $laptop['history'][1]['release_reason']);
            });
    }

    public function test_pages_no_longer_receive_the_asset_list(): void
    {
        ['employee' => $employee] = $this->employeeWithAssets();

        $this->actingAs($employee)->get(route('profile.edit'))
            ->assertInertia(function ($page) {
                $user = $page->toArray()['props']['auth']['user'];
                $this->assertArrayNotHasKey('assets', $user);
                $this->assertTrue($user['has_assigned_assets']);
                $this->assertSame(1, $user['pending_acknowledgments']);
            });
    }

    public function test_employee_without_assets_gets_empty_profile_data(): void
    {
        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertInertia(fn ($page) => $page
                ->where('accountability.summary', ['individual' => 0, 'shared' => 0, 'pending' => 0, 'open_requests' => 0])
                ->where('auth.user.has_assigned_assets', false)
                ->etc());
    }

    public function test_the_form_still_lists_personal_and_shared_assets(): void
    {
        ['employee' => $employee] = $this->employeeWithAssets();

        $pdf = app(\App\Services\AccountabilityForms::class)->pdf(app(\App\Services\AccountabilityForms::class)->print($employee, $employee));

        $this->assertStringContainsString('(MKT-00001) Tj', $pdf);
        $this->assertStringContainsString('(MKT-00003) Tj', $pdf);
    }
}
