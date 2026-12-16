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
        // MySQL needs BINARY for an exact case match; SQLite equality is case-sensitive.
        $users = DB::table('users');
        if (DB::getDriverName() === 'mysql') {
            $users->whereRaw('BINARY status = ?', ['Password reset']);
        } else {
            $users->where('status', 'Password reset');
        }
        $users->update(['status' => 'Password Reset']);
    }

    public function down(): void
    {
        // Nothing to restore: both spellings meant the same status
    }
};
