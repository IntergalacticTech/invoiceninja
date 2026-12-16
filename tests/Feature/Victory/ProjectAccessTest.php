<?php

namespace Tests\Feature\Victory;

use App\DataMapper\CompanySettings;
use App\Factory\CompanyUserFactory;
use App\Models\CompanyToken;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

class ProjectAccessTest extends TestCase
{
    use MockAccountData, DatabaseTransactions;

    private User $member;
    private string $memberToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeTestData();
        config(['ninja.victory_project_access_enabled' => true]);
        $this->member = User::factory()->create(['account_id' => $this->account->id,
            'email' => 'access-' . Str::uuid() . '@victorycto.com',
            'confirmation_code' => $this->createDbHash(config('database.default'))]);
        $cu = CompanyUserFactory::create($this->member->id, $this->company->id, $this->account->id);
        $cu->is_owner = false;
        $cu->is_admin = false;
        $cu->is_locked = false;
        $cu->permissions = 'view_project,view_task,edit_task,create_task,view_client';
        $cu->notifications = CompanySettings::notificationDefaults();
        $cu->save();
        $token = new CompanyToken();
        $token->forceFill(['user_id' => $this->member->id, 'company_id' => $this->company->id,
            'account_id' => $this->account->id, 'name' => 'restricted test', 'token' => Str::random(64), 'is_system' => true])->save();
        $this->memberToken = $token->token;
    }

    private function grant(string $role = 'contributor'): void
    {
        $this->withHeaders(['X-API-TOKEN' => $this->token])
            ->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id,
                ['projects' => [['project_id' => $this->project->hashed_id, 'role' => $role]]])
            ->assertOk();
    }

    public function test_project_index_access_returns_only_current_authority_and_revokes_on_next_read(): void
    {
        $this->project->custom_value4 = 'julia-workspace-pilot';
        $this->project->save();
        $this->grant('viewer');
        CompanyToken::where('token', $this->token)->update(['name' => 'julia-workspace']);
        $other = Task::factory()->create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'description' => 'Private task content for authority endpoint test',
            'time_log' => '[[1600000000,1600000020,"Private time note",true]]',
        ]);
        $mine = Task::factory()->create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'assigned_user_id' => $this->member->id,
        ]);
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id . '/index-access';
        $this->withHeaders(['X-API-TOKEN' => $this->token, 'X-Victory-Actor' => $this->member->email])
            ->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.enforced', true)
            ->assertJsonPath('data.company_id', $this->company->hashed_id)
            ->assertJsonPath('data.user_id', $this->member->hashed_id)
            ->assertJsonPath('data.is_admin', false)
            ->assertJsonPath('data.project.role', 'viewer')
            ->assertJsonPath('data.project.archived', false)
            ->assertJsonPath('data.tasks.0.owner_id', $this->user->hashed_id)
            ->assertJsonPath('data.tasks.0.time_visible', false)
            ->assertJsonPath('data.tasks.1.id', $mine->hashed_id)
            ->assertJsonPath('data.tasks.1.owner_id', $this->member->hashed_id)
            ->assertJsonPath('data.tasks.1.time_visible', true)
            ->assertJsonPath('data.tasks.1.archived', false)
            ->assertDontSee('Private task content')
            ->assertDontSee('Private time note')
            ->assertJsonMissingPath('data.tasks.0.time_log');

        $mine->assigned_user_id = null;
        $mine->save();
        $this->getJson($path)->assertOk()->assertJsonPath('data.tasks.1.time_visible', false);
        $other->delete();
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.tasks.0.id', $mine->hashed_id);

        $this->withHeader('X-Victory-Actor', $this->user->email)->getJson($path)->assertOk()
            ->assertJsonPath('data.project.role', 'admin')
            ->assertJsonPath('data.tasks.0.time_visible', true);
        $this->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id, ['projects' => []])
            ->assertOk();
        $this->withHeader('X-Victory-Actor', $this->member->email)->getJson($path)->assertNotFound();
    }

    public function test_project_index_access_requires_pilot_marker_and_native_task_view(): void
    {
        $this->grant('viewer');
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id . '/index-access';
        $this->withHeader('X-API-TOKEN', $this->memberToken)->getJson($path)->assertNotFound();

        $this->project->custom_value4 = 'julia-workspace-pilot';
        $this->project->save();
        $this->member->company_users()->where('company_id', $this->company->id)
            ->update(['permissions' => 'view_project']);
        Task::factory()->create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'user_id' => $this->user->id,
        ]);
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.tasks');

        config(['ninja.victory_project_access_enabled' => false]);
        $this->getJson($path)->assertServiceUnavailable();
    }

    /** Preserve the ingress token's cached role while changing current SQL state. */
    private function changeActorAfterReceiptStarts(array $changes, bool $deleteUser = false, bool $viewer = false): void
    {
        $changed = false;
        DB::connection()->beforeExecuting(function ($query) use (&$changed, $changes, $deleteUser, $viewer) {
            if ($changed || !str_starts_with(strtolower(ltrim($query)), 'insert')
                || !str_contains($query, 'victory_workspace_commands')) return;
            $changed = true;
            if ($changes) DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->user->id)->update($changes);
            if ($deleteUser) DB::table('users')->where('id', $this->user->id)->update(['is_deleted' => true]);
            if ($viewer) DB::table('victory_project_access')->insert(['company_id' => $this->company->id,
                'user_id' => $this->user->id, 'project_id' => $this->project->id, 'role' => 'viewer',
                'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function test_project_create_rechecks_actor_demotion_after_the_outer_policy_check(): void
    {
        $before = Project::where('company_id', $this->company->id)->count();
        $request = (string) Str::uuid();
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false]);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/projects',
            ['request_id' => $request, 'client_id' => $this->client->hashed_id, 'name' => 'Must not be created'])->assertForbidden();
        $this->assertSame($before, Project::where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('victory_workspace_commands')->where('request_id', $request)->count());
    }

    public function test_project_update_and_archive_recheck_current_admin_inside_receipt_work(): void
    {
        $before = $this->project->fresh();
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id;
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false]);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson($path,
            ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $before->updated_at, 'name' => 'Must not change'])->assertForbidden();
        $this->assertSame($before->name, $this->project->fresh()->name);
        // The failed receipt's transaction rolls the test-only demotion back.
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false]);
        $this->postJson($path . '/archive', ['request_id' => (string) Str::uuid(),
            'expected_updated_at' => (int) $before->updated_at, 'action' => 'archive'])->assertForbidden();
        $this->assertFalse($this->project->fresh()->trashed());
        $this->assertEquals($before->task_rate, $this->project->fresh()->task_rate);
    }

    public function test_grant_replacement_rechecks_current_actor_before_changing_another_member(): void
    {
        $request = (string) Str::uuid();
        $before = DB::table('victory_access_audit')->where('company_id', $this->company->id)->count();
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false]);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id . '/grants',
            ['request_id' => $request, 'expected_projects' => [], 'projects' => [
                ['project_id' => $this->project->hashed_id, 'role' => 'manager'],
            ]])->assertForbidden();
        $this->assertSame(0, DB::table('victory_project_access')->where('company_id', $this->company->id)->where('user_id', $this->member->id)->count());
        $this->assertSame($before, DB::table('victory_access_audit')->where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('victory_workspace_commands')->where('request_id', $request)->count());
    }

    public function test_timer_creation_rechecks_native_task_create_permission_after_waiting(): void
    {
        $before = Task::where('company_id', $this->company->id)->count();
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false, 'permissions' => '']);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/workspace/timer-create',
            ['request_id' => (string) Str::uuid(), 'project_id' => $this->project->hashed_id,
                'description' => 'Must not start'])->assertForbidden();
        $this->assertSame($before, Task::where('company_id', $this->company->id)->count());
    }

    public function test_demoted_timer_creator_needs_current_project_contribution_not_only_native_create(): void
    {
        $before = Task::where('company_id', $this->company->id)->count();
        $this->changeActorAfterReceiptStarts(['is_admin' => false, 'is_owner' => false, 'permissions' => 'create_task'], viewer: true);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/workspace/timer-create',
            ['request_id' => (string) Str::uuid(), 'project_id' => $this->project->hashed_id,
                'description' => 'Viewer must not start'])->assertForbidden();
        $this->assertSame($before, Task::where('company_id', $this->company->id)->count());
    }

    public function test_project_command_rechecks_locked_membership_and_deleted_actor(): void
    {
        $body = ['request_id' => (string) Str::uuid(), 'client_id' => $this->client->hashed_id, 'name' => 'Must not create'];
        $this->changeActorAfterReceiptStarts(['is_locked' => true]);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/projects', $body)->assertForbidden();
        $this->changeActorAfterReceiptStarts([], deleteUser: true);
        $this->postJson('/api/v1/victory/projects', [...$body, 'request_id' => (string) Str::uuid()])->assertForbidden();
    }

    private function cacheActorThenDemote(): void
    {
        $token = CompanyToken::with(['cu', 'user'])->where('token', $this->token)->firstOrFail();
        $actor = $token->user;
        $actor->setCompany($this->company);
        auth()->setUser($actor);
        app(\App\Utils\TruthSource::class)->setUser($actor)->setCompany($this->company)
            ->setCompanyUser($token->cu)->setCompanyToken($token);
        $this->assertTrue($actor->isSuperUser());
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $actor->id)
            ->update(['is_admin' => false, 'is_owner' => false, 'permissions' => '']);
        // This is exactly the stale request-local relation seen after a wait.
        $this->assertTrue($actor->isSuperUser());
    }

    public function test_cached_project_receipt_is_not_a_permission_grant_after_demotion(): void
    {
        $body = ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->updated_at,
            'name' => 'Applied before demotion'];
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/projects/' . $this->project->hashed_id, $body)->assertOk();
        $this->cacheActorThenDemote();
        try {
            app(\App\Http\Controllers\Victory\WorkspaceProjectController::class)->update(
                \Illuminate\Http\Request::create('/api/v1/victory/projects/' . $this->project->hashed_id, 'PUT', $body), $this->project->hashed_id);
            $this->fail('A cached receipt cannot authorize a demoted administrator.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $denied) {
            $this->assertSame(403, $denied->getStatusCode());
        }
        $this->assertSame('Applied before demotion', $this->project->fresh()->name);
        $this->assertSame(1, DB::table('victory_workspace_commands')->where('request_id', $body['request_id'])->count());
    }

    public function test_cached_timer_receipt_rechecks_current_native_task_permission(): void
    {
        $body = ['request_id' => (string) Str::uuid(), 'project_id' => $this->project->hashed_id, 'description' => 'Applied owned timer'];
        $id = $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/workspace/timer-create', $body)->assertCreated()->json('data.id');
        $task = Task::findOrFail($this->decodePrimaryKey($id));
        $before = $task->time_log;
        $this->cacheActorThenDemote();
        try {
            app(\App\Http\Controllers\Victory\WorkspaceTimerController::class)->createAndStart(
                \Illuminate\Http\Request::create('/api/v1/victory/workspace/timer-create', 'POST', $body));
            $this->fail('A cached timer receipt cannot authorize revoked native create permission.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $denied) {
            $this->assertSame(403, $denied->getStatusCode());
        }
        $this->assertSame($before, $task->fresh()->time_log);
        $this->assertSame(1, DB::table('victory_workspace_commands')->where('request_id', $body['request_id'])->count());
    }

    public function test_native_project_creation_is_idempotent_and_keeps_financial_defaults(): void
    {
        $body = ['request_id' => (string) Str::uuid(), 'client_id' => $this->client->hashed_id,
            'name' => 'QA receipt-protected project', 'budgeted_hours' => 12.5, 'private_notes' => '# Scope'];
        $before = Project::where('company_id', $this->company->id)->count();
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        $id = $this->postJson('/api/v1/victory/projects', $body)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/victory/projects', $body)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame($before + 1, Project::where('company_id', $this->company->id)->count());
        $project = Project::findOrFail($this->decodePrimaryKey($id));
        $this->assertSame($this->client->id, $project->client_id);
        $this->assertSame($this->user->id, $project->user_id);
        $this->assertEquals(0, $project->task_rate);
        $this->assertEquals(12.5, $project->budgeted_hours);
        $this->postJson('/api/v1/victory/projects', [...$body, 'name' => 'Changed request'])->assertConflict();
        $this->postJson('/api/v1/victory/projects', [...$body, 'request_id' => (string) Str::uuid(), 'task_rate' => 123])->assertUnprocessable();
    }

    public function test_native_company_role_changes_are_current_state_checked_and_preserve_grants(): void
    {
        $this->grant('viewer');
        $path = '/api/v1/victory/access/users/' . $this->member->hashed_id . '/role';
        $body = ['request_id' => (string) Str::uuid(), 'expected_role' => 'member', 'role' => 'admin'];
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson($path, $body)->assertOk()->assertJsonPath('data.role', 'admin');
        $this->putJson($path, $body)->assertOk();
        $this->assertTrue((bool) \App\Models\CompanyUser::where('user_id', $this->member->id)->where('company_id', $this->company->id)->value('is_admin'));
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/victory/access/users')->assertOk();
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        $this->putJson($path, ['request_id' => (string) Str::uuid(), 'expected_role' => 'member', 'role' => 'member'])->assertConflict();
        $this->putJson($path, ['request_id' => (string) Str::uuid(), 'expected_role' => 'admin', 'role' => 'member'])->assertOk();
        $this->assertSame('viewer', DB::table('victory_project_access')->where('user_id', $this->member->id)->where('project_id', $this->project->id)->value('role'));
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/victory/access/users')->assertForbidden();
    }

    public function test_company_role_endpoint_cannot_change_self_owner_or_cross_company_user(): void
    {
        $body = ['request_id' => (string) Str::uuid(), 'expected_role' => 'admin', 'role' => 'member'];
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/access/users/' . $this->user->hashed_id . '/role', $body)->assertConflict();
        $this->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id . '/role', [...$body, 'is_owner' => true])->assertUnprocessable();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/victory/access/users/' . $this->user->hashed_id . '/role', $body)->assertForbidden();
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/access/users/' . $this->encodePrimaryKey(999999999) . '/role', $body)->assertNotFound();
        // Give a second administrator authority to prove the owner protection,
        // independently of the self-change guard.
        \App\Models\CompanyUser::where('company_id', $this->company->id)->where('user_id', $this->member->id)->update(['is_admin' => true]);
        \App\Models\CompanyUser::where('company_id', $this->company->id)->where('user_id', $this->user->id)->update(['is_owner' => true]);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/victory/access/users/' . $this->user->hashed_id . '/role', $body)->assertConflict();
    }

    public function test_new_timer_task_starts_atomically_and_replay_never_duplicates_time(): void
    {
        $this->grant();
        $body = ['request_id' => (string) Str::uuid(), 'project_id' => $this->project->hashed_id, 'description' => 'New timer work'];
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken]);
        $id = $this->postJson('/api/v1/victory/workspace/timer-create', $body)->assertCreated()->json('data.id');
        $task = Task::findOrFail($this->decodePrimaryKey($id));
        $before = $task->time_log;
        $this->assertTrue((bool) $task->is_running);
        $this->assertSame($this->member->id, $task->assigned_user_id);
        $this->postJson('/api/v1/victory/workspace/timer-create', $body)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame($before, $task->fresh()->time_log);
        $count = Task::where('company_id', $this->company->id)->count();
        $this->postJson('/api/v1/victory/workspace/timer-create', [...$body, 'request_id' => (string) Str::uuid(), 'description' => 'Competing timer'])->assertConflict();
        $this->assertSame($count, Task::where('company_id', $this->company->id)->count());
        $this->assertSame($before, $task->fresh()->time_log);
    }

    public function test_create_and_start_timer_preserves_viewer_and_project_boundaries(): void
    {
        $this->grant('viewer');
        $body = ['request_id' => (string) Str::uuid(), 'project_id' => $this->project->hashed_id, 'description' => 'Denied timer'];
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/victory/workspace/timer-create', $body)->assertForbidden();
        $this->grant('contributor');
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/victory/workspace/timer-create', [...$body, 'assigned_user_id' => $this->user->hashed_id])->assertForbidden();
        $other = Project::factory()->create(['company_id' => $this->company->id, 'client_id' => $this->client->id, 'user_id' => $this->user->id]);
        $this->postJson('/api/v1/victory/workspace/timer-create', [...$body, 'project_id' => $other->hashed_id])->assertForbidden();
    }

    public function test_new_project_operations_keep_source_administrator_and_company_boundaries(): void
    {
        $this->grant('manager');
        $body = ['request_id' => (string) Str::uuid(), 'client_id' => $this->client->hashed_id, 'name' => 'Denied'];
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/victory/projects', $body)->assertForbidden();
        $this->putJson('/api/v1/victory/projects/' . $this->project->hashed_id, ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->updated_at, 'name' => 'Denied'])->assertForbidden();
        $this->postJson('/api/v1/victory/projects/' . $this->project->hashed_id . '/archive', ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->updated_at, 'action' => 'archive'])->assertForbidden();
        $missing = $this->encodePrimaryKey(999999999);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/victory/projects', [...$body, 'client_id' => $missing])->assertNotFound();
        $this->postJson('/api/v1/victory/projects', [...$body, 'assigned_user_id' => $missing])->assertUnprocessable();
        $this->assertNotSame('Denied', $this->project->fresh()->name);
    }

    public function test_project_update_conflict_and_recoverable_archive_preserve_time_and_money(): void
    {
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id;
        $money = $this->project->fresh()->task_rate;
        $this->putJson($path, ['request_id' => (string) Str::uuid(), 'expected_updated_at' => 0, 'name' => 'Stale'])->assertConflict();
        $update = ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->fresh()->updated_at, 'name' => 'Current name'];
        $this->putJson($path, $update)->assertOk();
        $this->putJson($path, $update)->assertOk();
        $archive = ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->fresh()->updated_at, 'action' => 'archive'];
        $this->postJson($path . '/archive', $archive)->assertOk()->assertJsonPath('data.archived', true);
        $this->postJson($path . '/archive', $archive)->assertOk();
        $restore = ['request_id' => (string) Str::uuid(), 'expected_updated_at' => (int) $this->project->fresh()->updated_at, 'action' => 'restore'];
        $this->postJson($path . '/archive', $restore)->assertOk()->assertJsonPath('data.archived', false);
        $this->assertSame('Current name', $this->project->fresh()->name);
        $this->assertEquals($money, $this->project->fresh()->task_rate);
        $this->assertFalse((bool) $this->project->fresh()->is_deleted);
    }

    public function test_source_grants_compare_current_state_and_replay_one_audited_replacement(): void
    {
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        $path = '/api/v1/victory/access/users/' . $this->member->hashed_id . '/grants';
        $body = ['request_id' => (string) Str::uuid(), 'expected_projects' => [],
            'projects' => [['project_id' => $this->project->hashed_id, 'role' => 'viewer']]];
        $before = DB::table('victory_access_audit')->where('company_id', $this->company->id)->count();
        $this->putJson($path, $body)->assertOk()->assertJsonPath('data.applied', true);
        $this->putJson($path, $body)->assertOk();
        $this->assertSame($before + 1, DB::table('victory_access_audit')->where('company_id', $this->company->id)->count());
        $this->putJson($path, [...$body, 'request_id' => (string) Str::uuid(), 'projects' => []])->assertConflict();
        $this->assertSame('viewer', DB::table('victory_project_access')->where('user_id', $this->member->id)->where('project_id', $this->project->id)->value('role'));
        $this->putJson($path, ['request_id' => (string) Str::uuid(), 'expected_projects' => $body['projects'], 'projects' => []])->assertOk();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/projects/' . $this->project->hashed_id)->assertNotFound();
    }

    public function test_source_grant_replacement_cannot_change_native_administrator_or_financial_authority(): void
    {
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        $body = ['request_id' => (string) Str::uuid(), 'expected_projects' => [], 'projects' => []];
        $this->putJson('/api/v1/victory/access/users/' . $this->user->hashed_id . '/grants', $body)->assertConflict();
        $this->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id . '/grants', [...$body, 'is_admin' => true])->assertUnprocessable();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/victory/access/users/' . $this->user->hashed_id . '/grants', $body)->assertForbidden();
    }

    public function test_no_grants_means_no_projects_even_with_native_view_all_permission(): void
    {
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/projects')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/projects/' . $this->project->hashed_id)->assertNotFound();
    }

    public function test_grant_and_revocation_take_effect_on_the_next_request(): void
    {
        $other = Project::factory()->create(['company_id' => $this->company->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id]);
        $this->grant();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/projects')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->project->hashed_id);
        $this->getJson('/api/v1/projects/' . $other->hashed_id)->assertNotFound();
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id,
            ['projects' => []])->assertOk();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/projects/' . $this->project->hashed_id)->assertNotFound();
    }

    public function test_viewer_cannot_move_tasks_through_the_bulk_sort_route(): void
    {
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id]);
        $this->grant('viewer');
        $before = $task->fresh()->status_id;
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/tasks/sort',
            ['status_ids' => [], 'task_ids' => [$this->encodePrimaryKey(1) => [$task->hashed_id]]])->assertForbidden();
        $this->assertEquals($before, $task->fresh()->status_id);
    }

    public function test_members_cannot_grant_access_or_request_financial_relations(): void
    {
        $this->grant();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/victory/access/users')->assertForbidden();
        $this->getJson('/api/v1/tasks?include=invoices')->assertForbidden();
        $this->getJson('/api/v1/invoices')->assertForbidden();
    }

    public function test_only_a_designated_admin_token_can_delegate_an_existing_active_user(): void
    {
        $this->grant();
        $this->withHeaders(['X-API-TOKEN' => $this->token, 'X-Victory-Actor' => $this->member->email])
            ->getJson('/api/v1/projects')->assertForbidden();
        DB::table('company_tokens')->where('token', $this->token)->update(['name' => 'julia-workspace']);
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeaders(['X-Victory-Actor' => 'absent@example.com'])->getJson('/api/v1/projects')->assertForbidden();
    }

    public function test_restricted_user_cannot_update_a_task_in_another_project(): void
    {
        $this->grant();
        $other = Project::factory()->create(['company_id' => $this->company->id, 'client_id' => $this->client->id, 'user_id' => $this->user->id]);
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $other->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id]);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['description' => 'forbidden'])->assertNotFound();
    }

    public function test_atomic_status_change_preserves_time_and_financial_fields(): void
    {
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'time_log' => '[[100,200,"kept",true]]', 'rate' => 150]);
        $this->grant();
        $before = $task->fresh()->getAttributes();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/victory/tasks/' . $task->hashed_id . '/workspace',
            ['action' => 'update', 'description' => 'Updated title'])->assertOk();
        $after = $task->fresh()->getAttributes();
        $this->assertSame('Updated title', $after['description']);
        foreach (['time_log', 'rate', 'invoice_id', 'duration', 'assigned_user_id'] as $field) {
            $this->assertEquals($before[$field] ?? null, $after[$field] ?? null, $field);
        }
    }

    public function test_shared_workspace_contract_is_scoped_and_contains_no_money(): void
    {
        $this->grant();
        Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'description' => 'Own task', 'time_log' => '[[100,200,"kept",true]]', 'rate' => 987654]);
        $result = $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/victory/workspace')
            ->assertOk()->assertJsonCount(1, 'data.projects')->assertJsonCount(1, 'data.tasks')->json('data');
        $this->assertSame(100, $result['tasks'][0]['seconds']);
        $this->assertArrayNotHasKey('time_log', $result['tasks'][0]);
        $this->assertStringNotContainsString('987654', json_encode($result));
    }

    public function test_timer_is_owned_idempotent_and_rejects_a_competing_task(): void
    {
        $this->grant();
        $tasks = [];
        for ($i = 0; $i < 2; $i++) {
            $tasks[] = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
                'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
                'time_log' => '[]', 'invoice_id' => null]);
        }
        $path = '/api/v1/victory/tasks/' . $tasks[0]->hashed_id . '/workspace';
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson($path, ['action' => 'start'])->assertOk();
        $this->postJson($path, ['action' => 'start'])->assertOk();
        $this->assertCount(1, json_decode($tasks[0]->fresh()->time_log, true));
        $this->postJson('/api/v1/victory/tasks/' . $tasks[1]->hashed_id . '/workspace', ['action' => 'start'])->assertConflict();
        $this->postJson($path, ['action' => 'stop', 'note' => 'Test work'])->assertOk();
        $this->postJson($path, ['action' => 'stop', 'note' => 'Test work'])->assertOk();
        $logs = json_decode($tasks[0]->fresh()->time_log, true);
        $this->assertCount(1, $logs);
        $this->assertGreaterThan(0, $logs[0][1]);
        $this->assertSame('Test work', $logs[0][2]);
    }

    public function test_direct_reads_and_edit_receipts_hide_another_persons_time(): void
    {
        $this->grant();
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id, 'assigned_user_id' => $this->user->id,
            'description' => 'Team work', 'time_log' => '[[100,800,"private work interval",true]]', 'duration' => 700]);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/tasks/' . $task->hashed_id)
            ->assertOk()->assertJsonPath('data.time_log', '[]')->assertJsonPath('data.duration', 0);
        $this->postJson('/api/v1/victory/tasks/' . $task->hashed_id . '/workspace',
            ['action' => 'update', 'description' => 'Reviewed team work'])->assertOk()->assertJsonPath('data.time_log', '[]');
        $this->assertSame('[[100,800,"private work interval",true]]', $task->fresh()->time_log);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->getJson('/api/v1/tasks/' . $task->hashed_id)
            ->assertOk()->assertJsonPath('data.time_log', '[[100,800,"private work interval",true]]');
    }

    public function test_legacy_full_replacement_cannot_implicitly_edit_another_persons_time(): void
    {
        $this->grant();
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id, 'assigned_user_id' => $this->user->id,
            'time_log' => '[[100,200,"kept",true]]']);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['description' => 'Shared work'])->assertForbidden();
        $this->assertSame('[[100,200,"kept",true]]', $task->fresh()->time_log);
    }

    public function test_legacy_creation_cannot_attribute_time_to_another_person(): void
    {
        $this->grant();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/tasks',
            ['project_id' => $this->project->hashed_id, 'client_id' => $this->client->hashed_id,
             'description' => 'Cannot create another person time', 'assigned_user_id' => $this->user->hashed_id,
             'time_log' => '[[100,200,"forged",true]]'])->assertForbidden();
        $this->assertSame(0, Task::where('description', 'Cannot create another person time')->count());
    }

    public function test_legacy_reassignment_cannot_change_time_ownership(): void
    {
        $this->grant();
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'time_log' => '[[100,200,"kept",true]]']);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['assigned_user_id' => $this->user->hashed_id, 'time_log' => '[[100,200,"kept",true]]'])->assertForbidden();
        $this->assertSame($this->member->id, $task->fresh()->assigned_user_id);
        $this->assertSame('[[100,200,"kept",true]]', $task->fresh()->time_log);
    }

    public function test_legacy_delivery_writes_cannot_change_financial_fields_or_project_binding(): void
    {
        $this->grant();
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'time_log' => '[[100,200,"kept",true]]', 'rate' => 150]);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['rate' => 999, 'time_log' => $task->time_log])->assertForbidden();
        $this->assertEquals(150, $task->fresh()->rate);
        $this->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['company_id' => $this->company->id, 'time_log' => $task->time_log])->assertForbidden();
        $this->assertSame('[[100,200,"kept",true]]', $task->fresh()->time_log);
        $other = Project::factory()->create(['company_id' => $this->company->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id]);
        $this->withHeaders(['X-API-TOKEN' => $this->token])->putJson('/api/v1/victory/access/users/' . $this->member->hashed_id,
            ['projects' => [['project_id' => $this->project->hashed_id, 'role' => 'contributor'],
                            ['project_id' => $other->hashed_id, 'role' => 'contributor']]])->assertOk();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id,
            ['project_id' => $other->hashed_id, 'time_log' => $task->time_log])->assertForbidden();
        $this->assertSame($this->project->id, $task->fresh()->project_id);
    }

    public function test_standalone_legacy_owned_timer_still_works_under_project_policy(): void
    {
        $this->grant();
        $created = $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/tasks',
            ['project_id' => $this->project->hashed_id, 'client_id' => $this->client->hashed_id,
             'description' => 'Own legacy tracker', 'assigned_user_id' => $this->member->hashed_id,
             'meta' => ['avaza' => ['title' => 'Own legacy tracker']]])->assertOk()->json('data.id');
        $this->putJson('/api/v1/tasks/' . $created . '?start=true', [])->assertOk();
        $task = Task::find($this->decodePrimaryKey($created));
        $this->assertSame(0, json_decode($task->time_log, true)[0][1]);
        $this->putJson('/api/v1/tasks/' . $created . '?stop=true', [])->assertOk();
        $this->assertGreaterThan(0, json_decode($task->fresh()->time_log, true)[0][1]);
    }

    public function test_client_settings_do_not_reveal_rate_overrides_to_project_members(): void
    {
        $this->grant('viewer');
        config(['ninja.hide_financials_from_non_admins' => true]);
        $this->client->settings = (object) ['default_task_rate' => 987654];
        $this->client->save();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/clients')
            ->assertOk()->assertDontSee('987654');
        $this->withHeaders(['X-API-TOKEN' => $this->token])->getJson('/api/v1/clients')
            ->assertOk()->assertSee('987654');
    }

    public function test_legacy_and_workspace_timers_share_one_person_lock_for_members_and_admins(): void
    {
        $this->grant();
        foreach ([[$this->member, $this->memberToken], [$this->user, $this->token]] as [$owner, $token]) {
            $tasks = [];
            for ($i = 0; $i < 2; $i++) {
                $tasks[] = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
                    'client_id' => $this->client->id, 'user_id' => $owner->id, 'assigned_user_id' => $owner->id,
                    'time_log' => '[]', 'invoice_id' => null]);
            }
            $this->withHeaders(['X-API-TOKEN' => $token])->postJson('/api/v1/victory/tasks/' . $tasks[0]->hashed_id . '/workspace', ['action' => 'start'])->assertOk();
            $this->putJson('/api/v1/tasks/' . $tasks[1]->hashed_id . '?start=true', [])->assertConflict();
            $this->assertSame('[]', $tasks[1]->fresh()->time_log);
            $this->postJson('/api/v1/victory/tasks/' . $tasks[0]->hashed_id . '/workspace', ['action' => 'stop'])->assertOk();
            $this->putJson('/api/v1/tasks/' . $tasks[1]->hashed_id . '?start=true', [])->assertOk();
            $this->postJson('/api/v1/victory/tasks/' . $tasks[0]->hashed_id . '/workspace', ['action' => 'start'])->assertConflict();
            $this->putJson('/api/v1/tasks/' . $tasks[1]->hashed_id . '?stop=true', [])->assertOk();
        }
    }

    public function test_legacy_time_log_writes_and_creation_cannot_create_a_competing_timer(): void
    {
        $this->grant();
        $tasks = [];
        for ($i = 0; $i < 2; $i++) {
            $tasks[] = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
                'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $i === 0 ? null : $this->member->id,
                'time_log' => $i === 0 ? '[[100,0,"running",true]]' : '[]']);
        }
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $tasks[1]->hashed_id,
            ['time_log' => '[[200,0,"must not start",true]]'])->assertConflict();
        $this->postJson('/api/v1/tasks', ['project_id' => $this->project->hashed_id, 'client_id' => $this->client->hashed_id,
            'description' => 'Must not create a competing timer', 'time_log' => '[[200,0,"must not start",true]]'])->assertConflict();
        $this->assertSame('[]', $tasks[1]->fresh()->time_log);
        $this->assertSame(0, Task::where('description', 'Must not create a competing timer')->count());
    }

    public function test_session_bootstrap_withholds_company_financial_settings_but_keeps_locale(): void
    {
        config(['ninja.hide_financials_from_non_admins' => true, 'ninja.environment' => 'selfhost']);
        $settings = $this->company->settings;
        $settings->default_task_rate = 987654;
        $settings->timezone_id = '17';
        $this->company->settings = $settings;
        $this->company->save();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/refresh_react')
            ->assertOk()->assertDontSee('987654')
            ->assertJsonPath('data.0.company.settings.timezone_id', '17');
        $this->withHeaders(['X-API-TOKEN' => $this->token])->postJson('/api/v1/refresh_react')
            ->assertOk()->assertSee('987654');
        $this->assertEquals(987654, $this->company->fresh()->settings->default_task_rate);
    }

    public function test_both_timer_routes_stop_a_single_active_interval_that_is_not_last(): void
    {
        $this->grant();
        foreach ([false, true] as $native) {
            $now = time();
            $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
                'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
                'time_log' => json_encode([[$now, 0, 'running', false], [$now, $now, 'completed', false]])]);
            $this->withHeaders(['X-API-TOKEN' => $this->memberToken]);
            if ($native) {
                $this->putJson('/api/v1/tasks/' . $task->hashed_id . '?stop=true', [])->assertOk();
            } else {
                $this->postJson('/api/v1/victory/tasks/' . $task->hashed_id . '/workspace', ['action' => 'stop'])->assertOk();
            }
            $entries = json_decode($task->fresh()->time_log, true);
            $this->assertCount(2, $entries);
            $this->assertCount(0, array_filter($entries, fn ($entry) => (int) $entry[1] === 0));
        }
    }

    public function test_legacy_save_keeps_one_active_interval_last_even_with_later_closed_history(): void
    {
        $this->grant();
        $later = time() + 3600;
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'time_log' => json_encode([[$later, $later, 'existing completed interval', false]]), 'invoice_id' => null]);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->putJson('/api/v1/tasks/' . $task->hashed_id . '?start=true', [])->assertOk();
        $entries = json_decode($task->fresh()->time_log, true);
        $this->assertSame(0, $entries[count($entries) - 1][1]);
        $this->assertTrue((bool) $task->fresh()->is_running);
        $this->putJson('/api/v1/tasks/' . $task->hashed_id . '?stop=true', [])->assertOk();
        $entries = json_decode($task->fresh()->time_log, true);
        $this->assertCount(0, array_filter($entries, fn ($entry) => (int) $entry[1] === 0));
        $this->assertContains([$later, $later, 'existing completed interval', false], $entries);
        $this->assertFalse((bool) $task->fresh()->is_running);
    }

    public function test_create_and_note_retries_return_the_original_effect(): void
    {
        $this->project->custom_value4 = 'julia-workspace-pilot';
        $this->project->save();
        $this->grant();
        $body = ['project_id' => $this->project->hashed_id, 'description' => 'A single task', 'request_id' => (string) Str::uuid()];
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken]);
        $first = $this->postJson('/api/v1/victory/workspace/tasks', $body)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/victory/workspace/tasks', $body)->assertCreated()->assertJsonPath('data.id', $first);
        $this->assertSame(1, Task::where('company_id', $this->company->id)->where('description', 'A single task')->count());
        $this->postJson('/api/v1/victory/workspace/tasks', [...$body, 'description' => 'Changed payload'])->assertConflict();
        $note = ['body' => 'A single note', 'request_id' => (string) Str::uuid()];
        $path = '/api/v1/victory/tasks/' . $first . '/notes';
        $id = $this->postJson($path, $note)->assertCreated()->json('data.id');
        $this->postJson($path, $note)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, DB::table('victory_task_notes')->where('id', $id)->count());
    }

    public function test_bounded_views_report_exact_totals_and_keep_the_running_timer(): void
    {
        $this->grant();
        for ($i = 0; $i < 3; $i++) {
            Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
                'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
                'description' => 'Bounded task ' . $i, 'time_log' => $i === 0 ? '[[100,0,"running",true]]' : '[]']);
        }
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson('/api/v1/victory/workspace?limit=1')
            ->assertOk()->assertJsonCount(1, 'data.tasks')->assertJsonPath('data.tasks_total', 3)->assertJsonPath('data.has_more', true)
            ->assertJsonCount(1, 'data.running_tasks');
        $this->getJson('/api/v1/victory/workspace?view=done')->assertOk()->assertJsonCount(0, 'data.tasks')->assertJsonCount(1, 'data.running_tasks');
        $this->getJson('/api/v1/victory/workspace?search=Bounded%20task%202')->assertOk()->assertJsonPath('data.tasks_total', 1);
    }

    public function test_native_delivery_create_is_idempotent_and_preserves_standalone_permissions(): void
    {
        $this->grant();
        config(['ninja.victory_workspace_evaluation' => true]);
        $this->project->custom_value4 = ''; $this->project->save();
        $payload = ['project_id' => $this->project->hashed_id, 'description' => 'Native receipt acceptance', 'request_id' => (string) Str::uuid()];
        $before = Task::where('company_id', $this->company->id)->count();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken]);
        $first = $this->postJson('/api/v1/victory/tasks', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/victory/tasks', $payload)->assertCreated()->assertJsonPath('data.id', $first);
        $this->assertSame($before + 1, Task::where('company_id', $this->company->id)->count());
        $created = Task::where('company_id', $this->company->id)->where('description', $payload['description'])->sole();
        $this->assertSame($this->member->id, (int) $created->assigned_user_id);
        $this->assertSame($this->client->id, (int) $created->client_id);
        $this->postJson('/api/v1/victory/tasks', array_replace($payload, ['description' => 'Different intent']))->assertStatus(409);
        $this->postJson('/api/v1/victory/tasks', array_merge($payload, ['assigned_user_id' => $this->user->hashed_id]))->assertForbidden();
        $this->assertSame($before + 1, Task::where('company_id', $this->company->id)->count());
        $this->assertSame($this->member->id, (int) $created->fresh()->assigned_user_id);
        // Compatibility endpoints keep their old pilot boundary; the native endpoint follows source authority.
        $this->postJson('/api/v1/victory/workspace/tasks', array_replace($payload, ['request_id' => (string) Str::uuid()]))->assertStatus(409);
    }

    public function test_owned_timer_copy_is_source_derived_deduplicated_and_has_no_other_persons_time(): void
    {
        $this->grant();
        $source = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id, 'assigned_user_id' => $this->user->id,
            'description' => "Source-derived timer work\nSection: Delivery", 'custom_value1' => '9001:123',
            'time_log' => '[[100,200,"private original time",true]]', 'rate' => 987]);
        $source->meta = ['calendar_event_id' => 'private-source-calendar', 'avaza' => ['version' => 1, 'task_id' => 9001, 'title' => 'Source-derived timer work', 'comments' => [], 'attachments' => []]];
        $source->save(); $before = $source->fresh()->getAttributes();
        $payload = ['project_id' => $this->project->hashed_id, 'task_id' => $source->hashed_id, 'request_id' => (string) Str::uuid()];
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken]);
        $id = $this->postJson('/api/v1/victory/workspace/timer-task', $payload)->assertOk()->json('data.id');
        $this->postJson('/api/v1/victory/workspace/timer-task', $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/victory/workspace/timer-task', array_replace($payload, ['request_id' => (string) Str::uuid()]))->assertOk()->assertJsonPath('data.id', $id);
        $copy = Task::where('company_id', $this->company->id)->where('project_id', $this->project->id)->where('assigned_user_id', $this->member->id)
            ->where('description', $source->description)->sole();
        $this->assertSame('[]', $copy->time_log);
        $this->assertFalse((bool) $copy->is_running);
        $this->assertEmpty($copy->invoice_id);
        $this->assertSame(9001, $copy->meta->avaza['task_id']);
        $this->assertSame('', $copy->meta->calendar_event_id);
        $this->assertSame('9001:' . $this->member->id, $copy->custom_value1);
        $this->assertEquals($before, $source->fresh()->getAttributes());
        $this->postJson('/api/v1/victory/workspace/timer-task', array_merge($payload, ['meta' => ['avaza' => ['task_id' => 999]]]))->assertStatus(422);
    }

    public function test_atomic_timer_note_preserves_time_billing_ownership_and_other_intervals(): void
    {
        $this->grant();
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->member->id, 'assigned_user_id' => $this->member->id,
            'invoice_id' => null, 'time_log' => '[[100,200,"kept",true],[300,400,"old",false]]', 'rate' => 150]);
        $before = $task->fresh()->getAttributes();
        $payload = ['started_at' => 300, 'note' => 'Reviewed interval', 'request_id' => (string) Str::uuid()];
        $path = '/api/v1/victory/tasks/' . $task->hashed_id . '/timer-note';
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson($path, $payload)->assertOk();
        $this->postJson($path, $payload)->assertOk();
        $this->assertSame([[100,200,'kept',true],[300,400,'Reviewed interval',false]], json_decode($task->fresh()->time_log, true));
        foreach (['rate', 'invoice_id', 'duration', 'assigned_user_id', 'user_id', 'project_id'] as $field) {
            $this->assertEquals($before[$field] ?? null, $task->fresh()->getAttributes()[$field] ?? null, $field);
        }
        $this->postJson($path, array_replace($payload, ['request_id' => (string) Str::uuid(), 'started_at' => 999]))->assertStatus(409);
        $this->postJson($path, array_merge($payload, ['time_log' => '[]']))->assertStatus(422);
    }

    public function test_native_timer_operations_preserve_project_grants_and_own_time_boundary(): void
    {
        $this->grant('viewer');
        $task = Task::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'client_id' => $this->client->id, 'user_id' => $this->user->id, 'assigned_user_id' => $this->user->id,
            'time_log' => '[[100,200,"private",true]]']);
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->postJson('/api/v1/victory/workspace/timer-task',
            ['project_id' => $this->project->hashed_id, 'task_id' => $task->hashed_id, 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->postJson('/api/v1/victory/tasks/' . $task->hashed_id . '/timer-note',
            ['started_at' => 100, 'note' => 'forbidden', 'request_id' => (string) Str::uuid()])->assertForbidden();
        DB::table('victory_project_access')->where('user_id', $this->member->id)->update(['role' => 'contributor']);
        $this->postJson('/api/v1/victory/tasks/' . $task->hashed_id . '/timer-note',
            ['started_at' => 100, 'note' => 'forbidden', 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame('[[100,200,"private",true]]', $task->fresh()->time_log);
    }

    public function test_archived_workflow_uses_native_hash_binding_and_remains_admin_only(): void
    {
        $this->grant();
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id . '/workflow';
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson($path)->assertOk();
        $this->project->delete();
        $this->withHeaders(['X-API-TOKEN' => $this->token])->getJson($path)->assertOk();
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson($path)->assertNotFound();
    }

    private function discoveryProject(): Project
    {
        $id = $this->withHeaders(['X-API-TOKEN' => $this->token])
            ->postJson('/api/v1/victory/projects', ['request_id' => (string) Str::uuid(),
                'client_id' => $this->client->hashed_id, 'name' => 'Workflow discovery fixture'])
            ->assertCreated()->json('data.id');

        return Project::findOrFail($this->decodePrimaryKey($id));
    }

    private function discoveryStatus(string $name, int $order): \App\Models\TaskStatus
    {
        return \App\Models\TaskStatus::factory()->create(['company_id' => $this->company->id,
            'user_id' => $this->user->id, 'name' => $name, 'color' => '#123456', 'status_order' => $order]);
    }

    public function test_unconfigured_workflow_keeps_unused_choices_after_first_native_task(): void
    {
        $project = $this->discoveryProject();
        $backlog = $this->discoveryStatus('Discovery Backlog', 50);
        $ready = $this->discoveryStatus('Discovery Ready', 51);
        $path = '/api/v1/victory/projects/' . $project->hashed_id . '/workflow';
        $this->assertSame(0, Task::where('project_id', $project->id)->count());
        $before = $this->getJson($path)->assertOk()->assertJsonPath('data.configured', false)->json('data.statuses');
        $this->assertContains($ready->hashed_id, array_column($before, 'id'));

        $id = $this->postJson('/api/v1/victory/tasks', ['request_id' => (string) Str::uuid(),
            'project_id' => $project->hashed_id, 'description' => 'Workflow transition fixture',
            'status_id' => $backlog->hashed_id])->assertCreated()->json('data.id');
        $task = Task::findOrFail($this->decodePrimaryKey($id));
        $this->assertSame($backlog->id, (int) $task->status_id);
        $after = $this->getJson($path)->assertOk()->assertJsonPath('data.configured', false)->json('data.statuses');
        // The first Backlog task must not withdraw the Ready choice just offered.
        $this->assertEqualsCanonicalizing(array_column($before, 'id'), array_column($after, 'id'));
        $this->assertContains($ready->hashed_id, array_column($after, 'id'));

        $original = $task->getAttributes();
        $this->postJson('/api/v1/victory/tasks/' . $id . '/workflow',
            ['request_id' => (string) Str::uuid(), 'status_id' => $ready->hashed_id])
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame($ready->id, (int) $task->fresh()->status_id);
        foreach (['description', 'time_log', 'rate', 'invoice_id', 'project_id', 'user_id', 'assigned_user_id'] as $field) {
            $this->assertEquals($original[$field] ?? null, $task->fresh()->getAttributes()[$field] ?? null, $field);
        }
        $this->assertSame(0, DB::table('victory_project_workflows')->where('project_id', $project->id)->count());
    }

    public function test_configured_workflow_still_excludes_unused_unconfigured_statuses(): void
    {
        $project = $this->discoveryProject();
        $backlog = $this->discoveryStatus('Configured Backlog', 50);
        $ready = $this->discoveryStatus('Configured Ready', 51);
        $other = $this->discoveryStatus('Unused third choice', 52);
        $path = '/api/v1/victory/projects/' . $project->hashed_id . '/workflow';
        $this->putJson($path, ['statuses' => [
            ['id' => $ready->hashed_id, 'name' => $ready->name, 'color' => '#abcdef', 'is_done' => false],
            ['id' => $backlog->hashed_id, 'name' => $backlog->name, 'color' => '#654321', 'is_done' => false],
        ], 'sections' => ['Delivery']])->assertOk()->assertJsonPath('data.configured', true);
        $this->postJson('/api/v1/victory/tasks', ['request_id' => (string) Str::uuid(),
            'project_id' => $project->hashed_id, 'description' => 'Configured workflow fixture',
            'status_id' => $backlog->hashed_id])->assertCreated();
        $data = $this->getJson($path)->assertOk()->assertJsonPath('data.configured', true)->json('data');
        $this->assertSame([$ready->hashed_id, $backlog->hashed_id], array_column($data['statuses'], 'id'));
        $this->assertNotContains($other->hashed_id, array_column($data['statuses'], 'id'));
        $this->assertSame('#abcdef', $data['statuses'][0]['color']);
        $this->assertSame([0, 1], array_column($data['statuses'], 'status_order'));
        $this->assertSame(['Delivery'], $data['sections']);
    }

    public function test_workflow_discovery_and_moves_keep_company_and_archived_status_boundaries(): void
    {
        $project = $this->discoveryProject();
        $backlog = $this->discoveryStatus('Scoped Backlog', 50);
        $archived = $this->discoveryStatus('Archived choice', 51);
        $archived->delete();
        $company = \App\Models\Company::factory()->create(['account_id' => $this->account->id]);
        $foreign = \App\Models\TaskStatus::factory()->create(['company_id' => $company->id, 'user_id' => $this->user->id]);
        $foreignProject = Project::factory()->create(['company_id' => $company->id, 'user_id' => $this->user->id,
            'client_id' => $this->client->id]);
        $statuses = $this->getJson('/api/v1/victory/projects/' . $project->hashed_id . '/workflow')->assertOk()->json('data.statuses');
        $this->assertNotContains($foreign->hashed_id, array_column($statuses, 'id'));
        $this->assertNotContains($archived->hashed_id, array_column($statuses, 'id'));
        $this->getJson('/api/v1/victory/projects/' . $foreignProject->hashed_id . '/workflow')->assertNotFound();
        $id = $this->postJson('/api/v1/victory/tasks', ['request_id' => (string) Str::uuid(),
            'project_id' => $project->hashed_id, 'description' => 'Company-scoped workflow fixture',
            'status_id' => $backlog->hashed_id])->assertCreated()->json('data.id');
        $task = Task::findOrFail($this->decodePrimaryKey($id));
        foreach ([$foreign, $archived] as $unavailable) {
            $request = (string) Str::uuid();
            $denied = $this->postJson('/api/v1/victory/tasks/' . $id . '/workflow',
                ['request_id' => $request, 'status_id' => $unavailable->hashed_id])->assertStatus(400);
            // The unchanged JSON exception handler maps missing native models to 400.
            $this->assertStringStartsWith('No query results for model [App\\Models\\TaskStatus]', $denied->json('message'));
            $this->assertSame($backlog->id, (int) $task->fresh()->status_id);
            $this->assertSame(0, DB::table('victory_workspace_commands')->where('request_id', $request)->count());
        }
    }

    public function test_workflow_discovery_does_not_grant_an_unassigned_member_write_authority(): void
    {
        $this->project = $this->discoveryProject();
        $backlog = $this->discoveryStatus('Member Backlog', 50);
        $ready = $this->discoveryStatus('Member Ready', 51);
        $id = $this->postJson('/api/v1/victory/tasks', ['request_id' => (string) Str::uuid(),
            'project_id' => $this->project->hashed_id, 'description' => 'Member boundary fixture',
            'status_id' => $backlog->hashed_id])->assertCreated()->json('data.id');
        $path = '/api/v1/victory/projects/' . $this->project->hashed_id . '/workflow';
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson($path)->assertNotFound();
        $this->grant('viewer');
        $this->withHeaders(['X-API-TOKEN' => $this->memberToken])->getJson($path)->assertOk();
        $request = (string) Str::uuid();
        // Project-access middleware refuses a viewer before the write controller runs.
        $this->postJson('/api/v1/victory/tasks/' . $id . '/workflow',
            ['request_id' => $request, 'status_id' => $ready->hashed_id])->assertForbidden();
        $this->putJson($path, ['statuses' => [
            ['id' => $ready->hashed_id, 'name' => $ready->name, 'color' => '#123456', 'is_done' => false],
        ], 'sections' => []])->assertForbidden();
        $this->assertSame($backlog->id, (int) Task::findOrFail($this->decodePrimaryKey($id))->status_id);
        $this->assertSame(0, DB::table('victory_workspace_commands')->where('request_id', $request)->count());
    }

}
