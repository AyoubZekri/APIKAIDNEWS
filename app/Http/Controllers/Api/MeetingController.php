<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Meeting;
use App\Models\User;
use App\Services\Leaders;
use App\Services\Push;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «الاجتماعات»: a topic, a day and an hour, and its members. Everyone sees the ones they are in (or added); with
 * «view» all of them, but a leader's that one is not in. Its members are told on their phones when it is added, when
 * its day or hour changes, and when it is cancelled; the reminders before it are the alerts' (AlertRules::meetings).
 */
class MeetingController extends Controller
{
    private const WITH = ['members:id,first_name,last_name,photo,position'];

    public function index(Request $request)
    {
        $me = $request->user();
        $all = RolePermissions::can($me, 'meetings', 'view');
        $hidden = Leaders::hiddenFor($me);
        $writes = RolePermissions::canAny($me, [['meetings', 'add'], ['meetings', 'edit']]);

        $meetings = Meeting::with(self::WITH)
            ->where(fn ($q) => $q
                ->where('created_by', $me->id)
                ->orWhereHas('members', fn ($m) => $m->where('users.id', $me->id))
                ->when($all, fn ($o) => $o->orWhereDoesntHave('members', fn ($m) => $m->whereIn('users.id', $hidden))))
            ->orderByDesc('date')->orderByDesc('time')->limit(1000)->get();

        return response()->json([
            'data' => $meetings->map(fn (Meeting $m) => $this->present($m, $me)),
            // Who the form picks from (only for who adds or edits)
            'members' => $writes
                ? User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->orderBy('first_name')->orderBy('last_name')->get()
                    ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()
                : [],
        ]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['meetings', 'add']]);
        $data = $this->validated($request);

        $meeting = DB::transaction(function () use ($data, $me) {
            $meeting = Meeting::create(['topic' => $data['topic'], 'date' => $data['date'], 'time' => $data['time'], 'created_by' => $me->id]);
            $meeting->members()->sync($data['member_ids']);

            return $meeting;
        });
        $this->tell($meeting, $data['member_ids'], 'اجتماع جديد', $me);

        return response()->json(['data' => $this->present($meeting->load(self::WITH), $me)], 201);
    }

    public function update(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['meetings', 'edit']]);
        $meeting = $this->seen((int) $request->input('id'), $me);
        Leaders::guardEdit($me, $meeting->created_at);
        $data = $this->validated($request);
        $before = $meeting->whenText();

        $changes = DB::transaction(function () use ($meeting, $data) {
            $meeting->update(['topic' => $data['topic'], 'date' => $data['date'], 'time' => $data['time']]);

            return $meeting->members()->sync($data['member_ids']);
        });
        // The ones just added; the others only when its day or hour is no longer the same
        $this->tell($meeting, $changes['attached'], 'اجتماع جديد', $me);
        if ($meeting->whenText() !== $before) {
            $this->tell($meeting, array_diff($data['member_ids'], $changes['attached']), 'تغيّر موعد الاجتماع', $me);
        }

        return response()->json(['data' => $this->present($meeting->load(self::WITH), $me)]);
    }

    /** One or several; anyone but a leader: only those added in the last ten minutes. Answers which are gone */
    public function destroy(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['meetings', 'delete']]);
        $data = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);

        $gone = Meeting::with(self::WITH)->whereIn('id', $data['ids'])->get()
            ->filter(fn (Meeting $m) => $this->sees($m, $me) && Leaders::canEdit($me, $m->created_at))
            ->each(function (Meeting $m) use ($me) {
                $members = $m->members->modelKeys();
                $m->delete();
                $this->tell($m, $members, 'أُلغي الاجتماع', $me);
            });

        return response()->json(['ids' => $gone->pluck('id')->values()]);
    }

    /** Its members' phones, for a meeting still to come */
    private function tell(Meeting $meeting, iterable $members, string $title, User $by): void
    {
        if ($meeting->startsAt()->isFuture()) {
            Push::send($members, $title, "{$meeting->topic} · " . $meeting->whenText(), ['link' => '/meetings'], $by->id);
        }
    }

    /** One this user sees, else not found */
    private function seen(int $id, User $me): Meeting
    {
        $meeting = Meeting::with(self::WITH)->findOrFail($id);
        abort_unless($this->sees($meeting, $me), 404);

        return $meeting;
    }

    private function sees(Meeting $m, User $me): bool
    {
        $members = $m->members->modelKeys();

        return (int) $m->created_by === (int) $me->id || in_array($me->id, $members)
            || (RolePermissions::can($me, 'meetings', 'view') && !array_intersect($members, Leaders::hiddenFor($me)));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'topic' => 'required|string|max:500',
            'date' => 'required|date_format:Y-m-d',
            'time' => 'required|date_format:H:i',
            'member_ids' => 'required|array|min:1',
            'member_ids.*' => 'integer|distinct|exists:users,id',
        ], [
            'topic.required' => 'اكتب موضوع الاجتماع',
            'date.*' => 'اختر التاريخ',
            'time.*' => 'اختر الوقت',
            'member_ids.*' => 'اختر الأعضاء',
        ]);
        $data['topic'] = trim($data['topic']);

        return $data;
    }

    private function present(Meeting $m, User $me): array
    {
        return [
            'id' => $m->id,
            'topic' => $m->topic,
            'date' => $m->date->format('Y-m-d'),
            'time' => $m->time,
            'members' => $m->members->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'photo' => $u->photo, 'position' => $u->position])->values(),
            // Until when it may still be edited or deleted (ms; null: always, a leader)
            'editable_until' => Leaders::editableUntil($me, $m->created_at),
        ];
    }
}
