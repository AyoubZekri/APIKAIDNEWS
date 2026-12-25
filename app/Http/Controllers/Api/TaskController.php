<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\ChatVersion;
use App\Services\Push;
use App\Services\Leaders;
use App\Services\PrivateTasks;
use App\Services\RolePermissions;
use App\Services\TaskSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The tasks.
 * Personal space: the member sees the tasks given to them and talks about each one (the conversation); they do not
 * change its status.
 * Management (tasks.view / add / edit / delete): gives tasks (normal, urgent) and appointments (linked to an event,
 * or periodic), follows them, changes their status, and talks with the member.
 */
class TaskController extends Controller
{
    // ── Personal space ──

    public function mine(Request $request)
    {
        TaskSchedule::generateDue();
        $me = (int) $request->user()->id;
        $tasks = $this->tasks()
            ->where(fn ($q) => $q->where('assignee_id', $me)->orWhereHas('members', fn ($m) => $m->where('users.id', $me)))
            // Unread: the messages only (a status change is not shown in the conversation), not mine, since I last read it
            ->withCount(['messages as unread' => fn ($q) => $q
                ->whereNull('task_messages.status')
                ->where(fn ($q) => $q->whereNull('task_messages.user_id')->orWhere('task_messages.user_id', '!=', $me))
                ->whereRaw('task_messages.created_at > coalesce((select ta.read_at from task_assignees ta where ta.task_id = tasks.id and ta.user_id = ?), ?)', [$me, '1970-01-01 00:00:00'])])
            ->get();

        return response()->json(['data' => $tasks->map(fn ($t) => $this->present($t))]);
    }

    // ── Management ──

    public function index(Request $request)
    {
        $this->allow($request, 'view');
        TaskSchedule::generateDue();
        $tasks = $this->tasks()
            ->withCount(['messages as unread' => fn ($q) => $q
                ->whereNull('task_messages.status')
                ->whereExists(fn ($e) => $e->from('task_assignees')->whereColumn('task_assignees.task_id', 'tasks.id')->whereColumn('task_assignees.user_id', 'task_messages.user_id'))
                ->where(fn ($q) => $q->whereNull('tasks.managers_read_at')->orWhereColumn('task_messages.created_at', '>', 'tasks.managers_read_at'))])
            ->get();

        return response()->json(['data' => $tasks->map(fn ($t) => $this->present($t))]);
    }

    /**
     * The appointments' tasks not on the home page yet: open, their alert still to come (soonest first). For who has the
     * appointments' «عرض المهام القادمة».
     */
    public function upcoming(Request $request)
    {
        $this->allow($request, 'viewUpcoming', 'appointments');
        TaskSchedule::generateDue();
        $tasks = $this->tasks()->reorder()
            ->where('kind', 'scheduled')
            ->whereIn('status', ['new', 'in_progress', 'on_hold'])
            ->where('alert_at', '>', TaskSchedule::localNow())
            ->orderBy('alert_at')
            ->get();

        return response()->json(['data' => $tasks->map(fn ($t) => $this->present($t))]);
    }

    /** The appointments (linked to an event, or periodic) */
    public function templates(Request $request)
    {
        // ?mine=1: the appointments one added for oneself (no right needed)
        if ($request->boolean('mine')) {
            $own = Task::with(['assignee:id,first_name,last_name', 'members:users.id,users.first_name,users.last_name', 'creator:id,first_name,last_name'])
                ->withCount(['children as tasks_count'])->where('is_template', true)->where('created_by', $request->user()->id)->latest('id')->get()
                ->filter(fn (Task $t) => $this->isOwn($t, $request))->values();

            return response()->json(['data' => $own->map(fn ($t) => $this->presentTemplate($t))]);
        }
        $this->allow($request, 'view', 'appointments');
        $query = Task::with(['assignee:id,first_name,last_name', 'members:users.id,users.first_name,users.last_name', 'creator:id,first_name,last_name'])
            ->withCount(['children as tasks_count'])
            ->where('is_template', true)
            ->latest('id');
        // A leader's appointments: theirs alone
        $templates = Leaders::limitTasks($query, $request->user())->get();

        return response()->json(['data' => $templates->map(fn ($t) => $this->presentTemplate($t))]);
    }

    /** Who a task can be given to: the members with an account */
    public function users(Request $request)
    {
        $user = $request->user();
        abort_unless(collect([['tasks', 'add'], ['tasks', 'voice'], ['tasks', 'edit'], ['appointments', 'add'], ['appointments', 'edit']])
            ->contains(fn ($p) => RolePermissions::can($user, ...$p)), 403, 'ليست لديك صلاحية');
        $users = \App\Models\User::orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name']);

        return response()->json(['data' => $users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])]);
    }

    /** A normal or urgent task (given at once), or an appointment (scheduled) */
    public function store(Request $request)
    {
        $kind = $request->input('kind');
        // An appointment: the appointments' «add»; a voice note: «voice»; a task: «add» — without it, for oneself only
        $this->allowOrOwn($request, $kind === 'voice' ? 'voice' : 'add', $kind === 'scheduled' ? 'appointments' : 'tasks', null, $this->assigneeIds($request, (int) $request->input('assignee_id')));
        $data = $this->validated($request, $kind === 'scheduled');

        // One task (or appointment) for every member chosen: the same status and conversation for all of them
        $members = $this->assigneeIds($request, (int) $data['assignee_id']);

        if ($data['kind'] === 'scheduled') {
            $task = Task::create($this->templateFields($data) + [
                'title' => $data['title'], 'details' => $data['details'] ?? null, 'kind' => 'scheduled', 'nature' => $data['nature'],
                'assignee_id' => $members[0], 'created_by' => $request->user()->id, 'is_template' => true, 'status' => 'active',
            ]);
            $task->setMembers($members);
            // A periodic one whose day is today, or a birthday whose alert time came: its task at once
            if ($task->schedule === 'periodic' || $task->event_type === 'birthday') {
                TaskSchedule::generateDue(true);
            }
            // A programme: its one task, made now (it shows on the home page when its alert comes)
            TaskSchedule::spawnOnce($task);

            return response()->json(['data' => $this->presentTemplate($task->fresh(['assignee', 'creator', 'members'])->loadCount(['children as tasks_count']))], 201);
        }

        // A voice appointment: its time, its reminder (first, over the plain deadline)
        $task = Task::create($this->appointmentFields($request, $data['kind']) + [
            'title' => $data['title'], 'details' => $data['details'] ?? null, 'kind' => $data['kind'], 'nature' => $data['nature'],
            'assignee_id' => $members[0], 'created_by' => $request->user()->id,
            'due_at' => $data['due_at'] ?? null, 'status' => 'new', 'is_private' => $request->boolean('is_private'),
        ]);
        $task->setMembers($members);
        $this->saveAudio($request, $task);
        $this->pushGiven($task, $request, $members);

        return response()->json(['data' => $this->present($this->tasks()->find($task->id))], 201);
    }

    /** The members a new task is given to: the one chosen, and the others (assignee_ids), each once and existing */
    private function assigneeIds(Request $request, int $first): array
    {
        $more = $request->input('assignee_ids', []);
        if (is_string($more)) {
            $more = explode(',', $more);
        }
        $ids = collect(is_array($more) ? $more : [])->map(fn ($v) => (int) $v)->filter()->prepend($first)->unique()->values();
        $known = User::whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();

        return $ids->filter(fn (int $id) => in_array($id, $known, true))->values()->all();
    }

    /**
     * Edited: its text, its member, its nature, and by its kind — a normal one its deadline, an appointment's task its
     * alert and deadline (that task only), an appointment its schedule. A normal task can become urgent and back;
     * the other kinds stay.
     */
    public function update(Request $request)
    {
        $task = $this->visible(Task::findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        $this->allowOrOwn($request, 'edit', $task->is_template ? 'appointments' : 'tasks', $task, $this->assigneeIds($request, (int) $request->input('assignee_id')));
        Leaders::guardEdit($request->user(), $task->created_at);
        $kind = (string) $request->input('kind');
        $switchable = !$task->is_template && in_array($task->kind, ['normal', 'urgent'], true);
        if ($switchable ? !in_array($kind, ['normal', 'urgent'], true) : $kind !== $task->kind) {
            abort(response()->json(['message' => 'لا يمكن تحويل المهمة إلى هذا النوع', 'errors' => ['kind' => ['لا يمكن تحويل المهمة إلى هذا النوع']]], 422));
        }
        // An appointment's task: its own alert and deadline
        $generated = !$task->is_template && $task->kind === 'scheduled';
        $data = $this->validated($request, $task->is_template, $kind !== 'normal' && !$generated);
        $dates = $generated ? $request->validate(
            ['alert_at' => 'nullable|date', 'due_at' => 'nullable|date|after_or_equal:alert_at'],
            ['due_at.after_or_equal' => 'آخر أجل يكون بعد التنبيه'],
        ) : [];

        $members = $this->assigneeIds($request, (int) $data['assignee_id']);
        $fields = ['title' => $data['title'], 'details' => $data['details'] ?? null, 'nature' => $data['nature']];
        if ($task->is_template) {
            $task->update($fields + $this->templateFields($data));
            $task->setMembers($members);
            // A programme moved: its task follows (while not finished), with its members
            TaskSchedule::spawnOnce($task->fresh());

            return response()->json(['data' => $this->presentTemplate($task->fresh(['assignee', 'creator', 'members'])->loadCount(['children as tasks_count']))]);
        }

        if ($generated) {
            $fields += ['alert_at' => $dates['alert_at'] ?? null, 'due_at' => $dates['due_at'] ?? null];
        } elseif ($switchable) {
            $fields += ['kind' => $kind, 'due_at' => $kind === 'normal' ? ($data['due_at'] ?? null) : null];
        }
        if ($request->has('is_private')) {
            $fields['is_private'] = $request->boolean('is_private');
        }
        // A voice appointment: its time moved → reminded again from its next reminder; emptied → a plain voice note
        if ($task->kind === 'voice' && $request->has('appointment_at')) {
            $fields += $request->filled('appointment_at')
                ? $this->appointmentFields($request, 'voice', $task->source_ref === Task::VOICE_APPOINTMENT ? $task->due_at?->format('Y-m-d H:i') : null)
                : ['source_ref' => null, 'event_label' => null, 'alert_at' => null, 'due_at' => null];
        }
        $task->update($fields);
        $added = $task->setMembers($members);
        $this->saveAudio($request, $task);
        // The members added: told now (an appointment's task, once its alert time came)
        if ($added && ($task->kind !== 'scheduled' || !$task->alert_at || $task->alert_at->lte(TaskSchedule::localNow()))) {
            $this->pushGiven($task, $request, $added);
        }

        return response()->json(['data' => $this->present($this->tasks()->find($task->id))]);
    }

    private const STATUS_WORDS = ['new' => 'جديدة', 'in_progress' => 'طور الإنجاز', 'on_hold' => 'معلّقة', 'done' => 'منجزة', 'cancelled' => 'ملغاة'];

    /** A task given to a member (or to another one): told on the phone, by its kind */
    private function pushGiven(Task $task, Request $request, ?array $to = null): void
    {
        $title = $task->source_ref === Task::VOICE_APPOINTMENT ? 'موعد جديد'
            : (['urgent' => 'مهمة عاجلة', 'voice' => 'تنبيه صوتي', 'scheduled' => 'موعد'][$task->kind] ?? 'مهمة جديدة');
        Push::send($to ?? $task->memberIds(), $title, $task->title, ['task_id' => $task->id], $request->user()->id);
    }

    /** A voice note's recording (sent with it, recorded again when edited): kept in public/uploads/tasks */
    private function saveAudio(Request $request, Task $task): void
    {
        if ($task->kind !== 'voice' || !$request->hasFile('audio')) {
            return;
        }
        $request->validate(['audio' => 'file|max:15360'], ['audio.max' => 'التسجيل أطول من اللازم']);
        $file = $request->file('audio');
        $ext = strtolower($file->getClientOriginalExtension()) ?: 'webm';
        $ext = in_array($ext, ['webm', 'ogg', 'mp4', 'm4a', 'aac', 'wav', 'mp3'], true) ? $ext : 'webm';
        $folder = public_path('uploads/tasks');
        if (!file_exists($folder)) {
            mkdir($folder, 0755, true);
        }
        $name = 'voice_' . $task->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);
        $task->forgetAudio();
        $task->update(['audio_path' => asset('uploads/tasks/' . $name)]);
    }

    /** The management changes a task's status; the change (and its reason) is written in the conversation */
    public function status(Request $request)
    {
        $this->allow($request, 'changeStatus');
        $data = $request->validate([
            'id' => 'required|integer',
            'status' => 'required|in:' . implode(',', Task::STATUSES),
            'note' => 'nullable|string|max:2000',
        ], [
            'status.in' => 'حالة غير صالحة',
        ]);
        $task = $this->visible(Task::where('is_template', false)->findOrFail($data['id']), $request);
        if ($task->status === $data['status']) {
            return response()->json(['message' => 'المهمة في هذه الحالة أصلاً'], 422);
        }

        $task->update(['status' => $data['status'], 'done_at' => $data['status'] === 'done' ? now() : null, 'managers_read_at' => now()]);
        TaskMessage::create(['task_id' => $task->id, 'user_id' => $request->user()->id, 'status' => $data['status'], 'body' => $data['note'] ?? null]);
        // A coverage's appointment: its coverage follows («منجزة» / «ملغاة», or none again)
        $this->coverageFollows($task, $data['status'], $request->user()->id);
        ChatVersion::bump($task->id);
        Push::send($task->memberIds(), 'تغيّرت حالة المهمة', '«' . $task->title . '»: ' . (self::STATUS_WORDS[$data['status']] ?? $data['status']), ['task_id' => $task->id], $request->user()->id);

        return response()->json(['data' => $this->present($this->tasks()->find($task->id))]);
    }

    /** «التغطيات»: the coverage of a coverage's appointment takes its task's state */
    private function coverageFollows(Task $task, string $status, int $by): void
    {
        if (!preg_match('/^single:coverage:(\d+)$/', (string) $task->source_ref, $m)) {
            return;
        }
        $state = in_array($status, \App\Models\Coverage::STATES, true) ? $status : null;
        \App\Models\Coverage::whereKey((int) $m[1])->update($state
            ? ['status' => $state, 'done_at' => TaskSchedule::localNow(), 'done_by' => $by]
            : ['status' => null, 'done_at' => null, 'done_by' => null]);
    }

    /** An appointment stopped (creates no more tasks) or started again */
    public function toggle(Request $request)
    {
        $this->allow($request, 'toggle', 'appointments');
        $template = $this->visible(Task::where('is_template', true)->findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        $resume = $template->status === 'paused';
        $template->update(['status' => $resume ? 'active' : 'paused']
            // Started again: from today, not the days it was stopped
            + ($resume ? ['last_run_on' => TaskSchedule::localNow()->subDay()->toDateString()] : []));
        if ($resume && ($template->schedule === 'periodic' || $template->event_type === 'birthday')) {
            TaskSchedule::generateDue(true);
        }
        // A programme started again: its task, if it has none yet
        if ($resume) {
            TaskSchedule::spawnOnce($template->fresh());
        }

        return response()->json(['data' => $this->presentTemplate($template->fresh(['assignee', 'creator'])->loadCount(['children as tasks_count']))]);
    }

    /** A task, or an appointment (the tasks it created stay) */
    public function destroy(Request $request)
    {
        $task = $this->visible(Task::findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        $this->allowOrOwn($request, 'delete', $task->is_template ? 'appointments' : 'tasks', $task);
        Leaders::guardEdit($request->user(), $task->created_at);
        // An appointment: erased; a task: marked deleted (not made again by what made it)
        $task->is_template ? $task->forceDelete() : $task->delete();

        return response()->json(['message' => 'تم الحذف']);
    }

    /** Several at once: the home page's tasks, or (templates) the appointments page's appointments */
    public function destroyMany(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer', 'templates' => 'sometimes|boolean']);
        $templates = (bool) ($data['templates'] ?? false);
        // Without the right: one's own only
        $mayAll = RolePermissions::can($request->user(), $templates ? 'appointments' : 'tasks', 'delete');
        $deleted = PrivateTasks::limit(Leaders::limitTasks(Task::where('is_template', $templates)->whereIn('id', $data['ids']), $request->user()), $request->user())->get()
            ->filter(fn (Task $t) => $mayAll || $this->isOwn($t, $request))
            // A leader: only the ones added in the last ten minutes
            ->filter(fn (Task $t) => Leaders::canEdit($request->user(), $t->created_at))->each(fn (Task $t) => $t->is_template ? $t->forceDelete() : $t->delete())->count();

        return response()->json(['message' => 'تم الحذف', 'deleted' => $deleted]);
    }

    /** The member opened the task: no longer "new" (the conversation stays unread until it is opened) */
    public function seen(Request $request)
    {
        $task = $this->visible(Task::where('is_template', false)->findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        abort_unless($task->isAssignee($request->user()), 404);
        // Opened by me; «seen» (the management's) once one of its members opened it
        $task->members()->wherePivotNull('seen_at')->updateExistingPivot($request->user()->id, ['seen_at' => now()]);
        if (!$task->assignee_seen_at) {
            $task->update(['assignee_seen_at' => now()]);
        }

        return response()->json(['message' => 'ok']);
    }

    // ── The conversation (the member and the management) ──

    /**
     * A task's conversation; opening it marks it read for whoever opens it. after: only the messages after that one
     * (an open chat fetching what is new). seen_ts: when the other side last read it (the ✓✓ of my messages).
     */
    public function messages(Request $request)
    {
        $task = $this->reachable($request);
        $after = (int) $request->query('after', 0);
        $this->markRead($request, $task);
        $memberIds = $task->memberIds();
        $messages = $task->messages()->with('user:id,first_name,last_name')->when($after > 0, fn ($q) => $q->where('id', '>', $after))->oldest('id')->get();
        $other = $task->isAssignee($request->user()) ? $task->managers_read_at : $task->assignee_read_at;

        return response()->json([
            'task' => $this->present($this->tasks()->find($task->id)),
            'version' => ChatVersion::current($task->id),
            'seen_ts' => $other?->getTimestampMs(),
            'data' => $messages->map(fn ($m) => $this->presentMessage($m, $request, $memberIds)),
        ]);
    }

    public function send(Request $request)
    {
        $task = $this->reachable($request);
        $data = $request->validate(
            ['body' => 'required_without:audio|nullable|string|max:3000', 'audio' => 'nullable|file|max:15360'],
            ['body.required_without' => 'اكتب الرسالة', 'audio.max' => 'التسجيل أطول من اللازم'],
        );
        $message = TaskMessage::create([
            'task_id' => $task->id, 'user_id' => $request->user()->id, 'body' => $data['body'] ?? null,
            'audio_path' => $request->hasFile('audio') ? $this->storeAudio($request, 'chat_' . $task->id) : null,
            'wave' => $request->hasFile('audio') ? $this->waveOf($request->input('wave')) : null,
        ]);
        $this->markRead($request, $task);
        ChatVersion::bump($task->id);
        // Everyone in the conversation (its member, who gave it, who wrote in it), but who wrote this and who has it open
        Push::send(
            collect([...$task->memberIds(), $task->created_by])->merge($task->messages()->whereNotNull('user_id')->distinct()->pluck('user_id'))
                ->filter(fn ($id) => $id && !ChatVersion::isViewing($task->id, (int) $id) && !Leaders::hides($task, (int) $id) && !PrivateTasks::hides($task, (int) $id)),
            'رسالة من ' . $request->user()->name,
            $message->body ?: '🎤 رسالة صوتية',
            ['task_id' => $task->id],
            $request->user()->id,
        );

        return response()->json(['data' => $this->presentMessage($message, $request, $task->memberIds())], 201);
    }

    /** One's own message, its text changed (a voice message or a status change: not) */
    public function editMessage(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer', 'body' => 'required|string|max:3000'], ['body.required' => 'اكتب الرسالة']);
        $message = $this->ownMessage($request, (int) $data['id']);
        abort_if($message->audio_path !== null, 422, 'لا يمكن تعديل رسالة صوتية');
        $message->update(['body' => $data['body'], 'edited_at' => now()]);
        ChatVersion::bump($message->task_id);

        return response()->json(['data' => $this->presentMessage($message, $request, $message->task->memberIds())]);
    }

    /** One's own message, gone for everyone (its recording too) */
    public function deleteMessage(Request $request)
    {
        $message = $this->ownMessage($request, (int) $request->validate(['id' => 'required|integer'])['id']);
        $message->forgetAudio();
        $message->delete();
        ChatVersion::bump($message->task_id);

        return response()->json(['message' => 'تم الحذف']);
    }

    /** A message written by this member, in a conversation they can still open (not a status change) */
    private function ownMessage(Request $request, int $id): TaskMessage
    {
        $message = TaskMessage::whereNull('status')->findOrFail($id);
        abort_unless((int) $message->user_id === (int) $request->user()->id, 403, 'ليست لديك صلاحية');
        $request->merge(['id' => $message->task_id]);
        $this->reachable($request);

        return $message;
    }

    private function presentMessage(TaskMessage $m, Request $request, array $memberIds): array
    {
        return [
            'id' => $m->id,
            'body' => $m->body,
            // A voice message: its recording to listen to
            'audio_url' => $m->audio_path,
            'wave' => $m->wave,
            'status' => $m->status,
            'by' => $m->user?->name,
            'mine' => (int) $m->user_id === (int) $request->user()->id,
            'from_assignee' => $m->user_id !== null && in_array((int) $m->user_id, $memberIds, true),
            'at' => $this->local($m->created_at),
            'ts' => $m->created_at?->getTimestampMs(),
            'edited' => $m->edited_at !== null,
        ];
    }

    /** A voice message's waveform as sent (JSON, numbers 0..1): at most 64 of them, each kept in 0..1 (none: null) */
    private function waveOf(mixed $raw): ?array
    {
        $wave = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($wave) || !$wave) {
            return null;
        }
        $wave = array_slice(array_values(array_filter($wave, 'is_numeric')), 0, 64);

        return $wave ? array_map(fn ($v) => round(min(max((float) $v, 0), 1), 2), $wave) : null;
    }

    /** A recording sent (a voice note's, a voice message's): kept in public/uploads/tasks, its link */
    private function storeAudio(Request $request, string $prefix): string
    {
        $file = $request->file('audio');
        $ext = strtolower($file->getClientOriginalExtension()) ?: 'webm';
        $ext = in_array($ext, ['webm', 'ogg', 'mp4', 'm4a', 'aac', 'wav', 'mp3'], true) ? $ext : 'webm';
        $folder = public_path('uploads/tasks');
        if (!file_exists($folder)) {
            mkdir($folder, 0755, true);
        }
        $name = $prefix . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/tasks/' . $name);
    }

    // ── Helpers ──

    private function tasks()
    {
        $query = Task::with(['assignee:id,first_name,last_name', 'members:users.id,users.first_name,users.last_name', 'creator:id,first_name,last_name', 'lastMessage.user:id,first_name,last_name', 'template:id,schedule,event_type,repeat'])
            ->where('is_template', false)
            ->latest('id');

        // A leader's tasks: theirs alone; a private task: its members, who gave it, the leaders
        return PrivateTasks::limit(Leaders::limitTasks($query, request()->user()), request()->user());
    }

    /** A leader's task (or appointment): as if it did not exist, for anyone but them */
    private function visible(Task $task, Request $request): Task
    {
        abort_if(Leaders::hides($task, $request->user()) || PrivateTasks::hides($task, $request->user()), 404);

        return $task;
    }

    /** The member it is given to, or the management */
    private function reachable(Request $request): Task
    {
        $task = $this->visible(Task::where('is_template', false)->findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        abort_unless($task->isAssignee($request->user()) || RolePermissions::can($request->user(), 'tasks', 'chat'), 403, 'ليست لديك صلاحية');

        return $task;
    }

    private function markRead(Request $request, Task $task): void
    {
        $assignee = $task->isAssignee($request->user());
        $since = $assignee ? $task->assignee_read_at : $task->managers_read_at;
        // The other side's messages not read yet: once read, their writer sees ✓✓ (the chat moves)
        $fresh = $task->messages()->whereNotNull('user_id')->where('user_id', '!=', $request->user()->id)
            ->when($since, fn ($q) => $q->where('created_at', '>', $since))->exists();
        if ($assignee) {
            $task->members()->updateExistingPivot($request->user()->id, ['read_at' => now()]);
            $task->members()->wherePivotNull('seen_at')->updateExistingPivot($request->user()->id, ['seen_at' => now()]);
            $task->update(['assignee_read_at' => now(), 'assignee_seen_at' => $task->assignee_seen_at ?? now()]);
        } else {
            $task->update(['managers_read_at' => now()]);
        }
        if ($fresh) {
            ChatVersion::bump($task->id);
        }
    }

    /**
     * An open chat asks whether it moved: a number from a file (no login, no database). me: who has it open, so
     * they are not notified of its messages while they look at it (it only spares a notification)
     */
    public function chatVersion(Request $request)
    {
        $id = (int) $request->query('id');
        if ($me = (int) $request->query('me')) {
            // leave: closed, or the app in the background — its messages are notified again at once
            $request->boolean('leave') ? ChatVersion::left($id, $me) : ChatVersion::viewing($id, $me);
        }

        return response()->json(['version' => ChatVersion::current($id)]);
    }

    /**
     * A voice appointment («موعد»): its date and time (appointment_at, to come) as its deadline, its next reminder
     * (24 hours before, else one hour before) as its alert. Edited at the same time ($was): its alert stays.
     * None asked (or not a voice note): nothing.
     */
    private function appointmentFields(Request $request, string $kind, ?string $was = null): array
    {
        if ($kind !== 'voice' || !$request->filled('appointment_at')) {
            return [];
        }
        $at = Carbon::parse($request->validate(
            ['appointment_at' => 'date'],
            ['appointment_at.date' => 'حدد تاريخ الموعد ووقته'],
        )['appointment_at']);
        if ($was === $at->format('Y-m-d H:i')) {
            return [];
        }
        $now = TaskSchedule::localNow();
        abort_if($at->lte($now), response()->json(['message' => 'موعد فات وقته', 'errors' => ['appointment_at' => ['موعد فات وقته']]], 422));

        return [
            'source_ref' => Task::VOICE_APPOINTMENT,
            'due_at' => $at->format('Y-m-d H:i:s'),
            'event_label' => $at->format('Y/m/d · H:i'),
            'alert_at' => \App\Models\Coverage::nextReminder($at, $now)->format('Y-m-d H:i:s'),
            'pushed_at' => null,
        ];
    }

    /** $scheduled: an appointment's fields; $noDeadline: a task with no deadline of its own (an appointment's, urgent, voice) */
    private function validated(Request $request, bool $scheduled, bool $noDeadline = false): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:1000',
            'details' => 'nullable|string|max:5000',
            'kind' => 'required|in:' . implode(',', Task::KINDS),
            'nature' => 'required|in:' . implode(',', Task::NATURES),
            'assignee_id' => 'required|integer|exists:users,id',
            'due_at' => $scheduled || $noDeadline || in_array($request->input('kind'), Task::NO_DEADLINE, true) ? 'prohibited' : 'nullable|date',
            // event: with every new event; periodic: daily / weekly / monthly; once: a programme on its date;
            // single: an appointment done one time, on its date (both make one task)
            'schedule' => $scheduled ? 'required|in:event,periodic,once,single' : 'prohibited',
            'once_at' => $scheduled ? 'required_if:schedule,once,single|nullable|date' : 'prohibited',
            'event_type' => $scheduled ? 'required_if:schedule,event|nullable|in:' . implode(',', Task::EVENTS) : 'prohibited',
            'repeat' => $scheduled ? 'required_if:schedule,periodic|nullable|in:daily,weekly,monthly' : 'prohibited',
            // A daily one has no day
            'repeat_day' => $scheduled ? 'required_if:repeat,weekly,monthly|nullable|integer|min:1|max:31' : 'prohibited',
            'alert_offset' => $scheduled ? 'required|integer|between:-525600,525600' : 'prohibited',
            'due_offset' => $scheduled ? 'required|integer|between:-525600,525600|gte:alert_offset' : 'prohibited',
        ], [
            'title.required' => 'اكتب المهمة',
            'assignee_id.required' => 'اختر المكلّف',
            'assignee_id.exists' => 'اختر المكلّف',
            'kind.required' => 'اختر النوع',
            'nature.required' => 'اختر طبيعة المهمة',
            'schedule.required' => 'اختر: مرتبطة بحدث، دورية، البرنامج أو موعد',
            'schedule.in' => 'نوع الموعد غير معروف',
            'repeat.in' => 'التكرار غير معروف',
            'once_at.required_if' => 'حدد التاريخ',
            'event_type.required_if' => 'اختر الحدث',
            'repeat.required_if' => 'اختر التكرار',
            'repeat_day.required_if' => 'اختر اليوم',
            'alert_offset.required' => 'حدد موعد التنبيه',
            'due_offset.required' => 'حدد آخر أجل',
            'due_offset.gte' => 'آخر أجل يكون بعد التنبيه',
            '*.prohibited' => 'هذا الحقل لا يخص هذا النوع',
        ]);

        if ($scheduled && $data['schedule'] === 'periodic') {
            if ($data['repeat'] === 'weekly' && $data['repeat_day'] > 7) {
                abort(response()->json(['message' => 'اختر يوماً من الأسبوع', 'errors' => ['repeat_day' => ['اختر يوماً من الأسبوع']]], 422));
            }
        }

        return $data;
    }

    private function templateFields(array $data): array
    {
        $schedule = $data['schedule'];

        return [
            'schedule' => $schedule,
            'event_type' => $schedule === 'event' ? $data['event_type'] : null,
            'repeat' => $schedule === 'periodic' ? $data['repeat'] : null,
            'repeat_day' => $schedule === 'periodic' && $data['repeat'] !== 'daily' ? $data['repeat_day'] : null,
            // A programme: its date and time (the alert and deadline are counted from it)
            'once_at' => in_array($schedule, Task::DATED, true) ? $data['once_at'] : null,
            'alert_offset' => $data['alert_offset'],
            'due_offset' => $data['due_offset'],
        ];
    }

    /** The home page's tasks (tasks.*) or the appointments page (appointments.*) */
    /** Added by this member, for them alone */
    private function isOwn(Task $task, Request $request): bool
    {
        $me = (int) $request->user()?->id;

        return $me && (int) $task->created_by === $me && $task->memberIds() === [$me];
    }

    /**
     * The right, or without it one's own: a task (an appointment) added by this member for them alone, given (still)
     * to them alone ($members: who it is given to now)
     */
    private function allowOrOwn(Request $request, string $action, string $module, ?Task $task, ?array $members = null): void
    {
        if (RolePermissions::can($request->user(), $module, $action)) {
            return;
        }
        $me = (int) $request->user()->id;
        $alone = fn (array $ids) => array_values(array_unique(array_map('intval', $ids))) === [$me];
        abort_unless(($task === null || $this->isOwn($task, $request)) && ($members === null || $alone($members)), 403, 'ليست لديك صلاحية');
    }

    private function allow(Request $request, string $action, string $module = 'tasks'): void
    {
        abort_unless(RolePermissions::can($request->user(), $module, $action), 403, 'ليست لديك صلاحية');
    }

    /** A timestamp in the club's time */
    private function local($time): ?string
    {
        return $time ? Carbon::parse($time)->setTimezone('Africa/Algiers')->format('Y-m-d H:i') : null;
    }

    private function present(Task $t): array
    {
        $now = TaskSchedule::localNow();
        $last = $t->lastMessage;

        return [
            'id' => $t->id,
            'title' => $t->title,
            'details' => $t->details,
            // A voice note's recording (its link), to listen to
            'audio_url' => $t->audio_path,
            'kind' => $t->kind,
            'nature' => $t->nature,
            // «مهمة خاصة»: its members, who gave it and the leaders only
            'is_private' => (bool) $t->is_private,
            // A voice reminder: its author's, for them alone
            'is_reminder' => $t->kind === 'voice' && $t->source_ref !== Task::VOICE_APPOINTMENT && (bool) $t->is_private && $t->memberIds() === [(int) $t->created_by],
            // A voice appointment («موعد»): its date and time (its deadline), reminded 24 hours and one hour before
            'appointment' => $t->source_ref === Task::VOICE_APPOINTMENT,
            'status' => $t->status,
            // Not a status anyone picks: the deadline passed and it is not finished
            'overdue' => $t->isOpen() && $t->due_at !== null && $t->due_at->lt($now),
            'alert_at' => $t->alert_at?->format('Y-m-d H:i'),
            'due_at' => $t->due_at?->format('Y-m-d H:i'),
            'event_label' => $t->event_label,
            // Where it comes from: an event (match, training, travel, meeting), periodic, or given directly
            'source' => $this->sourceOf($t),
            // A coverage's appointment («تقويم التغطيات»): its alerts say «تغطية»
            'coverage' => str_starts_with((string) $t->source_ref, 'single:coverage:'),
            'template_id' => $t->template_id,
            // The event it was created for, to open it: a match / training session / meeting / trip, or the member (a birthday)
            'event' => $this->eventOf($t->source_ref),
            'assignee' => $this->assigneeOf($t),
            'assignees' => $this->membersOf($t),
            'created_by' => $t->creator?->name,
            'seen' => $t->assignee_seen_at !== null,
            'unread' => (int) ($t->unread ?? 0),
            'last_message' => $last ? [
                'body' => $last->body ?? ($last->audio_path ? '🎤 رسالة صوتية' : null),
                'status' => $last->status,
                'by' => $last->user?->name,
                'at' => $this->local($last->created_at),
            ] : null,
            'done_at' => $this->local($t->done_at),
            'created_at' => $this->local($t->created_at),
            // A leader: edited or deleted until then only (ms)
            'editable_until' => Leaders::editableUntil(request()->user(), $t->created_at),
            // Added by this member for themself alone (edited or deleted by them without the rights)
            'own' => $this->isOwn($t, request()),
        ];
    }

    /** «match:5» → match 5; «birthday:12:2026» → the member 12; a periodic day → none */
    /**
     * Where a task comes from: its appointment's event or «periodic», else what its reference names (an event, or a
     * dated appointment) — never anything else (a task whose appointment was deleted keeps only a date as reference)
     */
    private function sourceOf(Task $t): ?string
    {
        if ($t->template?->schedule === 'event') {
            return $t->template->event_type;
        }
        if ($t->template?->schedule === 'periodic') {
            return 'periodic';
        }
        $prefix = $t->source_ref ? strtok($t->source_ref, ':') : null;
        // «الشبكة البرامجية»: an activity that comes back every week
        if ($prefix === 'program') {
            return 'periodic';
        }

        return in_array($prefix, [...Task::EVENTS, ...Task::DATED], true) ? $prefix : null;
    }

    private function eventOf(?string $ref): ?array
    {
        $parts = explode(':', (string) $ref);

        return in_array($parts[0], Task::EVENTS, true) && ctype_digit($parts[1] ?? '') ? ['type' => $parts[0], 'id' => (int) $parts[1]] : null;
    }

    /** Its members, the first one first */
    private function membersOf(Task $t): array
    {
        $list = $t->relationLoaded('members') ? $t->members : $t->members()->get();
        $list = $list->sortBy(fn ($u) => (int) $u->id === (int) $t->assignee_id ? 0 : 1)->values();
        if ($list->isEmpty() && $t->assignee) {
            $list = collect([$t->assignee]);
        }

        return $list->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
    }

    /** Who does it: its first member's id, all of them named («أحمد، سارة») */
    private function assigneeOf(Task $t): ?array
    {
        $members = $this->membersOf($t);

        if (!$members) {
            return null;
        }
        // Given to every member (more than one): «الكل», not the whole list
        $all = count($members) > 1 && count($members) >= $this->membersCount();

        return ['id' => $members[0]['id'], 'name' => $all ? 'الكل' : implode('، ', array_column($members, 'name'))];
    }

    /** How many members a task can be given to (as /tasks/users lists them), counted once */
    private ?int $membersCount = null;

    private function membersCount(): int
    {
        return $this->membersCount ??= \App\Models\User::query()->count();
    }

    private function presentTemplate(Task $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'details' => $t->details,
            'nature' => $t->nature,
            'schedule' => $t->schedule,
            'event_type' => $t->event_type,
            'repeat' => $t->repeat,
            'repeat_day' => $t->repeat_day,
            'once_at' => $t->once_at?->format('Y-m-d H:i'),
            'alert_offset' => $t->alert_offset,
            'due_offset' => $t->due_offset,
            'status' => $t->status,
            'assignee' => $this->assigneeOf($t),
            'assignees' => $this->membersOf($t),
            'created_by' => $t->creator?->name,
            'tasks_count' => (int) ($t->tasks_count ?? 0),
            'created_at' => $this->local($t->created_at),
            // A leader: edited or deleted until then only (ms)
            'editable_until' => Leaders::editableUntil(request()->user(), $t->created_at),
            // Added by this member for themself alone (edited or deleted by them without the rights)
            'own' => $this->isOwn($t, request()),
        ];
    }
}
