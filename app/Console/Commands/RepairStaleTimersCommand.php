<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\TimeTracking\Actions\RepairStaleTimersAction;
use App\Modules\TimeTracking\Support\Durations;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

final class RepairStaleTimersCommand extends Command
{
    protected $signature = 'time:repair-stale-timers
        {workspace? : The workspace slug}
        {--all : Every workspace}
        {--apply : Make the corrections (without it, only report)}';

    protected $description = 'Report, and with --apply correct, timers left running past the limit and entries longer than the limit';

    public function handle(RepairStaleTimersAction $action): int
    {
        $workspaces = $this->workspaces();

        if ($workspaces === null) {
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        if ($apply && app()->isProduction() && ! $this->confirmedInProduction()) {
            $this->error('Not applied. Run the dry run first, then re-run with --apply and type the confirmation.');

            return self::FAILURE;
        }

        foreach ($workspaces as $workspace) {
            $plan = $action->plan($workspace);
            $this->report($workspace, $plan);

            if ($apply && ($plan['sessions'] !== [] || $plan['entries'] !== [])) {
                $result = $action->apply($workspace);
                $this->info("Applied: stopped {$result['stopped']} timers and adjusted {$result['adjusted']} entries.");
            }
        }

        if (! $apply) {
            $this->comment('Dry run: nothing was changed. Re-run with --apply to correct.');
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Workspace>|null
     */
    private function workspaces(): ?Collection
    {
        if ($this->option('all')) {
            return Workspace::query()->orderBy('id')->get();
        }

        $slug = $this->argument('workspace');

        if ($slug === null) {
            $this->error('Name a workspace slug, or pass --all.');

            return null;
        }

        $workspace = Workspace::query()->where('slug', $slug)->first();

        if ($workspace === null) {
            $this->error("No workspace with the slug \"{$slug}\".");

            return null;
        }

        return collect([$workspace]);
    }

    private function confirmedInProduction(): bool
    {
        if (! $this->input->isInteractive()) {
            return false;
        }

        $expected = $this->option('all') ? 'ALL' : (string) $this->argument('workspace');

        return $this->ask("This changes production time data. Type \"{$expected}\" to continue") === $expected;
    }

    /**
     * @param  array{cap: int, sessions: list<array<string, mixed>>, entries: list<array<string, mixed>>}  $plan
     */
    private function report(Workspace $workspace, array $plan): void
    {
        $this->line("Workspace {$workspace->slug} (timer limit ".Durations::short($plan['cap']).')');

        if ($plan['sessions'] === [] && $plan['entries'] === []) {
            $this->line('  Nothing to repair.');

            return;
        }

        if ($plan['sessions'] !== []) {
            $this->table(['Person', 'Project', 'State', 'Started', 'Running', 'Stop at', 'Records'], array_map(fn (array $row) => [
                $row['person'], $row['project'], $row['state'], $row['started_at'], Durations::short($row['running_seconds']), $row['stop_at'], Durations::short($row['recorded_seconds']),
            ], $plan['sessions']));
        }

        if ($plan['entries'] !== []) {
            $this->table(['Person', 'Project', 'Started', 'Duration', 'Adjustment'], array_map(fn (array $row) => [
                $row['person'], $row['project'], $row['started_at'] ?? '-', Durations::short($row['duration_seconds']), '-'.Durations::short(abs($row['adjustment_seconds'])),
            ], $plan['entries']));
        }
    }
}
