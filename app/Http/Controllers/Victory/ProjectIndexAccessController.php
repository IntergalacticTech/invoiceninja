<?php

namespace App\Http\Controllers\Victory;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Services\Victory\ProjectAccess;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\JsonResponse;

/** Current permission facts for the active Projects index pilot. */
class ProjectIndexAccessController extends Controller
{
    use MakesHash;

    private const MAX_TASKS = 5000;

    public function __invoke(string $project): JsonResponse
    {
        abort_unless(config('ninja.victory_project_access_enabled', false), 503);
        $projectId = $this->decodePrimaryKey($project);
        abort_unless(is_int($projectId), 404);

        $user = auth()->user();
        $access = app(ProjectAccess::class);
        $companyId = $user->companyId();
        $role = $user->isSuperUser() ? 'admin' : $access->role($projectId);
        abort_unless($role, 404);

        $project = Project::where('company_id', $companyId)
            ->where('is_deleted', false)
            ->find($projectId, ['id', 'company_id', 'user_id', 'assigned_user_id', 'custom_value4', 'updated_at']);
        abort_unless($project && $project->custom_value4 === 'julia-workspace-pilot'
            && $user->can('view', $project), 404);

        $tasks = Task::where('company_id', $companyId)
            ->where('project_id', $projectId)
            ->where('is_deleted', false)
            ->orderBy('id')
            ->limit(self::MAX_TASKS + 1)
            ->get(['id', 'company_id', 'project_id', 'user_id', 'assigned_user_id', 'updated_at']);
        abort_if($tasks->count() > self::MAX_TASKS, 422, 'This project exceeds the index pilot limit.');

        return response()->json(['data' => [
            'company_id' => $user->company()->hashed_id,
            'user_id' => $user->hashed_id,
            'email' => $user->email,
            'is_admin' => $user->isSuperUser(),
            'enforced' => true,
            'project' => [
                'id' => $project->hashed_id,
                'role' => $role,
                'archived' => false,
                'updated_at' => (int) $project->updated_at,
            ],
            'tasks' => $tasks->filter(fn (Task $task) => $user->can('view', $task))
                ->map(function (Task $task) use ($access) {
                    $owner = $task->assigned_user_id ?: $task->user_id;

                    return [
                        'id' => $task->hashed_id,
                        'owner_id' => $owner ? $this->encodePrimaryKey($owner) : null,
                        'time_visible' => $access->canReadTime($task),
                        'archived' => false,
                        'updated_at' => (int) $task->updated_at,
                    ];
                })->values(),
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
