<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProgramEntry;
use App\Models\ProgramOccurrence;
use App\Models\ProgramParked;
use App\Models\ProgramSeason;
use App\Models\ProgramTemplate;
use App\Models\ProgramSlot;
use App\Models\Task;
use App\Models\User;
use App\Services\Leaders;
use App\Services\ProgramTasks;
use App\Services\Push;
use App\Services\RolePermissions;
use App\Services\TaskSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «الشبكة البرامجية»: the week (Saturday → Friday) of each member's activities in the day's time slots.
 * With «program.view» the whole team; without it, one's own day only.
 */
class ProgramController extends Controller
{
    /**
     * The week of the day asked (from its Saturday): the slots, the members, the activities — each weekly one on its
     * day of this week (unless deleted for that time).
     */
    public function week(Request $request)
    {
        $asked = $request->validate(['date' => 'required|date', 'template_id' => 'nullable|integer|exists:program_templates,id']);
        $template = !empty($asked['template_id']) ? ProgramTemplate::find($asked['template_id']) : null;
        if ($template) {
            $this->allow($request, 'templates');
        }
        // A template: its model week (2000-01-01, a Saturday, to the Friday after)
        $date = $template ? Carbon::parse(self::MODEL_WEEK) : Carbon::parse($asked['date']);
        $from = $date->copy()->subDays(($date->dayOfWeek + 1) % 7)->startOfDay();
        $to = $from->copy()->addDays(6);
        $me = $request->user();
        $all = $template ? true : RolePermissions::can($me, 'program', 'view');
        TaskSchedule::generateDue();

        $members = User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->when(!$all, fn ($q) => $q->whereKey($me->id))
            // A leader's row: theirs alone
            ->whereNotIn('id', Leaders::hiddenFor($me))
            // As arranged on the page; the ones never placed last
            ->orderByRaw('program_order is null')->orderBy('program_order')->orderBy('id')
            ->get(['id', 'first_name', 'last_name', 'position', 'photo']);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => TaskSchedule::localNow()->toDateString(),
            'all' => $all,
            'slots' => $this->slots($template?->id),
            'members' => $members->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'photo' => $u->photo,
            ]),
            'entries' => $this->between($from, $to, $all ? null : $me->id, $template?->id),
            // The cancelled activities, in the tray at the bottom (the team's page only)
            'parked' => $all && !$template ? ProgramParked::with('user:id,first_name,last_name')
                ->where(fn ($q) => $q->whereNull('user_id')->orWhereNotIn('user_id', Leaders::hiddenFor($me)))->latest('updated_at')->latest('id')->get()->map(fn ($p) => $this->presentParked($p)) : [],
            // The template edited (its model week), or the seasons of these days (each with its template's slots)
            'template' => $template ? ['id' => $template->id, 'name' => $template->name, 'color' => $template->color] : null,
            'seasons' => $template ? [] : ProgramSeason::with('template')
                ->where('from_date', '<=', $to->toDateString())->where('to_date', '>=', $from->toDateString())
                ->get()->map(fn (ProgramSeason $s) => self::presentSeason($s) + ['slots' => $this->slots($s->template_id)]),
        ]);
    }

    /**
     * The members' order down the grid's side, the same for everyone. The members this one does not see (a leader)
     * keep their place.
     */
    public function orderMembers(Request $request)
    {
        // From either grid: «الشبكة البرامجية» or «التغطيات»
        $may = fn (string $grid) => RolePermissions::can($request->user(), $grid, 'view') && RolePermissions::can($request->user(), $grid, 'edit');
        abort_unless($may('program') || $may('coverages'), 403, 'ليست لديك صلاحية');
        $asked = $request->validate(['ids' => 'required|array|min:1|max:1000', 'ids.*' => 'integer|distinct'])['ids'];
        DB::transaction(function () use ($asked, $request) {
            $now = DB::table('users')->orderByRaw('program_order is null')->orderBy('program_order')->orderBy('id')
                ->lockForUpdate()->pluck('program_order', 'id');
            $current = $now->keys()->all();
            $moved = array_values(array_diff(array_intersect($asked, $current), Leaders::hiddenFor($request->user())));
            $next = $moved;
            foreach ($current as $i => $id) {
                $id = in_array($id, $moved, true) ? array_shift($next) : $id;
                if ($now[$id] !== $i + 1) {
                    DB::table('users')->where('id', $id)->update(['program_order' => $i + 1]);
                }
            }
        });

        return response()->json(['message' => 'تم الترتيب']);
    }

    /**
     * What a member did in the program, by the activities' type: their activities' tasks done, out of those whose time
     * has come (a cancelled or deleted one is not counted). «from» / «to»: the days counted (none: always).
     */
    public function services(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $me = $request->user();
        $id = (int) $data['user_id'];
        if ($id !== (int) $me->id) {
            $this->allow($request, 'view');
        }
        abort_if(in_array($id, Leaders::hiddenFor($me), true), 404);

        $tasks = Task::where('source_ref', 'like', 'program:%')->where('is_template', false)
            ->where(fn ($q) => $q->where('assignee_id', $id)->orWhereHas('members', fn ($m) => $m->where('users.id', $id)))
            ->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('status', 'done')->orWhere('due_at', '<=', TaskSchedule::localNow()->format('Y-m-d H:i:s')))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('due_at', '>=', "{$d} 00:00:00"))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('due_at', '<=', "{$d} 23:59:59"))
            ->get(['id', 'title', 'status', 'source_ref']);
        $entryOf = fn (Task $t) => (int) substr($t->source_ref, strlen('program:'));
        $types = ProgramEntry::whereIn('id', $tasks->map($entryOf)->unique())->pluck('type', 'id');

        $counts = [];
        foreach ($tasks as $t) {
            // Its activity since deleted: the type its task is named by
            $type = $types[$entryOf($t)] ?? ProgramEntry::typeOfName($t->title);
            $counts[$type] ??= ['type' => $type, 'done' => 0, 'total' => 0];
            $counts[$type]['total']++;
            $counts[$type]['done'] += $t->status === 'done' ? 1 : 0;
        }
        // The most done first; the ones without a type last
        usort($counts, fn ($a, $b) => [$a['type'] === 'other', $b['done'], $b['total']] <=> [$b['type'] === 'other', $a['done'], $a['total']]);

        return response()->json(['done' => array_sum(array_column($counts, 'done')), 'total' => $tasks->count(), 'types' => $counts]);
    }

    /** One's own activities of a day (the publishing reminders) */
    public function mine(Request $request)
    {
        $date = Carbon::parse($request->validate(['date' => 'nullable|date'])['date'] ?? TaskSchedule::localNow()->toDateString())->startOfDay();

        return response()->json([
            'date' => $date->toDateString(),
            // A day of a season: its template's slots
            'slots' => $this->slots(ProgramSeason::ofDay($date)?->template_id),
            'entries' => $this->between($date, $date, $request->user()->id),
        ]);
    }

    /** A new weekly activity: from its day on, every week */
    public function storeEntry(Request $request)
    {
        $templateId = $request->validate(['template_id' => 'nullable|integer|exists:program_templates,id'])['template_id'] ?? null;
        $this->allow($request, $templateId ? 'templates' : 'add');
        $data = $this->validatedEntry($request);
        if ($templateId) {
            // A template's activity: on its day of the model week, every week (no task, nobody told)
            $data['template_id'] = $templateId;
            $data['date'] = $this->modelDay(Carbon::parse($data['date']))->toDateString();
            $data['until'] = null;
        } elseif ($season = ProgramSeason::ofDay($data['date'])) {
            // On a day of a season: that season's, until its end
            $data['season_id'] = $season->id;
            $data['until'] = $season->to_date->toDateString();
        }
        $entry = DB::transaction(function () use ($data, $request) {
            $entry = ProgramEntry::create($data + ['type' => 'other', 'created_by' => $request->user()->id]);
            ProgramTasks::ensureAhead($entry->load('occurrences'));

            return $entry;
        });
        if (!$templateId) {
            $this->notify($entry, 'نشاط جديد في الشبكة البرامجية', $entry->date, $request);
        }

        return response()->json(['data' => $this->present($entry->fresh(), $entry->date)], 201);
    }

    /**
     * Edited, moved (another member / slot / day) or stretched over more slots: every week. «occurrence» is the day it
     * was seen on; moved to another «date», all its days move by as many days.
     */
    public function updateEntry(Request $request)
    {
        $entry = $this->visible(ProgramEntry::findOrFail($request->validate(['id' => 'required|integer'])['id']), $request);
        $this->allow($request, $entry->template_id ? 'templates' : 'edit');
        Leaders::guardEdit($request->user(), $entry->created_at);
        $seen = Carbon::parse($request->validate(['occurrence' => 'nullable|date'])['occurrence'] ?? $entry->date->toDateString())->startOfDay();
        $data = $this->validatedEntry($request, true);
        $shift = isset($data['date']) ? (int) $seen->diffInDays(Carbon::parse($data['date'])->startOfDay(), false) : 0;
        unset($data['date']);

        DB::transaction(function () use ($entry, $data, $shift) {
            if ($shift !== 0) {
                $data['date'] = $entry->date->copy()->addDays($shift)->toDateString();
                if ($entry->until) {
                    $data['until'] = $entry->until->copy()->addDays($shift)->toDateString();
                }
                // Its own days move with it (one by one, from the far end: never two on one day)
                $entry->occurrences()->orderBy('date', $shift > 0 ? 'desc' : 'asc')->get()
                    ->each(fn (ProgramOccurrence $o) => $o->update(['date' => $o->date->copy()->addDays($shift)->toDateString()]));
            }
            $before = $entry->user_id;
            $entry->update($data);
            ProgramTasks::resync($entry->fresh());
            // Given to another member: the one who had it is told too
            if ($before !== $entry->user_id && !$entry->template_id) {
                Push::send($before, 'نُقل نشاطك إلى عضو آخر', $entry->name(), ['link' => '/program'], request()->user()->id);
            }
        });
        if (!$entry->template_id) {
            $this->notify($entry->fresh(), 'تغيّر نشاط في الشبكة البرامجية', $seen->copy()->addDays($shift), $request);
        }

        return response()->json(['data' => $this->present($entry->fresh(), $seen->copy()->addDays($shift))]);
    }

    /**
     * Deleted on the day seen only («one»), for that week («week»: from the day seen to «until», the week's last day),
     * or for good from that day on («all»: the weeks before are kept). «park»: kept in the tray at the bottom, to be
     * dragged back into the grid.
     */
    public function destroyEntry(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'date' => 'nullable|date',
            'scope' => 'nullable|in:one,week,all',
            'until' => 'nullable|date|after_or_equal:date',
            'park' => 'sometimes|boolean',
        ]);
        $entry = $this->visible(ProgramEntry::findOrFail($data['id']), $request);
        Leaders::guardEdit($request->user(), $entry->created_at);
        // A template's activity: out of its model week altogether
        if ($entry->template_id) {
            $this->allow($request, 'templates');
            $entry->delete();

            return response()->json(['message' => 'تم الحذف', 'parked' => null]);
        }
        $this->allow($request, 'delete');
        $day = Carbon::parse($data['date'] ?? $entry->date->toDateString())->startOfDay();
        $scope = $data['scope'] ?? 'all';
        $until = $scope === 'week' ? Carbon::parse($data['until'] ?? $day->copy()->addDays(6)->toDateString())->startOfDay() : null;
        // At most a month's week (a little more than a week)
        if ($until && $until->gt($day->copy()->addDays(10))) {
            $until = $day->copy()->addDays(10);
        }
        $this->notify($entry, match ($scope) { 'one' => 'أُلغي نشاط هذا اليوم', 'week' => 'أُلغي نشاط هذا الأسبوع', default => 'حُذف نشاط من الشبكة البرامجية' }, $day, $request);

        $parked = !empty($data['park']) ? $this->park($entry, $scope, $day, $until, $request) : null;

        DB::transaction(function () use ($entry, $day, $scope, $until) {
            // That week: each of its days from the day seen, skipped
            if ($scope === 'week') {
                for ($d = $day->copy(); $d->lte($until); $d->addDay()) {
                    if ($entry->runsOn($d)) {
                        ProgramTasks::forgetDay($entry, $d->copy());
                        ProgramOccurrence::updateOrCreate(['entry_id' => $entry->id, 'date' => $d->toDateString()], ['skipped' => true]);
                    }
                }

                return;
            }
            if ($scope === 'one') {
                ProgramTasks::forgetDay($entry, $day);
                ProgramOccurrence::updateOrCreate(['entry_id' => $entry->id, 'date' => $day->toDateString()], ['skipped' => true]);

                return;
            }
            if ($day->lte($entry->date)) {
                ProgramTasks::forgetFrom($entry);
                $entry->delete();

                return;
            }
            ProgramTasks::forgetFrom($entry, $day);
            $entry->occurrences()->whereDate('date', '>=', $day->toDateString())->delete();
            $entry->update(['until' => $day->copy()->subDay()->toDateString()]);
        });

        return response()->json(['message' => 'تم الحذف', 'parked' => $parked ? $this->presentParked($parked->load('user:id,first_name,last_name')) : null]);
    }

    /**
     * A cancelled activity dragged back into the grid: on the day shown, the member and time it was dropped on. One
     * cancelled for the week comes back that day only; one cancelled for good, every week from that day on. It stays
     * in the tray (to be placed again), until thrown away.
     */
    public function restoreParked(Request $request)
    {
        $this->allow($request, 'add');
        $data = $request->validate([
            'id' => 'required|integer',
            'date' => 'required|date',
            'user_id' => 'required|integer|exists:users,id',
            'slot_id' => 'required|integer|exists:program_slots,id',
            'span' => 'sometimes|integer|min:1|max:24',
        ]);
        $parked = ProgramParked::findOrFail($data['id']);
        // On a day of a season: that season's (for good: until its end)
        $season = ProgramSeason::ofDay($data['date']);
        $entry = DB::transaction(function () use ($parked, $data, $request, $season) {
            $entry = ProgramEntry::create([
                'season_id' => $season?->id,
                'date' => $data['date'], 'until' => $parked->scope === 'week' ? $data['date'] : $season?->to_date->toDateString(),
                'user_id' => $data['user_id'], 'slot_id' => $data['slot_id'], 'span' => $data['span'] ?? $parked->span,
                'type' => $parked->type ?: 'other', 'title' => $parked->title, 'alert_offset' => $parked->alert_offset,
                'nature' => $parked->nature, 'created_by' => $request->user()->id,
            ]);
            ProgramTasks::ensureAhead($entry->load('occurrences'));

            return $entry;
        });
        $this->notify($entry, 'نشاط جديد في الشبكة البرامجية', $entry->date, $request);

        return response()->json(['data' => $this->present($entry->fresh(), $entry->date)], 201);
    }

    /** A cancelled activity thrown away from the tray */
    public function discardParked(Request $request)
    {
        $this->allow($request, 'delete');
        ProgramParked::whereKey($request->validate(['id' => 'required|integer'])['id'])->delete();

        return response()->json(['message' => 'تم الحذف']);
    }

    /**
     * Kept in the tray: an activity of the same name cancelled again — whatever its member, time or day — is not listed
     * twice; the one already there takes the new cancellation (its member and time too; for good, once cancelled for
     * good) and comes back to the top.
     */
    private function park(ProgramEntry $entry, string $scope, Carbon $day, ?Carbon $until, Request $request): ProgramParked
    {
        $fields = [
            'span' => $entry->span, 'alert_offset' => $entry->alert_offset ?? -60, 'nature' => $entry->nature ?? 'internal',
            'from_date' => $day->toDateString(), 'until_date' => ($until ?? ($scope === 'one' ? $day : null))?->toDateString(),
            'created_by' => $request->user()->id, 'user_id' => $entry->user_id, 'slot_id' => $entry->slot_id,
        ];
        $same = ProgramParked::where('type', $entry->type)->where('title', $entry->title)->latest('id')->first();
        if ($same) {
            $wholly = $scope === 'all' || $same->scope === 'all';
            $same->fill($fields + ['scope' => $wholly ? 'all' : 'week']);
            if ($wholly) {
                $same->until_date = null;
            }
            $same->touch();

            return $same;
        }

        return ProgramParked::create($fields + [
            'type' => $entry->type, 'title' => $entry->title,
            'scope' => $scope === 'all' ? 'all' : 'week',
        ]);
    }

    private function presentParked(ProgramParked $p): array
    {
        return [
            'id' => $p->id, 'user_id' => $p->user_id, 'user_name' => $p->user?->name, 'slot_id' => $p->slot_id,
            'span' => $p->span, 'type' => $p->type, 'title' => $p->title, 'alert_offset' => $p->alert_offset,
            'nature' => $p->nature, 'scope' => $p->scope, 'from_date' => $p->from_date?->toDateString(),
            'until_date' => $p->until_date?->toDateString(),
        ];
    }

    /** The day's slots, as listed (each kept by its id, new ones added, missing ones removed with their activities) */
    public function saveSlots(Request $request)
    {
        // A template's slots (its own times: Ramadan's…), or the usual grid's
        $group = $request->validate(['template_id' => 'nullable|integer|exists:program_templates,id'])['template_id'] ?? null;
        $this->allow($request, $group ? 'templates' : 'slots');
        $data = $request->validate([
            'slots' => 'required|array|min:1|max:24',
            'slots.*.id' => 'nullable|integer',
            // A slot is its start and end only (its name: its start)
            'slots.*.label' => 'nullable|string|max:20',
            'slots.*.start_time' => 'required|date_format:H:i',
            'slots.*.end_time' => 'required|date_format:H:i',
        ], [
            'slots.required' => 'أضف فترة واحدة على الأقل',
            'slots.*.start_time.date_format' => 'وقت البداية غير صحيح',
            'slots.*.end_time.date_format' => 'وقت النهاية غير صحيح',
        ]);
        foreach ($data['slots'] as $s) {
            if ($s['end_time'] <= $s['start_time']) {
                return response()->json(['message' => "الفترة {$s['start_time']}: النهاية بعد البداية"], 422);
            }
        }
        DB::transaction(function () use ($data, $group) {
            $kept = [];
            foreach (array_values($data['slots']) as $i => $s) {
                $slot = !empty($s['id']) ? ProgramSlot::where('template_id', $group)->find($s['id']) : null;
                $fields = ['label' => $s['start_time'], 'start_time' => $s['start_time'], 'end_time' => $s['end_time'], 'position' => $i];
                $slot ? $slot->update($fields) : $slot = ProgramSlot::create($fields + ['template_id' => $group]);
                $kept[] = $slot->id;
            }
            // This group's slots taken away: their activities (and those activities' coming tasks) go
            $gone = ProgramSlot::where('template_id', $group)->whereNotIn('id', $kept)->pluck('id');
            ProgramEntry::whereIn('slot_id', $gone)->get()->each(fn (ProgramEntry $e) => ProgramTasks::forgetFrom($e));
            ProgramSlot::whereIn('id', $gone)->delete();
            // The activities' tasks follow the new times
            ProgramEntry::whereIn('slot_id', $kept)
                ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', TaskSchedule::localNow()->toDateString()))
                ->get()->each(fn (ProgramEntry $e) => ProgramTasks::resync($e));
        });

        return response()->json(['slots' => $this->slots($group)]);
    }

    // ── Helpers ──

    private const DAY_NAMES = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    /** Its member is told (not who did it): «تصوير الموجز · الاثنين 07/12 · 10:30» */
    private function notify(ProgramEntry $entry, string $title, \Carbon\CarbonInterface $day, Request $request): void
    {
        [$start] = ProgramTasks::times($entry, Carbon::parse($day->toDateString()));
        $when = self::DAY_NAMES[$day->dayOfWeek] . ' ' . $day->format('d/m') . ' · ' . $start->format('H:i');
        Push::send($entry->user_id, $title, $entry->name() . ' · ' . $when, ['link' => '/program?date=' . $day->toDateString()], $request->user()->id);
    }


    /** A leader's activity: as if it did not exist, for anyone but them */
    private function visible(ProgramEntry $entry, Request $request): ProgramEntry
    {
        abort_if(in_array((int) $entry->user_id, Leaders::hiddenFor($request->user()), true), 404);

        return $entry;
    }

    private function allow(Request $request, string $action): void
    {
        abort_unless(RolePermissions::can($request->user(), 'program', $action), 403, 'ليست لديك صلاحية');
    }

    private function validatedEntry(Request $request, bool $editing = false): array
    {
        $req = $editing ? 'sometimes|required' : 'required';

        return $request->validate([
            'date' => "{$req}|date",
            'user_id' => "{$req}|integer|exists:users,id",
            'slot_id' => "{$req}|integer|exists:program_slots,id",
            'span' => 'sometimes|integer|min:1|max:24',
            // Not sent: «other» (no type)
            'type' => 'sometimes|in:' . implode(',', array_keys(ProgramEntry::TYPE_LABELS)),
            // Optional: named by its type then
            'title' => ($editing ? 'sometimes' : 'required_without:type') . '|nullable|string|max:150',
            // Its task: the alert (minutes from the activity's start, up to a month before) and its nature
            'alert_offset' => 'sometimes|integer|between:-43200,1440',
            'nature' => 'sometimes|in:internal,external,call',
        ], [
            'user_id.required' => 'اختر العضو',
            'slot_id.required' => 'اختر الفترة',
            'title.required_without' => 'اكتب عنوان النشاط',
        ]);
    }

    /** The model week of the templates: from Saturday 2000-01-01 */
    public const MODEL_WEEK = '2000-01-01';

    /** The model week's day of a date's weekday */
    private function modelDay(Carbon $day): Carbon
    {
        return Carbon::parse(self::MODEL_WEEK)->addDays(($day->dayOfWeek + 1) % 7);
    }

    /** A group's slots: the usual grid's (null), or a template's */
    private function slots(?int $group = null)
    {
        return ProgramSlot::where('template_id', $group)->orderBy('position')->orderBy('id')->get(['id', 'label', 'start_time', 'end_time']);
    }

    public static function presentSeason(ProgramSeason $s): array
    {
        return [
            'id' => $s->id, 'template_id' => $s->template_id, 'name' => $s->template?->name, 'color' => $s->template?->color,
            'from' => $s->from_date->toDateString(), 'to' => $s->to_date->toDateString(),
        ];
    }

    /**
     * The activities happening from $from to $to (a week, or a day): each weekly one on its day there, unless deleted
     * for that time; with that day's task status.
     */
    public function between(Carbon $from, Carbon $to, ?int $userId, ?int $templateId = null)
    {
        $entries = ProgramEntry::query()
            ->where('template_id', $templateId)
            // A leader's activities: theirs alone
            ->whereNotIn('user_id', Leaders::hiddenFor(request()->user()))
            ->where('date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', $from->toDateString()))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->with(['occurrences' => fn ($q) => $q->whereBetween('date', [$from->toDateString(), $to->toDateString()])->with('task:id,status')])
            ->orderBy('id')->get();

        $list = [];
        foreach ($entries as $e) {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                // A usual activity on a day of a season: hidden (the season's are shown then)
                if (!$e->runsOn($day) || ProgramTasks::hidden($e, $day)) {
                    continue;
                }
                $occ = $e->occurrences->first(fn ($o) => $o->date->toDateString() === $day->toDateString());
                if ($occ?->skipped) {
                    continue;
                }
                $list[] = $this->present($e, $day->copy(), $occ);
            }
        }

        return $list;
    }

    /** One day of an activity, as the page shows it */
    private function present(ProgramEntry $e, Carbon $day, ?ProgramOccurrence $occ = null): array
    {
        $occ ??= $e->occurrences()->whereDate('date', $day->toDateString())->with('task:id,status')->first();

        return [
            'id' => $e->id, 'date' => $day->toDateString(), 'user_id' => $e->user_id, 'slot_id' => $e->slot_id,
            'span' => $e->span, 'type' => $e->type, 'title' => $e->title,
            'alert_offset' => $e->alert_offset, 'nature' => $e->nature,
            'task_id' => $occ?->task_id, 'task_status' => $occ?->task?->status,
            // Its task deleted from the home page (the activity stays): no reminder for that day
            'task_deleted' => (bool) ($occ?->task_id && !$occ->task),
            'season_id' => $e->season_id,
            // A leader: moved, edited or deleted until then only (ms)
            'editable_until' => Leaders::editableUntil(request()->user(), $e->created_at),
        ];
    }
}
