<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The "forgot password" request saved "Password reset" while the admin reset saved
     * "Password Reset", so Employee Management showed two statuses. Use one spelling.
     */
    public function up(): void
    {
        // Case-sensitive match. MySQL needs BINARY; SQLite (test database) compares case-sensitively already.
        $caseSensitiveMatch = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            ? 'BINARY status = ?'
            : 'status = ?';

        DB::table('users')
            ->whereRaw($caseSensitiveMatch, ['Password reset'])
            ->update(['status' => 'Password Reset']);
    }

    public function down(): void
    {
        // Nothing to restore: both spellings meant the same status
    }
};
