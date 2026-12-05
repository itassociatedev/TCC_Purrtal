<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_asset_id')->unique()->constrained('assets')->cascadeOnDelete();
            $table->string('name');
            $table->string('asset_tag')->index();
            $table->string('category')->nullable();
            $table->string('classification')->nullable();
            $table->string('department')->nullable();
            $table->string('branch')->nullable();
            $table->string('assigned_personnel')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('accountability_type', 20)->default('personal');
            $table->string('area')->nullable();
            $table->date('purchase_date')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('supplier_name')->nullable();
            $table->date('warranty_expiration')->nullable();
            $table->string('deviation')->nullable();
            $table->string('condition')->default('Good');
            $table->decimal('unit_value', 12, 2)->default(0);
            $table->integer('qty')->default(1);
            $table->decimal('total_value', 12, 2)->default(0);
            $table->string('asset_status')->default('New');
            $table->string('image_path')->nullable();
            $table->string('model_no')->nullable();
            $table->string('serial_no')->nullable();
            $table->string('color')->nullable();
            $table->text('remarks')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('accountability_form')->nullable();
            $table->timestamp('archived_at')->index();
            $table->timestamps();
        });

        DB::table('assets')
            ->whereNotNull('archived_at')
            ->orderBy('id')
            ->chunkById(500, function ($assets) {
                foreach ($assets as $asset) {
                    $attributes = (array) $asset;
                    $attributes['source_asset_id'] = $attributes['id'];
                    unset($attributes['id']);

                    DB::table('archived_assets')->insert($attributes);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_assets');
    }
};
