<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_policies', function (Blueprint $table) {
            $table->unsignedInteger('silent_timer_seconds')->nullable()->after('max_timer_seconds');
            $table->unsignedInteger('lunch_tolerance_seconds')->nullable()->after('silent_timer_seconds');
            $table->unsignedInteger('idle_auto_accept_seconds')->nullable()->after('lunch_tolerance_seconds');
        });

        Schema::table('time_sessions', function (Blueprint $table) {
            $table->timestamp('last_activity_at')->nullable()->after('state_changed_at');
            $table->timestamp('silence_warned_at')->nullable()->after('last_activity_at');
        });

        Schema::table('time_reviews', function (Blueprint $table) {
            $table->string('decided_by_rule', 40)->nullable()->after('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('time_reviews', function (Blueprint $table) {
            $table->dropColumn('decided_by_rule');
        });

        Schema::table('time_sessions', function (Blueprint $table) {
            $table->dropColumn(['last_activity_at', 'silence_warned_at']);
        });

        Schema::table('time_policies', function (Blueprint $table) {
            $table->dropColumn(['silent_timer_seconds', 'lunch_tolerance_seconds', 'idle_auto_accept_seconds']);
        });
    }
};
