<?php

use App\Models\User;
use App\Notifications\TicketNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// MariaDB refuses a total that is also sorted, which took down every page after login. SQLite allows it.
it('counts notifications in one query without sorting them', function () {
    $user = User::factory()->create(['status' => 'Active']);
    foreach ([['Portal', null], ['Portal', now()], [TicketNotification::class, null]] as [$type, $readAt]) {
        DB::table('notifications')->insert([
            'id' => Str::uuid(), 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => '{}', 'read_at' => $readAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    DB::enableQueryLog();
    $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn ($page) => $page
        ->where('auth.totalNotificationsCount', 2)
        ->where('auth.unreadNotificationsCount', 1)
        ->where('auth.ticketUnreadNotificationsCount', 1));

    $totals = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'portal_total'));
    expect($totals)->toHaveCount(1)->and($totals->first())->not->toContain('order by');
});
