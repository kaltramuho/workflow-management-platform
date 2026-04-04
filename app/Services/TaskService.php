<?php

namespace App\Services;

use App\Models\KanbanColumn;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskLabel;
use App\Models\TaskStatus;
use App\Traits\FilterableTrait;
use App\Traits\SortableTrait;
use Carbon\Carbon;
use HTMLPurifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TaskService extends BaseService {
    use FilterableTrait, SortableTrait;

    public function getTasks($user, array $filters) {
        $query = Task::visibleToUser($user->id)
            ->with([
                'labels',
                'status',
                'project',
                'assignedUser',
            ]);

        // Apply filters
        if (isset($filters['name'])) {
            $this->applyNameFilter($query, $filters['name']);
        }
        if (isset($filters['status'])) {
            $this->applyStatusFilter($query, $filters['status'], 'task');
        }
        if (isset($filters['priority'])) {
            $this->applyPriorityFilter($query, $filters['priority']);
        }
        if (isset($filters['project_id'])) {
            $query->where('project_id', $filters['project_id']);
        }
        if (isset($filters['due_date'])) {
            $this->applyDateRangeFilter($query, $filters['due_date'], 'due_date');
        }
        if (isset($filters['label_ids'])) {
            $this->applyLabelFilter($query, $filters['label_ids']);
        }

        return $this->paginateAndSort($query, $filters, 'tasks');
    }

    public function storeTask($data) {
        $data['created_by'] = Auth::id();
        $data['updated_by'] = Auth::id();
        $data['due_date'] = $this->formatDate($data['due_date'] ?? null);

        // Sanitize HTML content
        if (isset($data['description'])) {
            $purifier = new HTMLPurifier;
            $data['description'] = $purifier->purify($data['description']);
        }

        if (isset($data['image'])) {
            $data['image_path'] = $this->handleImageUpload($data['image'], 'task');
        }

        if (!isset($data['status_id'])) {
            $defaultStatus = TaskStatus::where('slug', 'pending')
                ->where(function ($query) use ($data) {
                    $query->where('project_id', $data['project_id'])
                        ->orWhere(function ($q) {
                            $q->whereNull('project_id')
                                ->where('is_default', true);
                        });
                })
                ->first();

            if ($defaultStatus) {
                $data['status_id'] = $defaultStatus->id;
            }
        }

        $task = Task::create($data);

        // Record initial status in history
        if ($task->status_id) {
            $task->statusHistory()->attach($task->status_id);
        }

        if (isset($data['label_ids']) && is_array($data['label_ids'])) {
            $task->labels()->sync($data['label_ids']);
        }

        return $task;
    }

    public function updateTask($task, $data) {
        $data['updated_by'] = Auth::id();

        // Sanitize HTML content
        if (isset($data['description'])) {
            $purifier = new HTMLPurifier;
            $data['description'] = $purifier->purify($data['description']);
        }

        if (isset($data['due_date'])) {
            $data['due_date'] = Carbon::parse($data['due_date'])->setTimezone('UTC');
        } else {
            $data['due_date'] = null;
        }

        if (isset($data['image'])) {
            if ($task->image_path) {
                Storage::disk('r2')->deleteDirectory(dirname($task->image_path));
            }

            try {
                $data['image_path'] = $data['image']->store('task/' . Str::random(10), 'r2');

                if ($data['image_path'] === false) {
                    throw new RuntimeException('Task image upload returned false.');
                }
            } catch (Throwable $exception) {
                Log::error('Task image upload failed', [
                    'disk' => 'r2',
                    'task_id' => $task->id,
                    'old_image_path' => $task->image_path,
                    'original_name' => $data['image']->getClientOriginalName(),
                    'message' => $exception->getMessage(),
                ]);

                throw $exception;
            }
        }

        // Assign to appropriate kanban column based on status
        if (isset($data['status_id']) && $task->status_id !== $data['status_id']) {
            $defaultColumn = KanbanColumn::where('project_id', $task->project_id)
                ->where('task_status_id', $data['status_id'])
                ->first();

            if ($defaultColumn) {
                $data['kanban_column_id'] = $defaultColumn->id;
            } else {
                // Create the default column if it doesn't exist
                $status = TaskStatus::find($data['status_id']);
                $defaultColumn = KanbanColumn::create([
                    'name' => $status->name,
                    'color' => $status->color,
                    'order' => KanbanColumn::where('project_id', $task->project_id)->max('order') + 1,
                    'project_id' => $task->project_id,
                    'task_status_id' => $status->id,
                    'is_default' => $status->is_default,
                ]);
                $data['kanban_column_id'] = $defaultColumn->id;
            }
        }

        $task->update($data);

        if (isset($data['label_ids']) && is_array($data['label_ids'])) {
            $task->labels()->sync($data['label_ids']);
        } else {
            $task->labels()->detach();
        }

        return $task;
    }

    public function deleteTask($task) {
        if ($task->image_path) {
            Storage::disk('r2')->deleteDirectory(dirname($task->image_path));
        }

        $task->labels()->detach();
        $task->delete();
    }

    public function getMyTasks($user, $filters) {
        $query = Task::where('assigned_user_id', $user->id)
            ->with([
                'labels',
                'status',
                'project',
                'assignedUser',
            ])
            ->whereHas('project', function ($query) use ($user) {
                $query->visibleToUser($user->id);
            });

        // Apply filters
        if (isset($filters['name'])) {
            $this->applyNameFilter($query, $filters['name']);
        }
        if (isset($filters['status'])) {
            $this->applyStatusFilter($query, $filters['status'], 'task');
        }
        if (isset($filters['priority'])) {
            $this->applyPriorityFilter($query, $filters['priority']);
        }
        if (isset($filters['project_id'])) {
            $query->where('project_id', $filters['project_id']);
        }
        if (isset($filters['due_date'])) {
            $this->applyDateRangeFilter($query, $filters['due_date'], 'due_date');
        }
        if (isset($filters['label_ids'])) {
            $this->applyLabelFilter($query, $filters['label_ids']);
        }

        return $this->paginateAndSort($query, $filters, 'tasks');
    }

    public function getProjectOptions($user) {
        return $user->projects()
            ->orderBy('name')
            ->get()
            ->map(fn($project) => [
                'value' => (string) $project->id,
                'label' => $project->name,
            ]);
    }

    public function getLabelOptions(?Project $project = null) {
        $query = TaskLabel::query();

        if ($project) {
            $query->where(function ($q) use ($project) {
                $q->whereNull('project_id')
                    ->orWhere('project_id', $project->id);
            });
        }

        return $query->orderBy('name')
            ->get()
            ->map(fn($label) => [
                'value' => (string) $label->id,
                'label' => $label->name,
            ]);
    }

    public function getOptions(?Project $project = null) {
        return [
            'projectOptions' => $this->getProjectOptions(Auth::user()),
            'labelOptions' => $this->getLabelOptions($project),
            'statusOptions' => $this->getStatusOptions($project),
        ];
    }

    public function getStatusOptions(?Project $project = null, bool $includeProjectNames = true) {
        // Start with default statuses
        $query = TaskStatus::query()
            ->where('is_default', true)
            ->whereNull('project_id');

        if ($project) {
            // For project-specific views, add only this project's statuses
            $query->orWhere('project_id', $project->id);
        } else {
            // For global views, get statuses from user's accessible projects
            $userProjectIds = Auth::user()
                ->projects()
                ->pluck('projects.id');

            $query->orWhereIn('project_id', $userProjectIds);
        }

        return $query->with('project') // Still eager load project for condition check
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->get()
            ->map(function ($status) use ($includeProjectNames) {
                $label = $status->name;
                // Only add project name if requested and it's a custom status
                if ($includeProjectNames && !$status->is_default && $status->project) {
                    $label .= " ({$status->project->name})";
                }

                return [
                    'value' => (string) $status->id,
                    'label' => $label,
                ];
            });
    }
}
