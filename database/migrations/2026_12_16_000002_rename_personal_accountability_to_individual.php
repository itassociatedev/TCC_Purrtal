<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Personal" accountability is now called "Individual" everywhere, including the stored value, so the
 * database matches what people see. Covers the columns, plus queued or stored JSON that carries the value.
 */
return new class extends Migration
{
    private const JSON_COLUMNS = [
        'asset_change_requests' => ['payload'],
        'asset_import_items' => ['before_values'],
        'asset_photo_submissions' => ['asset_data'],
    ];

    public function up(): void
    {
        foreach (['assets', 'asset_user', 'archived_assets'] as $table) {
            if (Schema::hasColumn($table, 'accountability_type')) {
                DB::table($table)->where('accountability_type', 'personal')->update(['accountability_type' => 'individual']);
                $this->setDefault($table, 'individual');
            }
        }

        if (Schema::hasTable('asset_assignments')) {
            $this->setAssignmentEnum(['personal', 'individual', 'shared']);
            DB::table('asset_assignments')->where('accountability_type', 'personal')->update(['accountability_type' => 'individual']);
            $this->setAssignmentEnum(['individual', 'shared']);
        }

        $this->rewriteJson('personal', 'individual');
    }

    public function down(): void
    {
        foreach (['assets', 'asset_user', 'archived_assets'] as $table) {
            if (Schema::hasColumn($table, 'accountability_type')) {
                DB::table($table)->where('accountability_type', 'individual')->update(['accountability_type' => 'personal']);
                $this->setDefault($table, 'personal');
            }
        }

        if (Schema::hasTable('asset_assignments')) {
            $this->setAssignmentEnum(['personal', 'individual', 'shared']);
            DB::table('asset_assignments')->where('accountability_type', 'individual')->update(['accountability_type' => 'personal']);
            $this->setAssignmentEnum(['personal', 'shared']);
        }

        $this->rewriteJson('individual', 'personal');
    }

    private function setDefault(string $table, string $default): void
    {
        Schema::table($table, fn (Blueprint $t) => $t->string('accountability_type', 20)->default($default)->change());
    }

    /** MySQL keeps a real ENUM; other drivers (the SQLite test database) fall back to a plain string. */
    private function setAssignmentEnum(array $values): void
    {
        if (DB::getDriverName() === 'mysql') {
            $list = implode(',', array_map(fn ($v) => "'$v'", $values));
            DB::statement("ALTER TABLE `asset_assignments` MODIFY `accountability_type` ENUM($list) NOT NULL");

            return;
        }

        Schema::table('asset_assignments', fn (Blueprint $t) => $t->string('accountability_type', 20)->change());
    }

    private function rewriteJson(string $from, string $to): void
    {
        foreach (self::JSON_COLUMNS as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    continue;
                }
                DB::table($table)->whereNotNull($column)->where($column, 'like', "%$from%")->orderBy('id')
                    ->each(function ($row) use ($table, $column, $from, $to) {
                        $data = json_decode((string) $row->$column, true);
                        if (!is_array($data)) {
                            return;
                        }
                        $changed = false;
                        $data = $this->walk($data, $from, $to, $changed);
                        if ($changed) {
                            DB::table($table)->where('id', $row->id)->update([$column => json_encode($data)]);
                        }
                    });
            }
        }
    }

    private function walk(array $data, string $from, string $to, bool &$changed): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->walk($value, $from, $to, $changed);
            } elseif (in_array($key, ['type', 'accountability_type'], true) && $value === $from) {
                $data[$key] = $to;
                $changed = true;
            }
        }

        return $data;
    }
};
