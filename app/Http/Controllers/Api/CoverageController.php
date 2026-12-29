<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coverage;
use App\Models\ProgramSlot;
use App\Models\Task;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use App\Services\TaskSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * «تقويم التغطيات», as «الشبكة البرامجية»: the members down the side, the program's time slots across; a tap on a cell
 * adds a coverage there (its member and time are the cell's: only its poster and its name are written). Each coverage
 * is an appointment's task of its member on the home page — its name only, external, alerted two hours before (the
 * phone is told then, as every appointment). Permission «coverages»: view, add, edit, delete, evaluate (its state —
 * «تمّت» or «أُلغيت», its task following — and the note, each on its own).
 */
class CoverageController extends Controller
{
    /** The program's slots, read once (a coverage over several of them) */
    private $allSlots = null;

    /**
     * The days asked (a month's week, at most two months): the slots, the members, the coverages. Everyone may open
     * it: without «view», only the coverages one is given (and one's own row).
     */
    public function index(Request $request)
    {
        $all = RolePermissions::can($request->user(), 'coverages', 'view');
        $asked = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $from = Carbon::parse($asked['from'])->startOfDay();
        $to = Carbon::parse($asked['to'])->startOfDay();
        if ($from->diffInDays($to) > 62) {
            $to = $from->copy()->addDays(62);
        }
        $me = $request->user();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => TaskSchedule::localNow()->toDateString(),
            'slots' => $this->slots()->map(fn (ProgramSlot $s) => ['id' => $s->id, 'label' => $s->label, 'start_time' => $s->start_time, 'end_time' => $s->end_time])->values(),
            'members' => User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->whereNotIn('id', Leaders::hiddenFor($me))
                ->when(!$all, fn ($q) => $q->whereKey($me->id))
                // As arranged in «الشبكة البرامجية» (the same order here); the ones never placed last
                ->orderByRaw('program_order is null')->orderBy('program_order')->orderBy('id')
                ->get(['id', 'first_name', 'last_name', 'position', 'photo'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'photo' => $u->photo]),
            'data' => Coverage::with(['slot', 'doneBy:id,first_name,last_name', 'task:id,status'])
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->when(!$all, fn ($q) => $q->where('user_id', $me->id))
                ->orderBy('date')->orderBy('id')
                ->get()->map(fn (Coverage $c) => $this->present($c)),
        ]);
    }

    /** A new one in a cell: its day, member and slot (the cell's), its name, and its poster if any */
    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'add']]);
        $data = $this->validated($request);
        $coverage = Coverage::create([
            'title' => $data['title'],
            'date' => $data['date'],
            'user_id' => $data['user_id'],
            'slot_id' => $data['slot_id'],
            'span' => $data['span'] ?? 1,
            'created_by' => $request->user()->id,
        ]);
        if ($request->hasFile('poster')) {
            $coverage->update(['poster_path' => $this->keep($request->file('poster'), $coverage)]);
        }
        $this->syncTask($coverage);

        return response()->json(['data' => $this->present($coverage->fresh(['slot', 'task']))], 201);
    }

    /**
     * Its name and poster (a new one replaces it, «remove_poster» takes it away, nothing keeps it); moved to another
     * cell (dragged): its day, member, slot. Its task follows.
     */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'edit']]);
        $coverage = Coverage::findOrFail((int) $request->input('id'));
        // Anyone but a leader: only in the ten minutes after it was added
        Leaders::guardEdit($request->user(), $coverage->created_at);
        $data = $this->validated($request, $coverage);
        $coverage->update(array_intersect_key($data, array_flip(['title', 'date', 'user_id', 'slot_id', 'span'])));
        if ($request->hasFile('poster')) {
            $this->drop($coverage->poster_path);
            $coverage->update(['poster_path' => $this->keep($request->file('poster'), $coverage)]);
        } elseif ($request->boolean('remove_poster')) {
            $this->drop($coverage->poster_path);
            $coverage->update(['poster_path' => null]);
        }
        $this->syncTask($coverage->fresh());

        return response()->json(['data' => $this->present($coverage->fresh(['slot', 'task']))]);
    }

    /** Gone, with its task (unless already finished) and its poster */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'delete']]);
        $coverage = Coverage::findOrFail((int) $request->input('id'));
        Leaders::guardEdit($request->user(), $coverage->created_at);
        $task = $coverage->task;
        if ($task && $task->isOpen()) {
            $task->forceDelete();
        }
        $this->drop($coverage->poster_path);
        $coverage->delete();

        return response()->json(['ok' => true]);
    }

    /** Its evaluation, each part on its own: «status» (done, cancelled, or none again) and / or «note» */
    public function evaluate(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'evaluate']]);
        $data = $request->validate([
            'id' => 'required|integer',
            'status' => 'sometimes|nullable|in:' . implode(',', Coverage::STATES),
            'note' => 'sometimes|nullable|string|max:2000',
        ], ['note.max' => 'الملاحظة طويلة جداً']);
        $coverage = Coverage::findOrFail((int) $data['id']);
        if (array_key_exists('status', $data)) {
            $status = $data['status'] ?: null;
            $coverage->fill($status
                ? ['status' => $status, 'done_at' => TaskSchedule::localNow(), 'done_by' => $request->user()->id]
                : ['status' => null, 'done_at' => null, 'done_by' => null]);
            $this->taskStatus($coverage, $status);
        }
        if (array_key_exists('note', $data)) {
            $note = trim((string) $data['note']);
            $coverage->note = $note === '' ? null : $note;
        }
        $coverage->save();

        return response()->json(['data' => $this->present($coverage->fresh(['slot', 'task']))]);
    }

    /** A new one: everything; an edit: only what is sent (a move sends its cell, the form its name) */
    private function validated(Request $request, ?Coverage $editing = null): array
    {
        $need = $editing ? 'sometimes|required' : 'required';
        $slotIds = $this->slots()->pluck('id')->all();

        return $request->validate([
            'title' => "{$need}|string|max:200",
            'date' => "{$need}|date_format:Y-m-d",
            'user_id' => "{$need}|integer|exists:users,id",
            'slot_id' => "{$need}|integer|in:" . implode(',', $slotIds ?: [0]),
            // How many slots it covers, from its own on
            'span' => 'sometimes|integer|min:1|max:24',
            // A picture or a file (its announcement)
            'poster' => 'nullable|file|mimes:jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,ppt,pptx,txt|max:20480',
        ], [
            'title.required' => 'اكتب اسم النشاط',
            'slot_id.in' => 'الفترة غير موجودة',
            'user_id.exists' => 'العضو غير موجود',
            'poster.mimes' => 'الملف: صورة أو PDF أو Word أو Excel أو PowerPoint',
            'poster.max' => 'الملف كبير جداً (20 ميغا على الأكثر)',
        ]);
    }

    /** The program's usual time slots (not a template's) */
    private function slots()
    {
        return ProgramSlot::ofGroup(null);
    }

    /** Its start (its first slot's) and its end (its last slot's) on its day */
    private function times(Coverage $c): array
    {
        $d = $c->date->toDateString();
        $slot = $c->slot ?? $this->slots()->first();
        $last = $slot;
        if ($slot && ($c->span ?? 1) > 1) {
            $slots = $this->allSlots ??= $this->slots()->values();
            $i = $slots->search(fn (ProgramSlot $s) => $s->id === $slot->id);
            $last = $i === false ? $slot : $slots[min($i + $c->span - 1, $slots->count() - 1)];
        }

        return [Carbon::parse("{$d} " . ($slot?->start_time ?? '00:00')), Carbon::parse("{$d} " . ($last?->end_time ?? '23:59'))];
    }

    /**
     * Its member's appointment: its name only, external, reminded 24 hours and one hour before, due at its slot's end.
     * Made, or kept in step while unfinished (a finished one stays as it was).
     */
    private function syncTask(Coverage $c): void
    {
        $c->loadMissing('slot');
        [$start, $end] = $this->times($c);
        $fields = [
            'title' => $c->title,
            'assignee_id' => $c->user_id,
            'nature' => 'external',
            'event_label' => $start->format('Y/m/d') . ' · ' . $start->format('H:i') . '–' . $end->format('H:i'),
            'due_at' => $end->format('Y-m-d H:i:s'),
        ];
        // Its next reminder (24 hours before, else one hour before)
        $alertAt = Coverage::nextReminder($start, TaskSchedule::localNow())->format('Y-m-d H:i:s');
        $task = $c->task_id ? Task::find($c->task_id) : null;
        if ($task) {
            if ($task->isOpen()) {
                // Its time or member changed: reminded again, from its next reminder
                $moved = $task->event_label !== $fields['event_label'] || (int) $task->assignee_id !== (int) $c->user_id;
                $task->update($fields + ($moved ? ['alert_at' => $alertAt, 'pushed_at' => null] : []));
                $task->members()->sync([$c->user_id]);
            }

            return;
        }
        $task = Task::create($fields + [
            'alert_at' => $alertAt,
            'kind' => 'scheduled',
            'created_by' => $c->created_by,
            // A one-time appointment («موعد») on the home page
            'source_ref' => 'single:coverage:' . $c->id,
            'status' => 'new',
        ]);
        $task->members()->sync([$c->user_id]);
        $c->update(['task_id' => $task->id]);
    }

    /** Its state given to its task: done, cancelled, or open again («new») */
    private function taskStatus(Coverage $c, ?string $status): void
    {
        $task = $c->task_id ? Task::find($c->task_id) : null;
        if (!$task) {
            return;
        }
        $task->update($status === 'done'
            ? ['status' => 'done', 'done_at' => TaskSchedule::localNow()]
            : ['status' => $status ?? 'new', 'done_at' => null]);
    }

    /** The poster kept in public/uploads/coverages: its link */
    private function keep(UploadedFile $file, Coverage $coverage): string
    {
        $folder = public_path('uploads/coverages');
        if (!is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = 'coverage_' . $coverage->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/coverages/' . $name);
    }

    /** An old poster's file, gone (only ours, in uploads/coverages) */
    private function drop(?string $link): void
    {
        if (!$link || !str_contains($link, '/uploads/coverages/')) {
            return;
        }
        $file = public_path('uploads/coverages/' . basename(parse_url($link, PHP_URL_PATH) ?: ''));
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private function present(Coverage $c): array
    {
        [$start, $end] = $this->times($c);

        return [
            'id' => $c->id,
            'title' => $c->title,
            'date' => $c->date->toDateString(),
            'user_id' => $c->user_id,
            'slot_id' => $c->slot_id,
            'span' => $c->span ?? 1,
            'from' => $start->format('H:i'),
            'to' => $end->format('H:i'),
            'poster' => $c->poster_path,
            'status' => $c->status,
            'status_at' => $c->done_at?->format('Y-m-d H:i'),
            'status_by' => $c->doneBy?->name,
            'note' => $c->note,
            'task_id' => $c->task_id,
            'task_status' => $c->task?->status,
            // Until when it may still be edited or deleted (ms; null: always, a leader)
            'editable_until' => Leaders::editableUntil(request()->user(), $c->created_at),
        ];
    }
}
