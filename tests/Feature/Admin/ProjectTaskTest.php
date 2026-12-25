<?php

namespace Tests\Feature\Admin;

use App\Enums\ProjectTaskStatus;
use App\Enums\TaskTagColor;
use App\Models\Project;
use App\Models\ProjectRequirement;
use App\Models\ProjectTask;
use App\Models\TaskTag;
use App\Models\TaskTimeEntry;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskUpdatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTaskTest extends TestCase
{
    use RefreshDatabase;

    private function tipTapJson(string $plainText): string
    {
        return (string) json_encode([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => $plainText],
                    ],
                ],
            ],
        ]);
    }

    /**
     * @return array{team: Team, head: User, client: User, project: Project}
     */
    private function projectWithTeamHead(): array
    {
        $team = Team::factory()->create();
        $head = User::factory()->teamHead()->withPrimaryTeam($team)->create();
        $client = User::factory()->client()->create();
        $project = Project::factory()->create(['client_user_id' => $client->id]);
        $project->teams()->sync([$team->id]);

        return ['team' => $team, 'head' => $head, 'client' => $client, 'project' => $project];
    }

    private function allowClientToCreateTasks(User $client): void
    {
        $client->forceFill(['can_create_tasks' => true])->save();
    }

    public function test_team_head_can_view_tasks_index(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Index')
                ->has('tasks')
                ->where('can_manage_project', true));
    }

    public function test_tasks_index_defaults_assignee_to_current_user_and_status_to_to_do(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.assignee_id', (string) $head->id)
                ->where('filters.status', [ProjectTaskStatus::ToDo->value]));

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.index', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.assignee_id', '')
                ->where('filters.status', [ProjectTaskStatus::ToDo->value]));
    }

    public function test_tasks_index_can_clear_default_assignee_and_status_filters(): void
    {
        extract($this->projectWithTeamHead());

        ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => null,
                'status' => ProjectTaskStatus::Backlog,
                'title' => 'Unassigned backlog',
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'assignee_id' => 'all',
                'status' => 'all',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.assignee_id', '')
                ->where('filters.status', [])
                ->where('tasks', fn ($tasks) => collect($tasks)->contains(
                    fn (array $task): bool => $task['title'] === 'Unassigned backlog',
                )));
    }

    public function test_create_page_renders_for_authorized_user(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.create', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Create')
                ->where('project.id', $project->id)
                ->has('status_options')
                ->has('assignable_users')
                ->has('requirements')
                ->has('parent_tasks')
                ->has('defaults')
                ->where('defaults.status', ProjectTaskStatus::ToDo->value)
                ->where('defaults.assignee_user_id', (string) $head->id)
                ->has('cancel_href'));
    }

    public function test_unauthorized_user_cannot_view_create_page(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.create', $project))
            ->assertForbidden();
    }

    public function test_store_accepts_tiptap_description(): void
    {
        extract($this->projectWithTeamHead());

        $description = $this->tipTapJson('Rich task body');

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.create', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Rich description task',
                'description' => $description,
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => null,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $task = ProjectTask::query()->where('title', 'Rich description task')->first();
        $this->assertNotNull($task);
        $this->assertSame($description, $task->description);
    }

    public function test_edit_page_renders_for_authorized_user(): void
    {
        extract($this->projectWithTeamHead());

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Editable task',
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.edit', [$project, $task]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Edit')
                ->where('project.id', $project->id)
                ->where('task.id', $task->id)
                ->where('task.title', 'Editable task')
                ->has('status_options')
                ->has('assignable_users')
                ->has('requirements')
                ->has('parent_tasks')
                ->has('cancel_href'));
    }

    public function test_unauthorized_user_cannot_view_edit_page(): void
    {
        extract($this->projectWithTeamHead());

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.edit', [$project, $task]))
            ->assertForbidden();
    }

    public function test_update_accepts_tiptap_description(): void
    {
        extract($this->projectWithTeamHead());

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Before edit',
                'description' => 'Plain legacy text',
            ]);

        $description = $this->tipTapJson('Updated rich body');

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.edit', [$project, $task]))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Before edit',
                'description' => $description,
                'status' => ProjectTaskStatus::ToDo->value,
                'return' => route('admin.projects.tasks.show', [$project, $task]),
            ])
            ->assertRedirect(route('admin.projects.tasks.show', [$project, $task]));

        $this->assertSame($description, $task->fresh()->description);
    }

    public function test_team_head_can_view_task_show(): void
    {
        extract($this->projectWithTeamHead());

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Visible task',
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.show', [$project, $task]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Show')
                ->where('task.title', 'Visible task')
                ->where('task.parent', null));
    }

    public function test_task_show_returns_404_when_task_belongs_to_other_project(): void
    {
        extract($this->projectWithTeamHead());
        $other = Project::factory()->create(['client_user_id' => $client->id]);
        $other->teams()->sync([$team->id]);

        $task = ProjectTask::factory()
            ->forProject($other)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.show', [$project, $task]))
            ->assertNotFound();
    }

    public function test_client_can_view_task_show_on_own_project(): void
    {
        extract($this->projectWithTeamHead());

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.show', [$project, $task]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Show')
                ->where('task.can_update', false)
                ->where('task.can_delete', false));
    }

    public function test_task_show_includes_remaining_seconds_from_my_time_including_open_entry(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
                'estimated_minutes' => 120,
            ]);

        TaskTimeEntry::factory()
            ->forTask($task)
            ->forUser($staff)
            ->between(
                Carbon::parse('2026-05-07 08:00:00'),
                Carbon::parse('2026-05-07 08:30:00'),
            )
            ->create();

        Carbon::setTestNow(Carbon::parse('2026-05-07 09:10:00'));

        TaskTimeEntry::factory()
            ->forTask($task)
            ->forUser($staff)
            ->running()
            ->create([
                'started_at' => Carbon::parse('2026-05-07 09:00:00'),
            ]);

        $this->actingAs($staff)
            ->get(route('admin.projects.tasks.show', [$project, $task]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('time_tracking.totals.my_all_time_seconds', 40 * 60)
                ->where('time_tracking.totals.remaining_seconds', 80 * 60));

        Carbon::setTestNow();
    }

    public function test_parent_status_update_cascades_to_descendants(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.show', [$project, $parent]))
            ->patch(route('admin.projects.tasks.update', [$project, $parent]), [
                'title' => $parent->title,
                'status' => ProjectTaskStatus::Blocked->value,
            ])
            ->assertRedirect(route('admin.projects.tasks.show', [$project, $parent]));

        $this->assertSame(ProjectTaskStatus::Blocked, $parent->fresh()->status);
        $this->assertSame(ProjectTaskStatus::Blocked, $child->fresh()->status);
    }

    public function test_child_status_update_does_not_cascade_to_parent_or_siblings(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $sibling = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.show', [$project, $child]))
            ->patch(route('admin.projects.tasks.update', [$project, $child]), [
                'title' => $child->title,
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertRedirect(route('admin.projects.tasks.show', [$project, $child]));

        $this->assertSame(ProjectTaskStatus::ToDo, $parent->fresh()->status);
        $this->assertSame(ProjectTaskStatus::InProgress, $child->fresh()->status);
        $this->assertSame(ProjectTaskStatus::ToDo, $sibling->fresh()->status);
    }

    public function test_task_show_lists_direct_subtasks(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Parent work',
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::InProgress,
                'title' => 'Child step',
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.show', [$project, $parent]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Show')
                ->has('task.subtasks', 1)
                ->where('task.subtasks.0.id', $child->id)
                ->where('task.subtasks.0.title', 'Child step')
                ->where('task.subtasks.0.status_label', ProjectTaskStatus::InProgress->label()));
    }

    public function test_staff_on_project_team_can_store_task(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Staff logged task',
                'description' => null,
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => null,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('project_tasks', [
            'project_id' => $project->id,
            'title' => 'Staff logged task',
            'created_by_user_id' => $staff->id,
        ]);
    }

    public function test_client_cannot_store_task_on_own_project(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($client)
            ->from(route('admin.projects.requirements.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Client task',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();
    }

    public function test_client_can_create_and_assign_task_when_client_is_allowed(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);
        $assignee = User::factory()->withPrimaryTeam($team)->create();

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.create', $project))
            ->assertOk();

        $this->actingAs($client)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Client requested task',
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => $assignee->id,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('project_tasks', [
            'project_id' => $project->id,
            'title' => 'Client requested task',
            'assignee_user_id' => $assignee->id,
            'created_by_user_id' => $client->id,
        ]);
    }

    public function test_client_cannot_create_task_when_project_restricts_client_tasks(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);
        $project->update(['client_can_create_tasks' => false]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.create', $project))
            ->assertForbidden();

        $this->actingAs($client)
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Restricted client task',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('project_tasks', [
            'project_id' => $project->id,
            'title' => 'Restricted client task',
        ]);
    }

    public function test_client_cannot_update_or_delete_own_task_when_project_restricts_client_tasks(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);
        $project->update(['client_can_create_tasks' => false]);

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $client->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Restricted own task',
            ]);

        $this->actingAs($client)
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Should not change',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('admin.projects.tasks.destroy', [$project, $task]))
            ->assertForbidden();

        $this->assertSame('Restricted own task', $task->fresh()->title);
    }

    public function test_allowed_client_cannot_create_task_on_another_allowed_clients_project(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);

        $otherClient = User::factory()->client()->create(['can_create_tasks' => true]);
        $otherProject = Project::factory()->create(['client_user_id' => $otherClient->id]);
        $otherProject->teams()->sync([$team->id]);

        $this->actingAs($client)
            ->post(route('admin.projects.tasks.store', $otherProject), [
                'title' => 'Cross client task',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();
    }

    public function test_client_can_edit_reassign_and_delete_own_untaken_task_when_client_is_allowed(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);
        $assignee = User::factory()->withPrimaryTeam($team)->create();
        $newAssignee = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $client->id,
                'assignee_user_id' => $assignee->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original client task',
            ]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.edit', [$project, $task]))
            ->assertOk();

        $this->actingAs($client)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Updated client task',
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => $newAssignee->id,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $task->refresh();
        $this->assertSame('Updated client task', $task->title);
        $this->assertSame($newAssignee->id, $task->assignee_user_id);

        $this->actingAs($client)
            ->from(route('admin.projects.tasks.index', $project))
            ->delete(route('admin.projects.tasks.destroy', [$project, $task]))
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseMissing('project_tasks', ['id' => $task->id]);
    }

    public function test_client_cannot_update_or_delete_own_task_after_staff_start_work(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);

        $inProgressTask = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $client->id,
                'status' => ProjectTaskStatus::InProgress,
                'title' => 'Started task',
            ]);

        $this->actingAs($client)
            ->patch(route('admin.projects.tasks.update', [$project, $inProgressTask]), [
                'title' => 'Should not change',
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('admin.projects.tasks.destroy', [$project, $inProgressTask]))
            ->assertForbidden();

        $timedTask = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $client->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Timed task',
            ]);

        TaskTimeEntry::factory()
            ->forTask($timedTask)
            ->forUser($head)
            ->create();

        $this->actingAs($client)
            ->patch(route('admin.projects.tasks.update', [$project, $timedTask]), [
                'title' => 'Should not change',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('admin.projects.tasks.destroy', [$project, $timedTask]))
            ->assertForbidden();

        $this->assertSame('Started task', $inProgressTask->fresh()->title);
        $this->assertSame('Timed task', $timedTask->fresh()->title);
    }

    public function test_client_cannot_edit_or_delete_staff_created_task_when_client_is_allowed(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Staff task',
            ]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.edit', [$project, $task]))
            ->assertForbidden();

        $this->actingAs($client)
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Client edit',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('admin.projects.tasks.destroy', [$project, $task]))
            ->assertForbidden();

        $this->assertSame('Staff task', $task->fresh()->title);
    }

    public function test_client_cannot_create_edit_or_delete_tasks_on_another_clients_project(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);

        $otherClient = User::factory()->client()->create();
        $otherProject = Project::factory()->create(['client_user_id' => $otherClient->id]);
        $otherProject->teams()->sync([$team->id]);
        $otherTask = ProjectTask::factory()
            ->forProject($otherProject)
            ->create([
                'created_by_user_id' => $otherClient->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($client)
            ->get(route('admin.projects.tasks.create', $otherProject))
            ->assertForbidden();

        $this->actingAs($client)
            ->post(route('admin.projects.tasks.store', $otherProject), [
                'title' => 'Cross client task',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->patch(route('admin.projects.tasks.update', [$otherProject, $otherTask]), [
                'title' => 'Cross client edit',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertForbidden();

        $this->actingAs($client)
            ->delete(route('admin.projects.tasks.destroy', [$otherProject, $otherTask]))
            ->assertForbidden();
    }

    public function test_client_cannot_start_timer_when_client_is_allowed(): void
    {
        extract($this->projectWithTeamHead());
        $this->allowClientToCreateTasks($client);

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $client->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($client)
            ->post(route('admin.projects.tasks.timer.start', [$project, $task]))
            ->assertForbidden();
    }

    public function test_team_head_can_store_task_without_requirement(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'General task',
                'description' => null,
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => null,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('project_tasks', [
            'project_id' => $project->id,
            'title' => 'General task',
            'project_requirement_id' => null,
        ]);
    }

    public function test_store_sends_assignment_notification_to_assignee(): void
    {
        extract($this->projectWithTeamHead());
        $assignee = User::factory()->withPrimaryTeam($team)->create();

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Assigned task',
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => $assignee->id,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('notifications', [
            'type' => TaskAssignedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $assignee->id,
        ]);
    }

    public function test_estimation_required_project_rejects_missing_estimate_on_store(): void
    {
        extract($this->projectWithTeamHead());
        $project->update(['estimation_required' => true]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Needs estimate',
                'status' => ProjectTaskStatus::ToDo->value,
            ])
            ->assertSessionHasErrors('estimated_minutes');
    }

    public function test_subtask_must_match_parent_requirement_link(): void
    {
        extract($this->projectWithTeamHead());
        $reqA = ProjectRequirement::factory()->create(['project_id' => $project->id, 'created_by_user_id' => $client->id]);
        $reqB = ProjectRequirement::factory()->create(['project_id' => $project->id, 'created_by_user_id' => $client->id]);

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'project_requirement_id' => $reqA->id,
                'parent_project_task_id' => null,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Child',
                'status' => ProjectTaskStatus::ToDo->value,
                'parent_project_task_id' => $parent->id,
                'project_requirement_id' => $reqB->id,
                'estimated_minutes' => 30,
            ])
            ->assertSessionHasErrors('project_requirement_id');
    }

    public function test_team_head_can_store_subtask_under_existing_subtask(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Parent',
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::InProgress,
                'title' => 'Child',
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Grandchild',
                'status' => ProjectTaskStatus::ToDo->value,
                'parent_project_task_id' => $child->id,
                'estimated_minutes' => 15,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('project_tasks', [
            'project_id' => $project->id,
            'title' => 'Grandchild',
            'parent_project_task_id' => $child->id,
        ]);
    }

    public function test_update_rejects_moving_task_under_its_descendant(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::InProgress,
            ]);

        $grandchild = ProjectTask::factory()
            ->forProject($project)
            ->childOf($child)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::Done,
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $parent]), [
                'title' => $parent->title,
                'status' => $parent->status->value,
                'parent_project_task_id' => $grandchild->id,
            ])
            ->assertSessionHasErrors('parent_project_task_id');
    }

    public function test_scoped_update_returns_404_when_task_belongs_to_other_project(): void
    {
        extract($this->projectWithTeamHead());
        $other = Project::factory()->create(['client_user_id' => $client->id]);
        $other->teams()->sync([$team->id]);

        $task = ProjectTask::factory()
            ->forProject($other)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => $task->title,
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertNotFound();
    }

    public function test_staff_assignee_who_is_not_creator_cannot_change_title(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original',
            ]);

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Changed',
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertSessionHasErrors('title');
    }

    public function test_staff_creator_can_update_all_fields_including_title(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $staff->id,
                'assignee_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original',
            ]);

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Renamed by creator',
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertSame('Renamed by creator', $task->fresh()->title);
    }

    public function test_update_with_same_assignee_sends_task_updated_notification(): void
    {
        extract($this->projectWithTeamHead());
        $assignee = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $assignee->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original title',
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => 'Retitled task',
                'status' => ProjectTaskStatus::ToDo->value,
                'assignee_user_id' => $assignee->id,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('notifications', [
            'type' => TaskUpdatedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $assignee->id,
        ]);
    }

    public function test_update_with_changed_assignee_sends_assignment_notification_only_to_new_assignee(): void
    {
        extract($this->projectWithTeamHead());
        $oldAssignee = User::factory()->withPrimaryTeam($team)->create();
        $newAssignee = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $oldAssignee->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'title' => $task->title,
                'status' => ProjectTaskStatus::InProgress->value,
                'assignee_user_id' => $newAssignee->id,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('notifications', [
            'type' => TaskAssignedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $newAssignee->id,
        ]);

        $this->assertDatabaseMissing('notifications', [
            'type' => TaskAssignedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $oldAssignee->id,
        ]);

        $this->assertDatabaseMissing('notifications', [
            'type' => TaskUpdatedNotification::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $newAssignee->id,
        ]);
    }

    public function test_staff_creator_can_delete_own_task(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->delete(route('admin.projects.tasks.destroy', [$project, $task]))
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseMissing('project_tasks', ['id' => $task->id]);
    }

    public function test_staff_assignee_cannot_delete_task_they_did_not_create(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($staff)
            ->delete(route('admin.projects.tasks.destroy', [$project, $task]))
            ->assertForbidden();
    }

    public function test_staff_assignee_can_update_status_only(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original',
            ]);

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertSame(ProjectTaskStatus::InProgress, $task->fresh()->status);
    }

    public function test_tasks_index_includes_ancestor_rows_when_descendant_matches_search(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'Parent umbrella',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'ChildMatchTokenXYZ',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'search' => 'ChildMatchTokenXYZ',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Index')
                ->where('tasks', fn ($tasks) => count($tasks) >= 2));
    }

    public function test_tasks_index_paginates_each_status_section(): void
    {
        extract($this->projectWithTeamHead());

        ProjectTask::factory()->count(25)->forProject($project)->create([
            'created_by_user_id' => $head->id,
            'assignee_user_id' => $head->id,
            'status' => ProjectTaskStatus::ToDo,
        ]);
        ProjectTask::factory()->count(22)->forProject($project)->create([
            'created_by_user_id' => $head->id,
            'assignee_user_id' => $head->id,
            'status' => ProjectTaskStatus::InProgress,
        ]);

        $countByStatus = static fn (array $tasks, ProjectTaskStatus $status): int => collect($tasks)
            ->where('status', $status->value)
            ->count();

        $query = ['project' => $project, 'status' => 'all'];

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 10)
                ->where('status_meta.to_do.total', 25)
                ->where('status_meta.to_do.current_page', 1)
                ->where('status_meta.to_do.last_page', 5)
                ->where('status_meta.to_do.per_page', 5)
                ->where('status_meta.in_progress.total', 22)
                ->where('status_meta.backlog.total', 0)
                ->where('status_meta.backlog.last_page', 1));

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [...$query, 'page_to_do' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tasks', fn ($tasks) => $countByStatus(collect($tasks)->all(), ProjectTaskStatus::ToDo) === 10
                    && $countByStatus(collect($tasks)->all(), ProjectTaskStatus::InProgress) === 5)
                ->where('status_meta.to_do.current_page', 2)
                ->where('status_meta.in_progress.current_page', 1));

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [...$query, 'page_to_do' => 99]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('status_meta.to_do.current_page', 5)
                ->where('tasks', fn ($tasks) => $countByStatus(collect($tasks)->all(), ProjectTaskStatus::ToDo) === 25));
    }

    public function test_tasks_index_pagination_counts_ancestors_in_their_own_status(): void
    {
        extract($this->projectWithTeamHead());

        $parent = ProjectTask::factory()->forProject($project)->create([
            'created_by_user_id' => $head->id,
            'title' => 'Blocked parent',
            'status' => ProjectTaskStatus::Blocked,
        ]);

        ProjectTask::factory()->forProject($project)->childOf($parent)->create([
            'created_by_user_id' => $head->id,
            'title' => 'PagedChildToken',
            'status' => ProjectTaskStatus::ToDo,
        ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'assignee_id' => 'all',
                'search' => 'PagedChildToken',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 2)
                ->where('status_meta.to_do.total', 1)
                ->where('status_meta.blocked.total', 1)
                ->where('tasks', fn ($tasks) => collect($tasks)->pluck('title')->sort()->values()->all() === ['Blocked parent', 'PagedChildToken']));
    }

    public function test_linked_task_defaults_to_phase_one_when_max_is_one(): void
    {
        extract($this->projectWithTeamHead());
        $requirement = ProjectRequirement::factory()->create([
            'project_id' => $project->id,
            'created_by_user_id' => $client->id,
            'max_generated_phase' => 1,
        ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Single phase task',
                'status' => ProjectTaskStatus::ToDo->value,
                'project_requirement_id' => $requirement->id,
                'estimated_minutes' => 30,
            ])
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $this->assertDatabaseHas('project_tasks', [
            'title' => 'Single phase task',
            'project_requirement_id' => $requirement->id,
            'phase' => 1,
        ]);
    }

    public function test_linked_task_requires_phase_when_max_greater_than_one(): void
    {
        extract($this->projectWithTeamHead());
        $requirement = ProjectRequirement::factory()->create([
            'project_id' => $project->id,
            'created_by_user_id' => $client->id,
            'max_generated_phase' => 3,
        ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Missing phase',
                'status' => ProjectTaskStatus::ToDo->value,
                'project_requirement_id' => $requirement->id,
                'estimated_minutes' => 30,
            ])
            ->assertSessionHasErrors('phase');
    }

    public function test_linked_task_rejects_invalid_phase(): void
    {
        extract($this->projectWithTeamHead());
        $requirement = ProjectRequirement::factory()->create([
            'project_id' => $project->id,
            'created_by_user_id' => $client->id,
            'max_generated_phase' => 2,
        ]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Bad phase',
                'status' => ProjectTaskStatus::ToDo->value,
                'project_requirement_id' => $requirement->id,
                'phase' => 4,
                'estimated_minutes' => 30,
            ])
            ->assertSessionHasErrors('phase');
    }

    public function test_unlinked_task_must_not_have_phase(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Unlinked with phase',
                'status' => ProjectTaskStatus::ToDo->value,
                'phase' => 1,
            ])
            ->assertSessionHasErrors('phase');
    }

    public function test_tasks_index_includes_requirement_max_phases(): void
    {
        extract($this->projectWithTeamHead());
        $requirement = ProjectRequirement::factory()->create([
            'project_id' => $project->id,
            'created_by_user_id' => $client->id,
            'max_generated_phase' => 4,
        ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('requirements.0.max_generated_phase', 4)
                ->where('requirements.0.value', $requirement->id));
    }

    public function test_tasks_index_can_filter_by_phase(): void
    {
        extract($this->projectWithTeamHead());
        $requirement = ProjectRequirement::factory()->create([
            'project_id' => $project->id,
            'created_by_user_id' => $client->id,
            'max_generated_phase' => 3,
        ]);

        $phaseOneTask = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'project_requirement_id' => $requirement->id,
                'phase' => 1,
                'title' => 'Phase one task',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'project_requirement_id' => $requirement->id,
                'phase' => 2,
                'title' => 'Phase two task',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'phase' => 1,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.phase', '1')
                ->where('show_phase_filter', true)
                ->has('phase_filter_options', 3)
                ->has('tasks', 1)
                ->where('tasks.0.id', $phaseOneTask->id)
                ->where('tasks.0.phase', 1));
    }

    public function test_team_head_can_store_task_with_multiple_tags(): void
    {
        extract($this->projectWithTeamHead());
        $urgent = TaskTag::factory()->create(['name' => 'Urgent', 'color' => TaskTagColor::Red]);
        $backend = TaskTag::factory()->create(['name' => 'Backend', 'color' => TaskTagColor::Blue]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Tagged task',
                'description' => null,
                'status' => ProjectTaskStatus::ToDo->value,
                'task_tag_ids' => ['', (string) $urgent->id, (string) $backend->id],
                'assignee_user_id' => null,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.projects.tasks.index', $project));

        $task = ProjectTask::query()->where('title', 'Tagged task')->firstOrFail();

        $this->assertEqualsCanonicalizing(
            [$urgent->id, $backend->id],
            $task->tags()->pluck('task_tags.id')->all(),
        );
    }

    public function test_store_without_tags_creates_untagged_task(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Plain task',
                'status' => ProjectTaskStatus::ToDo->value,
                'task_tag_ids' => [''],
            ])
            ->assertSessionHasNoErrors();

        $task = ProjectTask::query()->where('title', 'Plain task')->firstOrFail();

        $this->assertSame(0, $task->tags()->count());
    }

    public function test_store_rejects_unknown_tag(): void
    {
        extract($this->projectWithTeamHead());

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->post(route('admin.projects.tasks.store', $project), [
                'title' => 'Bad tag',
                'description' => null,
                'status' => ProjectTaskStatus::ToDo->value,
                'task_tag_ids' => [999_999],
                'assignee_user_id' => null,
                'project_requirement_id' => null,
                'parent_project_task_id' => null,
                'estimated_minutes' => null,
            ])
            ->assertSessionHasErrors('task_tag_ids.0');

        $this->assertDatabaseMissing('project_tasks', ['title' => 'Bad tag']);
    }

    public function test_team_head_can_replace_and_clear_task_tags(): void
    {
        extract($this->projectWithTeamHead());
        $urgent = TaskTag::factory()->create();
        $backend = TaskTag::factory()->create();
        $frontend = TaskTag::factory()->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);
        $task->tags()->attach([$urgent->id, $backend->id]);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'task_tag_ids' => ['', (string) $backend->id, (string) $frontend->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            [$backend->id, $frontend->id],
            $task->tags()->pluck('task_tags.id')->all(),
        );

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'task_tag_ids' => [''],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $task->tags()->count());
    }

    public function test_update_without_tag_field_keeps_existing_tags(): void
    {
        extract($this->projectWithTeamHead());
        $urgent = TaskTag::factory()->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'status' => ProjectTaskStatus::ToDo,
            ]);
        $task->tags()->attach($urgent);

        $this->actingAs($head)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'status' => ProjectTaskStatus::InProgress->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([$urgent->id], $task->tags()->pluck('task_tags.id')->all());
    }

    public function test_edit_page_includes_selected_tags(): void
    {
        extract($this->projectWithTeamHead());
        $urgent = TaskTag::factory()->create(['name' => 'Urgent', 'sort_order' => 1]);
        $backend = TaskTag::factory()->create(['name' => 'Backend', 'sort_order' => 2]);

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create(['created_by_user_id' => $head->id]);
        $task->tags()->attach([$backend->id, $urgent->id]);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.edit', [$project, $task]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/projects/tasks/Edit')
                ->where('task.task_tag_ids', [(string) $urgent->id, (string) $backend->id])
                ->where('task.tags.0.name', 'Urgent')
                ->where('task.tags.1.name', 'Backend')
                ->has('tag_options', 2));
    }

    public function test_staff_assignee_cannot_change_tags(): void
    {
        extract($this->projectWithTeamHead());
        $staff = User::factory()->withPrimaryTeam($team)->create();
        $tag = TaskTag::factory()->create();

        $task = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'assignee_user_id' => $staff->id,
                'status' => ProjectTaskStatus::ToDo,
                'title' => 'Original',
            ]);

        $this->actingAs($staff)
            ->from(route('admin.projects.tasks.index', $project))
            ->patch(route('admin.projects.tasks.update', [$project, $task]), [
                'status' => ProjectTaskStatus::InProgress->value,
                'task_tag_ids' => [$tag->id],
            ])
            ->assertSessionHasErrors('task_tag_ids');

        $this->assertSame(0, $task->tags()->count());
    }

    public function test_project_tasks_index_filters_by_any_selected_tag_and_keeps_ancestors(): void
    {
        extract($this->projectWithTeamHead());
        $high = TaskTag::factory()->create(['name' => 'High', 'color' => TaskTagColor::Red, 'sort_order' => 1]);
        $backend = TaskTag::factory()->create(['name' => 'Backend', 'color' => TaskTagColor::Blue, 'sort_order' => 2]);
        $design = TaskTag::factory()->create(['name' => 'Design']);

        $parent = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'Parent umbrella',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        $child = ProjectTask::factory()
            ->forProject($project)
            ->childOf($parent)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'Child urgent',
                'status' => ProjectTaskStatus::ToDo,
            ]);
        $child->tags()->attach([$high->id, $backend->id]);

        $designOnly = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'Design only',
                'status' => ProjectTaskStatus::ToDo,
            ]);
        $designOnly->tags()->attach($design);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'tags' => [$backend->id, 'unknown'],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 2)
                ->where('tasks.0.id', $parent->id)
                ->where('tasks.0.tags', [])
                ->where('tasks.1.id', $child->id)
                ->has('tasks.1.tags', 2)
                ->where('tasks.1.tags.0.name', 'High')
                ->where('tasks.1.tags.0.color', TaskTagColor::Red->value)
                ->where('tasks.1.tags.1.name', 'Backend')
                ->where('filters.tags', [(string) $backend->id]));
    }

    public function test_project_tasks_index_can_filter_tasks_with_no_tags(): void
    {
        extract($this->projectWithTeamHead());
        $high = TaskTag::factory()->create();

        $plain = ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'No badge',
                'status' => ProjectTaskStatus::ToDo,
            ]);

        ProjectTask::factory()
            ->forProject($project)
            ->create([
                'created_by_user_id' => $head->id,
                'title' => 'Has badge',
                'status' => ProjectTaskStatus::ToDo,
            ])
            ->tags()
            ->attach($high);

        $this->actingAs($head)
            ->get(route('admin.projects.tasks.index', [
                'project' => $project,
                'tags' => ['none'],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.id', $plain->id)
                ->where('tasks.0.tags', []));
    }
}
