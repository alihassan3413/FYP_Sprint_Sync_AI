<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\Task;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TaskEstimateTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::factory()->ownedBy($this->owner)->create();
        $this->project = Project::factory()->forWorkspace($this->workspace)->create();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(array $data): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('workspace.projects.tasks.store', [$this->workspace, $this->project]), ['title' => 'Carrier rate cards', ...$data]);
    }

    public function test_a_task_is_created_with_an_estimate(): void
    {
        $this->create(['estimate_minutes' => 150])->assertSessionHasNoErrors();

        $this->assertSame(150, Task::query()->sole()->estimate_minutes);
    }

    public function test_a_task_is_created_without_an_estimate(): void
    {
        $this->create([])->assertSessionHasNoErrors();
        $this->create(['title' => 'Second', 'estimate_minutes' => null])->assertSessionHasNoErrors();

        $this->assertSame([null, null], Task::query()->pluck('estimate_minutes')->all());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidEstimates(): array
    {
        return ['zero' => [0], 'negative' => [-30], 'too large' => [60001], 'fraction' => [1.5], 'text' => ['two hours']];
    }

    #[DataProvider('invalidEstimates')]
    public function test_invalid_estimates_are_rejected_on_create_and_edit(mixed $estimate): void
    {
        $this->create(['estimate_minutes' => $estimate])->assertSessionHasErrors('estimate_minutes');
        $this->assertSame(0, Task::query()->count());

        $task = Task::factory()->forProject($this->project)->create(['estimate_minutes' => 90]);
        $this->actingAs($this->owner)->put(route('workspace.projects.tasks.update', [$this->workspace, $this->project, $task]), ['title' => $task->title, 'estimate_minutes' => $estimate])
            ->assertSessionHasErrors('estimate_minutes');
        $this->assertSame(90, $task->refresh()->estimate_minutes);
    }
}
