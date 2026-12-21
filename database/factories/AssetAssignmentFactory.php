<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AssetAssignment> */
class AssetAssignmentFactory extends Factory
{
    protected $model = AssetAssignment::class;

    public function definition(): array
    {
        return [
            'asset_id' => fn () => Asset::create(['name' => 'Factory Asset', 'asset_tag' => 'MKT-'.$this->faker->unique()->numerify('9####')])->id,
            'asset_tag' => fn (array $a) => Asset::find($a['asset_id'])?->asset_tag ?? 'MKT-00000',
            'user_id' => User::factory(),
            'user_name' => fn (array $a) => User::find($a['user_id'])?->name ?? 'Unknown',
            'accountability_type' => 'individual',
            'is_team_leader' => false,
            'assigned_at' => now(),
            'source' => 'edit',
        ];
    }

    public function released(string $reason = 'unassigned'): static
    {
        return $this->state(fn () => ['released_at' => now(), 'release_reason' => $reason]);
    }
}
