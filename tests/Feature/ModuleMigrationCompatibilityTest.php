<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ModuleMigrationCompatibilityTest extends TestCase
{
    public function test_password_status_normalization_preserves_other_statuses(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('status');
        });
        DB::table('users')->insert(array_map(fn ($status) => ['status' => $status],
            ['Password reset', 'Password Reset', 'Active', 'Inactive']));
        $migration = require database_path('migrations/2026_10_27_000000_normalize_password_reset_status_on_users.php');
        $migration->up();
        $migration->up(); // Re-running the data normalization must be harmless.
        $this->assertSame(['Password Reset', 'Password Reset', 'Active', 'Inactive'], DB::table('users')->orderBy('id')->pluck('status')->all());
    }

    public function test_product_snapshot_backfill_survives_product_deletion(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('purchase_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
        });
        $product = DB::table('products')->insertGetId(['name' => 'Historical item']);
        DB::table('purchase_request_items')->insert(['product_id' => $product]);
        (require database_path('migrations/2026_09_14_113317_modify_purchase_request_items_for_historical_snapshot.php'))->up();
        $this->assertSame('Historical item', DB::table('purchase_request_items')->value('product_name'));
        DB::table('products')->where('id', $product)->delete();
        $this->assertDatabaseHas('purchase_request_items', ['product_id' => null, 'product_name' => 'Historical item']);
    }
}
