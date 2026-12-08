<?php

namespace Database\Factories;

use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AssetStaffRequest> */
class AssetStaffRequestFactory extends Factory
{
    protected $model = AssetStaffRequest::class;

    public function definition(): array
    {
        return [
            'assignment_id' => AssetAssignment::factory(),
            'asset_id' => fn (array $a) => AssetAssignment::find($a['assignment_id'])->asset_id,
            'user_id' => fn (array $a) => AssetAssignment::find($a['assignment_id'])->user_id,
            'kind' => 'issue',
            'issue_type' => 'other',
            'description' => $this->faker->sentence(),
            'status' => 'open',
        ];
    }
}
