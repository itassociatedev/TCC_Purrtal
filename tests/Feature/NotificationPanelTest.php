<?php

use App\Models\User;
use App\Notifications\TicketNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['status' => 'Active']);
    $this->other = User::factory()->create(['status' => 'Active']);
    DB::table('notifications')->delete();
    $this->add = function (?string $module, bool $read = false, ?User $user = null, int $minutesAgo = 0) {
        $user ??= $this->user;
        DB::table('notifications')->insert(['id' => $id = (string) Str::uuid(), 'type' => $module === 'ticketing' ? TicketNotification::class : 'Portal',
            'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => json_encode(array_filter(['module' => $module, 'message' => 'Hi'])),
            'read_at' => $read ? now() : null, 'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()]);

        return $id;
    };
    $this->actingAs($this->user);
});

it('counts each tab', function () {
    ($this->add)('ticketing');
    ($this->add)('assets');
    ($this->add)('assets', true);
    ($this->add)('tasks');
    ($this->add)('Task Module');
    ($this->add)(null);
    ($this->add)('PR');
    ($this->add)('assets', false, $this->other);

    $this->getJson(route('notifications.ticketing-feed'))->assertOk()
        ->assertJsonPath('groups', ['tickets' => ['unread' => 1, 'total' => 1], 'assets' => ['unread' => 1, 'total' => 2], 'tasks' => ['unread' => 2, 'total' => 2], 'others' => ['unread' => 2, 'total' => 2]])
        ->assertJsonPath('unread', 1)->assertJsonPath('portal.unread', 5)->assertJsonPath('portal.total', 6);
});

it('marks one tab as read and leaves the others and other people alone', function () {
    $asset = ($this->add)('assets');
    $theirs = ($this->add)('assets', false, $this->other);
    $plain = ($this->add)(null);
    $ticket = ($this->add)('ticketing');
    $unread = fn () => DB::table('notifications')->whereNull('read_at')->pluck('id')->sort()->values()->all();

    $this->postJson(route('notifications.mark-all-read'), ['group' => 'assets'])->assertOk();
    expect($unread())->toBe(collect([$theirs, $plain, $ticket])->sort()->values()->all());
    $this->postJson(route('notifications.mark-all-read'), ['group' => 'all'])->assertOk();
    expect($unread())->toBe([$theirs]);
    $this->postJson(route('notifications.mark-all-read'), ['group' => 'everything'])->assertStatus(422);
});

it('clears only what was read, in the chosen tab', function () {
    ($this->add)('assets', true);
    $left = collect([($this->add)('assets'), ($this->add)(null, true), ($this->add)('assets', true, $this->other)]);

    $this->postJson(route('notifications.clear'), ['group' => 'assets'])->assertOk();
    expect(DB::table('notifications')->pluck('id')->sort()->values()->all())->toBe($left->sort()->values()->all());
});

it('loads older ones of a tab without gaps, also when many share one time', function () {
    foreach (range(1, 45) as $one) ($this->add)('assets', false, null, $one > 30 ? 5 : 1);
    ($this->add)('tasks');
    $before = null;
    $seen = collect();
    do {
        $page = $this->getJson(route('notifications.load-more', array_filter(['group' => 'assets', 'before' => $before]) + ['offset' => 0]))->assertOk()->json('notifications');
        $seen = $seen->concat(array_column($page, 'id'));
        $before = end($page)['id'] ?? null;
    } while (count($page) === 20);
    expect($seen)->toHaveCount(45)->and($seen->unique())->toHaveCount(45);
});

it('answers a read without sending a page', function () {
    $id = ($this->add)('assets');
    $this->postJson(route('notifications.read', $id))->assertNoContent();
    expect(DB::table('notifications')->value('read_at'))->not->toBeNull();
    $this->postJson(route('notifications.read', ($this->add)('assets', false, $this->other)))->assertNotFound();
});
