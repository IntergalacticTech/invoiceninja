<?php

namespace Tests\Feature\Victory;

use App\DataMapper\CompanySettings;
use App\Factory\CompanyUserFactory;
use App\Models\CompanyToken;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

class ImportTaskTimeLogTest extends TestCase
{
    use MockAccountData, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeTestData();
        $this->withHeaders(['X-API-TOKEN' => $this->token]);
        config(['ninja.victory_project_access_enabled' => true]);
    }

    private function importedTask(array $log, ?User $owner = null): Task
    {
        $owner ??= $this->user;

        return Task::factory()->create([
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'client_id' => $this->client->id,
            'user_id' => $owner->id,
            'assigned_user_id' => $owner->id,
            'custom_value1' => '12345:678',
            'description' => 'Imported task',
            'time_log' => json_encode($log),
        ]);
    }

    public function test_a_timer_write_between_import_read_and_update_is_preserved_on_retry(): void
    {
        $avaza = [100, 200, 'Original Avaza time', true];
        $native = [300, 400, '  Julia time with whitespace  ', false];
        $task = $this->importedTask([$avaza, $native]);
        $taskPath = '/api/v1/tasks/' . $task->hashed_id;
        $victoryPath = '/api/v1/victory/tasks/' . $task->hashed_id;
        $importPath = $victoryPath . '/import-time-log';
        $firstRead = $this->getJson($taskPath)->assertOk()->json('data.time_log');
        $replacement = [100, 200, 'Edited Avaza time', true];
        $pending = [
            'expected_time_log_sha256' => hash('sha256', $firstRead),
            'time_log' => [$replacement, $native],
            'description' => 'Updated from Avaza',
        ];

        $this->postJson($victoryPath . '/workspace', [
            'action' => 'start',
            'note' => 'Julia timer started during import',
        ])->assertOk();
        $currentRead = $this->getJson($taskPath)->assertOk()->json('data.time_log');
        $currentLog = json_decode($currentRead, true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(3, $currentLog);
        $this->assertGreaterThan(400, $currentLog[2][0]);
        $this->assertSame([0, 'Julia timer started during import', true], array_slice($currentLog[2], 1));

        $this->putJson($importPath, $pending)
            ->assertConflict()->assertJsonPath('code', 'time_log_conflict');
        $this->assertSame($currentRead, $task->fresh()->time_log);
        $this->assertSame('Imported task', $task->fresh()->description);

        $merged = [$replacement, $native, $currentLog[2]];
        $this->putJson($importPath, [
            ...$pending,
            'expected_time_log_sha256' => hash('sha256', $currentRead),
            'time_log' => $merged,
        ])->assertOk()->assertJsonPath('data.description', 'Updated from Avaza');
        $this->assertSame($merged, json_decode($task->fresh()->time_log, true, flags: JSON_THROW_ON_ERROR));
        $this->assertTrue((bool) $task->fresh()->is_running);

        $this->postJson($victoryPath . '/workspace', ['action' => 'stop'])->assertOk();
        $finalLog = json_decode($task->fresh()->time_log, true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(3, $finalLog);
        $this->assertSame([$replacement, $native], array_slice($finalLog, 0, 2));
        $this->assertGreaterThanOrEqual($currentLog[2][0], $finalLog[2][1]);
        $this->assertFalse((bool) $task->fresh()->is_running);
    }

    public function test_import_requires_explicit_log_and_valid_precondition(): void
    {
        $log = [[100, 200, 'Retained interval', true]];
        $task = $this->importedTask($log);
        $path = '/api/v1/victory/tasks/' . $task->hashed_id . '/import-time-log';
        $hash = hash('sha256', $task->fresh()->time_log);

        $this->putJson($path, ['expected_time_log_sha256' => $hash])->assertUnprocessable();
        $this->putJson($path, ['time_log' => []])->assertUnprocessable();
        $this->putJson($path, ['time_log' => [], 'expected_time_log_sha256' => 'invalid'])
            ->assertUnprocessable();
        $this->putJson($path, ['time_log' => new \stdClass(), 'expected_time_log_sha256' => $hash])
            ->assertUnprocessable();
        $this->putJson($path, ['time_log' => [42], 'expected_time_log_sha256' => $hash])
            ->assertUnprocessable();
        $this->assertSame($log, json_decode($task->fresh()->time_log, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_matching_import_cannot_add_remove_or_reassign_a_running_timer(): void
    {
        $imported = [100, 200, 'Imported time', true];
        $task = $this->importedTask([$imported]);
        $path = '/api/v1/victory/tasks/' . $task->hashed_id;
        $importPath = $path . '/import-time-log';
        $oldLog = $task->fresh()->time_log;

        $this->putJson($importPath, [
            'expected_time_log_sha256' => hash('sha256', $oldLog),
            'time_log' => [$imported, [300, 0, 'Cannot start through the importer', true]],
        ])->assertUnprocessable();
        $this->assertSame($oldLog, $task->fresh()->time_log);

        $this->postJson($path . '/workspace', ['action' => 'start', 'note' => 'Julia timer'])
            ->assertOk();
        $activeTask = $task->fresh();
        $activeLog = json_decode($activeTask->time_log, true, flags: JSON_THROW_ON_ERROR);
        $activeHash = hash('sha256', $activeTask->time_log);

        $this->putJson($importPath, [
            'expected_time_log_sha256' => $activeHash,
            'time_log' => [$imported],
        ])->assertUnprocessable();
        $otherMember = $this->createCompanyMember();
        $this->putJson($importPath, [
            'expected_time_log_sha256' => $activeHash,
            'time_log' => $activeLog,
            'assigned_user_id' => $otherMember->hashed_id,
        ])->assertUnprocessable();
        $this->assertSame($activeTask->time_log, $task->fresh()->time_log);
        $this->assertSame($activeTask->assigned_user_id, $task->fresh()->assigned_user_id);
    }

    private function createCompanyMember(): User
    {
        $member = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => 'time-import-member-' . Str::uuid() . '@example.com',
            'confirmation_code' => $this->createDbHash(config('database.default')),
        ]);
        $membership = CompanyUserFactory::create($member->id, $this->company->id, $this->account->id);
        $membership->is_owner = false;
        $membership->is_admin = false;
        $membership->is_locked = false;
        $membership->permissions = 'view_project,view_task,edit_task';
        $membership->notifications = CompanySettings::notificationDefaults();
        $membership->save();

        return $member;
    }

    public function test_import_cannot_be_used_by_the_task_owner_without_admin_authority(): void
    {
        // Exercise endpoint authorization independently of the project-access middleware.
        config(['ninja.victory_project_access_enabled' => false]);
        $member = $this->createCompanyMember();
        $token = new CompanyToken();
        $token->forceFill([
            'user_id' => $member->id,
            'company_id' => $this->company->id,
            'account_id' => $this->account->id,
            'name' => 'task owner',
            'token' => Str::random(64),
            'is_system' => true,
        ])->save();

        $log = [[100, 200, 'Owner interval', true]];
        $task = $this->importedTask($log, $member);
        $this->withHeaders(['X-API-TOKEN' => $token->token]);
        $this->getJson('/api/v1/tasks/' . $task->hashed_id)->assertOk();
        $this->putJson('/api/v1/victory/tasks/' . $task->hashed_id . '/import-time-log', [
            'time_log' => [],
            'expected_time_log_sha256' => hash('sha256', $task->fresh()->time_log),
        ])->assertUnauthorized(); // The stock task request renders authorization failures as 401.
        $this->assertSame($log, json_decode($task->fresh()->time_log, true, flags: JSON_THROW_ON_ERROR));
    }
}
