<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every page reads the signed-in user's feed and counts it (HandleInertiaRequests).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'created_at'], 'notifications_feed_index');
            $table->index(['notifiable_type', 'notifiable_id', 'type', 'read_at'], 'notifications_counts_index');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_feed_index');
            $table->dropIndex('notifications_counts_index');
        });
    }
};
