<?php

use App\Models\Branch;
use App\Models\DutyMeal;
use App\Models\DutyMealParticipant;
use App\Models\Role;
use App\Models\User;
use App\Services\TaskModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists each employee duty meal choice by date on attendance', function () {
    $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'status' => 'Active']);
    $branch = Branch::firstOrCreate(['name' => 'Makati'], ['code' => 'MKT']);
    $meal = DutyMeal::create(['branch_id' => $branch->id, 'duty_date' => '2026-12-18', 'main_meal' => 'Adobo', 'alt_meal' => 'Tinola']);
    DutyMealParticipant::create(['duty_meal_id' => $meal->id, 'user_id' => $admin->id, 'choice' => 'alt']);

    $this->actingAs($admin)->get('/attendance/overview')->assertOk()->assertInertia(fn ($page) => $page
        ->where('employees.0.duty_meals', ['2026-12-18' => 'alt']));
});

it('does not reuse one roster match for another name', function () {
    $listed = collect(json_decode(file_get_contents(resource_path('js/Pages/Tasks/companyRosterReference.json')), true))->first();

    expect(app(TaskModuleAccess::class)->position(new User(['name' => $listed['name']])))->toBe($listed['position'])
        ->and(app(TaskModuleAccess::class)->position(new User(['name' => 'Nobody Listed Anywhere'])))->toBe('');
});
