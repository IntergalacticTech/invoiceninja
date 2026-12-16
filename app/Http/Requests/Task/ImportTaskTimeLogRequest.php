<?php

namespace App\Http\Requests\Task;

class ImportTaskTimeLogRequest extends UpdateTaskRequest
{
    public function authorize(): bool
    {
        return auth()->user()->isSuperUser() && parent::authorize();
    }

    public function prepareForValidation(): void
    {
        abort_unless($this->isJson(), 415);
        // Keep original interval notes through Laravel's trimming middleware.
        $raw = json_decode($this->getContent());
        $log = $raw->time_log ?? null;
        abort_if($this->query->count() > 0, 422, 'Query parameters are unavailable for time imports.');

        $this->replace($this->only([
            'expected_time_log_sha256', 'description', 'custom_value1', 'project_id',
            'client_id', 'status_id', 'assigned_user_id', 'rate',
        ]));
        $hasLog = is_array($log);
        foreach ($hasLog ? $log : [] as $interval) {
            if (!is_array($interval) || count($interval) < 2 || count($interval) > 4
                || !is_int($interval[0]) || !is_int($interval[1])
                || (array_key_exists(2, $interval) && !is_string($interval[2]))
                || (array_key_exists(3, $interval) && !is_bool($interval[3]))) {
                $hasLog = false;
                break;
            }
        }
        if ($hasLog) {
            $this->merge(['time_log' => $log]);
        }

        parent::prepareForValidation();

        if (!$hasLog) {
            // The ordinary task request defaults a missing log to an empty list.
            $this->offsetUnset('time_log');
        }
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['expected_time_log_sha256'] = ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'];
        $rules['time_log'] = ['present', ...$rules['time_log']];

        return $rules;
    }
}
