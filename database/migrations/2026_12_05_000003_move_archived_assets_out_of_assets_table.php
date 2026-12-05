<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('archived_assets', function (Blueprint $table) {
            $table->json('accountability_snapshot')->nullable();
            $table->json('photo_submissions_snapshot')->nullable();
            $table->json('import_item_ids_snapshot')->nullable();
            $table->dropForeign(['source_asset_id']);
        });

        DB::table('assets')
            ->whereNotNull('archived_at')
            ->orderBy('id')
            ->chunkById(500, function ($assets) {
                foreach ($assets as $asset) {
                    DB::transaction(function () use ($asset) {
                        $snapshot = DB::table('archived_assets')
                            ->where('source_asset_id', $asset->id)
                            ->first();

                        if (! $snapshot) {
                            $attributes = (array) $asset;
                            $attributes['source_asset_id'] = $attributes['id'];
                            unset($attributes['id']);
                            DB::table('archived_assets')->insert($attributes);
                            $snapshot = DB::table('archived_assets')
                                ->where('source_asset_id', $asset->id)
                                ->first();
                        }

                        $relatedData = $this->captureRelatedData((int) $asset->id);
                        DB::table('archived_assets')
                            ->where('id', $snapshot->id)
                            ->update($relatedData);

                        if (Schema::hasTable('asset_user')) {
                            DB::table('asset_user')->where('asset_id', $asset->id)->delete();
                        }
                        if (Schema::hasTable('asset_photo_submissions')) {
                            DB::table('asset_photo_submissions')->where('asset_id', $asset->id)->delete();
                        }
                        if (Schema::hasTable('asset_import_items')) {
                            DB::table('asset_import_items')
                                ->where('asset_id', $asset->id)
                                ->update(['asset_id' => null]);
                        }
                        DB::table('assets')->where('id', $asset->id)->delete();
                    });
                }
            });
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::table('archived_assets')
                ->orderBy('id')
                ->chunkById(500, function ($archivedAssets) {
                    foreach ($archivedAssets as $archivedAsset) {
                        $assetId = (int) $archivedAsset->source_asset_id;
                        if (DB::table('assets')->where('id', $assetId)->exists()) {
                            throw new RuntimeException(
                                "Cannot restore archived asset {$assetId}: that ID is already in use."
                            );
                        }

                        $attributes = (array) $archivedAsset;
                        unset(
                            $attributes['id'],
                            $attributes['source_asset_id'],
                            $attributes['accountability_snapshot'],
                            $attributes['photo_submissions_snapshot'],
                            $attributes['import_item_ids_snapshot']
                        );
                        $attributes['id'] = $assetId;
                        DB::table('assets')->insert($attributes);

                        $this->restoreRelatedData($assetId, $archivedAsset);
                    }
                });
        });

        Schema::table('archived_assets', function (Blueprint $table) {
            $table->dropColumn([
                'accountability_snapshot',
                'photo_submissions_snapshot',
                'import_item_ids_snapshot',
            ]);
            $table->foreign('source_asset_id')
                ->references('id')
                ->on('assets')
                ->cascadeOnDelete();
        });
    }

    private function captureRelatedData(int $assetId): array
    {
        $accountability = Schema::hasTable('asset_user')
            ? DB::table('asset_user')->where('asset_id', $assetId)->get()->map(fn ($row) => (array) $row)->all()
            : [];
        $photoSubmissions = Schema::hasTable('asset_photo_submissions')
            ? DB::table('asset_photo_submissions')->where('asset_id', $assetId)->get()->map(fn ($row) => (array) $row)->all()
            : [];
        $importItemIds = Schema::hasTable('asset_import_items')
            ? DB::table('asset_import_items')->where('asset_id', $assetId)->pluck('id')->all()
            : [];

        return [
            'accountability_snapshot' => json_encode($accountability, JSON_THROW_ON_ERROR),
            'photo_submissions_snapshot' => json_encode($photoSubmissions, JSON_THROW_ON_ERROR),
            'import_item_ids_snapshot' => json_encode($importItemIds, JSON_THROW_ON_ERROR),
        ];
    }

    private function restoreRelatedData(int $assetId, object $archivedAsset): void
    {
        if (Schema::hasTable('asset_user')) {
            foreach (json_decode($archivedAsset->accountability_snapshot ?: '[]', true, 512, JSON_THROW_ON_ERROR) as $row) {
                unset($row['id']);
                $row['asset_id'] = $assetId;
                DB::table('asset_user')->insert($row);
            }
        }

        if (Schema::hasTable('asset_photo_submissions')) {
            foreach (json_decode($archivedAsset->photo_submissions_snapshot ?: '[]', true, 512, JSON_THROW_ON_ERROR) as $row) {
                unset($row['id']);
                $row['asset_id'] = $assetId;
                DB::table('asset_photo_submissions')->insert($row);
            }
        }

        if (Schema::hasTable('asset_import_items')) {
            $itemIds = json_decode($archivedAsset->import_item_ids_snapshot ?: '[]', true, 512, JSON_THROW_ON_ERROR);
            if ($itemIds !== []) {
                DB::table('asset_import_items')
                    ->whereIn('id', $itemIds)
                    ->whereNull('asset_id')
                    ->update(['asset_id' => $assetId]);
            }
        }
    }
};
