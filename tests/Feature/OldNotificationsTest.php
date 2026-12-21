<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OldNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_notifications_read_over_90_days_ago_are_deleted(): void
    {
        $user = User::factory()->create();
        DB::table('notifications')->delete();
        $add = function (string $name, ?int $readDaysAgo) use ($user) {
            DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => $name, 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}', 'read_at' => $readDaysAgo === null ? null : now()->subDays($readDaysAgo), 'created_at' => now()->subDays(200), 'updated_at' => now()]);
        };
        $add('read long ago', 91);
        $add('read recently', 89);
        $add('never read', null);

        $this->artisan('notifications:delete-old-read --pretend')->expectsOutputToContain('1 read')->assertSuccessful();
        $this->assertSame(3, DB::table('notifications')->count());

        $this->artisan('notifications:delete-old-read')->assertSuccessful();
        $this->assertSame(['never read', 'read recently'], DB::table('notifications')->orderBy('type')->pluck('type')->all());
    }
}
