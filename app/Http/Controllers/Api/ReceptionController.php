<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ReceptionVisit;
use App\Models\User;
use App\Services\Push;
use App\Services\ReceptionVersion;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «الاستقبال»: the desk (the permission «reception») announces a visitor to a member; the member answers at once
 * (enter, wait five minutes, refuse, or a word) from a window over every page, or from the notification.
 */
class ReceptionController extends Controller
{
    public const STATUSES = ['enter', 'wait', 'refuse'];

    /** "Has anything changed?" — a member's number (?user=ID) or the desk's (?desk=1); no login check (only a number) */
    public function version(Request $request)
    {
        return response()->json(['version' => $request->boolean('desk')
            ? ReceptionVersion::desk()
            : ReceptionVersion::member((int) $request->query('user'))]);
    }

    /**
     * The desk: today's visitors and the archive (the last 30 days, at most 300), the newest first; one day with
     * ?date=; without its permission, only one's own
     */
    public function index(Request $request)
    {
        $desk = RolePermissions::canAny($request->user(), [['reception', 'view'], ['reception', 'register']]);
        $day = $request->date('date');
        $visits = ReceptionVisit::with(['member:id,first_name,last_name,position,photo', 'creator:id,first_name,last_name'])
            ->when(!$desk, fn ($q) => $q->where('member_id', $request->user()->id))
            ->when($day, fn ($q) => $q->whereDate('created_at', $day->toDateString()),
                fn ($q) => $q->where('created_at', '>=', now()->subDays(30)->startOfDay())->limit(300))
            ->latest()->latest('id')->get();

        return response()->json(['data' => $visits->map(fn ($v) => $this->present($v))]);
    }

    /** The members who may be asked for (everyone, the leader too), with their post */
    public function members(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $users = User::orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'position', 'photo']);

        return response()->json(['data' => $users->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'photo' => $u->photo,
        ])]);
    }

    /** A visitor at the desk: their member is told at once */
    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $data = $request->validate([
            'visitor_name' => 'required|string|max:120',
            'origin' => 'nullable|string|max:120',
            'reason' => 'nullable|string|max:200',
            'member_id' => 'required|integer|exists:users,id',
        ]);
        $visit = ReceptionVisit::create($data + ['created_by' => $request->user()->id, 'status' => 'pending']);
        $this->announce($visit, $request->user()->id);

        return response()->json(['data' => $this->present($visit->load('member', 'creator'))], 201);
    }

    /** No answer yet, or told to wait: the member told again (waiting for their answer again) */
    public function remind(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $visit = ReceptionVisit::findOrFail((int) $request->input('id'));
        // Waiting for an answer, or told to wait (sent again: waiting for their answer again)
        abort_unless(in_array($visit->status, ['pending', 'wait'], true), 422, 'تمت الإجابة على هذه الزيارة');
        $visit->update(['status' => 'pending', 'reply' => null, 'answered_at' => null, 'reminded_at' => now()]);
        $this->announce($visit, $request->user()->id, true);

        return response()->json(['data' => $this->present($visit->load('member', 'creator'))]);
    }

    /** Asked for another member instead (waiting their answer again) */
    public function transfer(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $data = $request->validate(['id' => 'required|integer', 'member_id' => 'required|integer|exists:users,id']);
        $visit = ReceptionVisit::findOrFail($data['id']);
        $old = $visit->member_id;
        $visit->update(['member_id' => $data['member_id'], 'status' => 'pending', 'reply' => null, 'answered_at' => null, 'reminded_at' => null]);
        ReceptionVersion::bump($old);
        $this->announce($visit, $request->user()->id);

        return response()->json(['data' => $this->present($visit->load('member', 'creator'))]);
    }

    /**
     * Editing a visit: the visitor's name, why, and the member asked (another member: asked again, as a new visit for
     * them; the one before is told it is gone)
     */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $data = $request->validate([
            'id' => 'required|integer',
            'visitor_name' => 'required|string|max:120',
            'reason' => 'nullable|string|max:200',
            'member_id' => 'required|integer|exists:users,id',
        ]);
        $visit = ReceptionVisit::findOrFail($data['id']);
        $old = $visit->member_id;
        $visit->fill(['visitor_name' => $data['visitor_name'], 'reason' => $data['reason'] ?? null]);
        if ((int) $data['member_id'] !== (int) $old) {
            $visit->fill(['member_id' => $data['member_id'], 'status' => 'pending', 'reply' => null, 'answered_at' => null, 'reminded_at' => null]);
        }
        $visit->save();
        ReceptionVersion::bump($old);
        if ((int) $data['member_id'] !== (int) $old) $this->announce($visit, $request->user()->id);
        else ReceptionVersion::bump($visit->member_id);

        return response()->json(['data' => $this->present($visit->load('member', 'creator'))]);
    }

    /** A visit written by mistake */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['reception', 'register']]);
        $visit = ReceptionVisit::findOrFail((int) $request->input('id'));
        $member = $visit->member_id;
        $visit->delete();
        ReceptionVersion::bump($member);

        return response()->json(['ok' => true]);
    }

    /** The member: the visitors waiting for their answer (today's) */
    public function mine(Request $request)
    {
        $visits = ReceptionVisit::with('creator:id,first_name,last_name')
            ->where('member_id', $request->user()->id)->where('status', 'pending')
            ->whereDate('created_at', now()->toDateString())->oldest('id')->get();

        return response()->json(['data' => $visits->map(fn ($v) => $this->present($v))]);
    }

    /** The member's answer: the desk sees it at once */
    public function answer(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'status' => ['required', Rule::in(self::STATUSES)],
            'reply' => 'nullable|string|max:200',
        ]);
        $visit = ReceptionVisit::findOrFail($data['id']);
        abort_unless((int) $visit->member_id === (int) $request->user()->id, 403, 'هذه الزيارة ليست لك');
        $visit->update(['status' => $data['status'], 'reply' => $data['reply'] ?? null, 'answered_at' => now()]);
        ReceptionVersion::bump($visit->member_id);

        $word = ['enter' => '✅ يدخل', 'wait' => '⏳ ينتظر', 'refuse' => '❌ لا يدخل'][$data['status']];
        Push::send($visit->created_by, 'ردّ ' . $request->user()->name, $visit->visitor_name . ': ' . $word
            . (!empty($data['reply']) ? ' — ' . $data['reply'] : ''), ['type' => 'visit_answer', 'link' => '/reception'], $request->user()->id);

        return response()->json(['data' => $this->present($visit->load('member', 'creator'))]);
    }

    private function announce(ReceptionVisit $visit, int $by, bool $again = false): void
    {
        ReceptionVersion::bump($visit->member_id);
        Push::send($visit->member_id, ($again ? '🔔 تذكير: ' : '') . 'زائر في الاستقبال', $visit->visitor_name
            . ($visit->origin ? ' (' . $visit->origin . ')' : '') . ($visit->reason ? ' — ' . $visit->reason : ''),
            ['type' => 'visit', 'visit_id' => $visit->id, 'link' => '/?visit=' . $visit->id], $by);
    }

    private function present(ReceptionVisit $v): array
    {
        return [
            'id' => $v->id,
            'visitor_name' => $v->visitor_name,
            'origin' => $v->origin,
            'reason' => $v->reason,
            'status' => $v->status,
            'reply' => $v->reply,
            'member' => $v->member ? ['id' => $v->member->id, 'name' => $v->member->name, 'position' => $v->member->position, 'photo' => $v->member->photo] : null,
            'created_by' => $v->creator ? ['id' => $v->creator->id, 'name' => $v->creator->name] : null,
            'created_at' => $v->created_at?->getTimestampMs(),
            'answered_at' => $v->answered_at?->getTimestampMs(),
            'reminded_at' => $v->reminded_at?->getTimestampMs(),
        ];
    }
}
