<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_plans', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->date('work_date');
            $table->string('blockers', 1000)->nullable();
            $table->timestamps();

            $table->unique(['person_id', 'work_date']);
            $table->index(['workspace_id', 'work_date']);
        });

        Schema::create('daily_plan_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('daily_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 200);
            $table->string('project_name')->nullable();
            $table->string('status', 16)->default('planned');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['daily_plan_id', 'position']);
            $table->unique(['daily_plan_id', 'task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_plan_items');
        Schema::dropIfExists('daily_plans');
    }
};
