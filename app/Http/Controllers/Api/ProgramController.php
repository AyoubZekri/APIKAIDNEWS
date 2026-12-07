<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProgramEntry;
use App\Models\ProgramOccurrence;
use App\Models\ProgramParked;
use App\Models\ProgramSlot;
use App\Models\User;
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
        $date = Carbon::parse($request->validate(['date' => 'required|date'])['date']);
        $from = $date->copy()->subDays(($date->dayOfWeek + 1) % 7)->startOfDay();
        $to = $from->copy()->addDays(6);
        $me = $request->user();
        $all = RolePermissions::can($me, 'program', 'view');
        TaskSchedule::generateDue();

        $members = User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->when(!$all, fn ($q) => $q->whereKey($me->id))
            ->orderBy('id')
            ->get(['id', 'first_name', 'last_name', 'position', 'photo']);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => TaskSchedule::localNow()->toDateString(),
            'all' => $all,
            'slots' => $this->slots(),
            'members' => $members->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'photo' => $u->photo,
            ]),
            'entries' => $this->between($from, $to, $all ? null : $me->id),
            // The cancelled activities, in the tray at the bottom (the team's page only)
            'parked' => $all ? ProgramParked::with('user:id,first_name,last_name')->latest('updated_at')->latest('id')->get()->map(fn ($p) => $this->presentParked($p)) : [],
        ]);
    }

    /** One's own activities of a day (the publishing reminders) */
    public function mine(Request $request)
    {
        $date = Carbon::parse($request->validate(['date' => 'nullable|date'])['date'] ?? TaskSchedule::localNow()->toDateString())->startOfDay();

        return response()->json([
            'date' => $date->toDateString(),
            'slots' => $this->slots(),
            'entries' => $this->between($date, $date, $request->user()->id),
        ]);
    }

    /** A new weekly activity: from its day on, every week */
    public function storeEntry(Request $request)
    {
        $this->allow($request, 'add');
        $data = $this->validatedEntry($request);
        $entry = DB::transaction(function () use ($data, $request) {
            $entry = ProgramEntry::create($data + ['type' => 'other', 'created_by' => $request->user()->id]);
            ProgramTasks::ensureAhead($entry->load('occurrences'));

            return $entry;
        });
        $this->notify($entry, 'نشاط جديد في الشبكة البرامجية', $entry->date, $request);

        return response()->json(['data' => $this->present($entry->fresh(), $entry->date)], 201);
    }

    /**
     * Edited, moved (another member / slot / day) or stretched over more slots: every week. «occurrence» is the day it
     * was seen on; moved to another «date», all its days move by as many days.
     */
    public function updateEntry(Request $request)
    {
        $this->allow($request, 'edit');
        $entry = ProgramEntry::findOrFail($request->validate(['id' => 'required|integer'])['id']);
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
            if ($before !== $entry->user_id) {
                Push::send($before, 'نُقل نشاطك إلى عضو آخر', $entry->name(), ['link' => '/program'], request()->user()->id);
            }
        });
        $this->notify($entry->fresh(), 'تغيّر نشاط في الشبكة البرامجية', $seen->copy()->addDays($shift), $request);

        return response()->json(['data' => $this->present($entry->fresh(), $seen->copy()->addDays($shift))]);
    }

    /**
     * Deleted on the day seen only («one»), for that week («week»: from the day seen to «until», the week's last day),
     * or for good from that day on («all»: the weeks before are kept). «park»: kept in the tray at the bottom, to be
     * dragged back into the grid.
     */
    public function destroyEntry(Request $request)
    {
        $this->allow($request, 'delete');
        $data = $request->validate([
            'id' => 'required|integer',
            'date' => 'nullable|date',
            'scope' => 'nullable|in:one,week,all',
            'until' => 'nullable|date|after_or_equal:date',
            'park' => 'sometimes|boolean',
        ]);
        $entry = ProgramEntry::findOrFail($data['id']);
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
        $entry = DB::transaction(function () use ($parked, $data, $request) {
            $entry = ProgramEntry::create([
                'date' => $data['date'], 'until' => $parked->scope === 'week' ? $data['date'] : null,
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
        $this->allow($request, 'slots');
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
        DB::transaction(function () use ($data) {
            $kept = [];
            foreach (array_values($data['slots']) as $i => $s) {
                $slot = !empty($s['id']) ? ProgramSlot::find($s['id']) : null;
                $fields = ['label' => $s['start_time'], 'start_time' => $s['start_time'], 'end_time' => $s['end_time'], 'position' => $i];
                $slot ? $slot->update($fields) : $slot = ProgramSlot::create($fields);
                $kept[] = $slot->id;
            }
            ProgramEntry::whereNotIn('slot_id', $kept)->get()->each(fn (ProgramEntry $e) => ProgramTasks::forgetFrom($e));
            ProgramSlot::whereNotIn('id', $kept)->delete();
            // The activities' tasks follow the new times
            ProgramEntry::whereIn('slot_id', $kept)
                ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', TaskSchedule::localNow()->toDateString()))
                ->get()->each(fn (ProgramEntry $e) => ProgramTasks::resync($e));
        });

        return response()->json(['slots' => $this->slots()]);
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
            // The add window asks only for the title (its type: «other»)
            'type' => 'sometimes|in:' . implode(',', ProgramEntry::TYPES),
            'title' => "{$req}|string|max:150",
            // Its task: the alert (minutes from the activity's start, up to a month before) and its nature
            'alert_offset' => 'sometimes|integer|between:-43200,1440',
            'nature' => 'sometimes|in:internal,external,call',
        ], [
            'user_id.required' => 'اختر العضو',
            'slot_id.required' => 'اختر الفترة',
            'title.required' => 'اكتب عنوان النشاط',
        ]);
    }

    private function slots()
    {
        return ProgramSlot::orderBy('position')->orderBy('id')->get(['id', 'label', 'start_time', 'end_time']);
    }

    /**
     * The activities happening from $from to $to (a week, or a day): each weekly one on its day there, unless deleted
     * for that time; with that day's task status.
     */
    private function between(Carbon $from, Carbon $to, ?int $userId)
    {
        $entries = ProgramEntry::query()
            ->where('date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', $from->toDateString()))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->with(['occurrences' => fn ($q) => $q->whereBetween('date', [$from->toDateString(), $to->toDateString()])->with('task:id,status')])
            ->orderBy('id')->get();

        $list = [];
        foreach ($entries as $e) {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if (!$e->runsOn($day)) {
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
        ];
    }
}
