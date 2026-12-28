<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OverviewCommentsPayloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_comment_authors_carry_only_name_and_photo(): void
    {
        $role = \App\Models\Role::forceCreate(['name' => 'admin']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $a = Announcement::forceCreate(['title' => 'T', 'author' => 'A', 'content' => 'C']);
        Comment::create(['user_id' => $user->id, 'announcement_id' => $a->id, 'content' => 'hi']);
        $res = $this->actingAs($user)->get('/dashboard');
        $res->assertOk();
        $c = $res->viewData('page')['props']['announcements'][0]['comments'][0] ?? null;
        $this->assertNotNull($c);
        $this->assertSame($user->name, $c['user']['name']);
        $this->assertArrayNotHasKey('email', $c['user']);
    }
}
