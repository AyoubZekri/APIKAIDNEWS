<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbsenceRequest;
use App\Models\User;
use App\Services\Leaders;
use App\Services\Push;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * «الغيابات»: every member asks for their own (its reason, a day or several, a proof now or later) and sees theirs;
 * with «approve» all of them, accepted or refused (the member is told); «delete» anyone's. With «add» an absence is
 * recorded for members who did not ask (unjustified, each told); a proof makes it justified once accepted.
 */
class AbsenceController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        $all = RolePermissions::can($me, 'absences', 'approve');
        // Recording one: with «add», or with «approve» (who answers the requests)
        $records = RolePermissions::canAny($me, [['absences', 'add'], ['absences', 'approve']]);

        return response()->json([
            'data' => AbsenceRequest::with(['user:id,first_name,last_name,photo,position', 'decider:id,first_name,last_name', 'recorder:id,first_name,last_name'])
                // One's own; with «add» also the ones one recorded
                ->when(! $all, fn ($q) => $q->where(fn ($w) => $w->where('user_id', $me->id)->when($records, fn ($o) => $o->orWhere('recorded_by', $me->id))))
                ->latest()->latest('id')->limit(1000)->get()
                ->map(fn (AbsenceRequest $a) => $this->present($a, $me)),
            // Who an absence can be recorded for (with «add»)
            // «القائد» asks for no absence
            'can_request' => ! Leaders::isLeader($me),
            'members' => $records
                ? User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->orderBy('first_name')->get()
                    ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()
                : [],
        ]);
    }

    /**
     * The app's own alerts (its bell and sound): to who answers, the requests still waiting; to a member, the answer to
     * theirs (three days). The phones' notifications are sent when each happens (store, decide)
     */
    public function alerts(Request $request)
    {
        $me = $request->user();
        $line = fn (AbsenceRequest $a) => ['id' => $a->id, 'name' => $a->user?->name ?? '', 'reason' => $a->reason, 'days' => $this->days($a)];

        return response()->json(['data' => [
            'requests' => RolePermissions::can($me, 'absences', 'approve')
                ? AbsenceRequest::with('user:id,first_name,last_name')->whereNull('recorded_by')->where('status', 'pending')
                    ->where('user_id', '!=', $me->id)->latest('id')->limit(50)->get()->map($line)
                : [],
            'answers' => AbsenceRequest::with('user:id,first_name,last_name')->whereNull('recorded_by')->where('user_id', $me->id)
                ->whereIn('status', ['approved', 'rejected'])->where('decided_by', '!=', $me->id)->where('decided_at', '>=', now()->subDays(3))
                ->latest('decided_at')->get()->map(fn (AbsenceRequest $a) => $line($a) + ['status' => $a->status, 'at' => $a->decided_at->getTimestamp()]),
        ]]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        abort_if(Leaders::isLeader($me), 403, 'لا يمكنك طلب غياب');
        $data = $this->validated($request);
        $a = AbsenceRequest::create($data + ['user_id' => $me->id, 'status' => 'pending']);
        if ($request->hasFile('attachment')) {
            $a->update(['attachment' => $this->keep($request->file('attachment'), $a)]);
        }

        // Who answers is told
        Push::send($this->approvers(), 'طلب غياب جديد', "{$me->name}: {$a->reason} · " . $this->days($a), ['link' => '/absences'], $me->id);

        return response()->json(['data' => $this->present($a->fresh(['user', 'decider']), $me)], 201);
    }

    /** «add» (or «approve»): an absence recorded for one or more members (a day or several), unjustified; each member is told */
    public function record(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['absences', 'add'], ['absences', 'approve']]);
        $data = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:users,id',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'reason' => 'nullable|string|max:500',
        ], [
            'user_ids.required' => 'اختر العضو',
            'start_date.required' => 'اختر التاريخ',
            'end_date.after_or_equal' => 'تاريخ النهاية قبل البداية',
        ]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: 'غياب';
        $end = $data['end_date'] ?? $data['start_date'];

        // Who is already recorded absent in those days: not recorded twice
        $taken = AbsenceRequest::whereNotNull('recorded_by')->whereIn('user_id', $data['user_ids'])
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $data['start_date'])
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_diff(array_map('intval', array_unique($data['user_ids'])), $taken));
        abort_if(! $ids, 422, 'غيابهم مسجل من قبل');

        foreach ($ids as $id) {
            $a = AbsenceRequest::create([
                'user_id' => $id,
                'reason' => $reason,
                'start_date' => $data['start_date'],
                'end_date' => $end,
                'status' => 'unjustified',
                'recorded_by' => $me->id,
            ]);
            Push::send((int) $id, 'تم تسجيل غيابك', $this->days($a) . ' · يمكنك إرفاق مبرر', ['link' => '/absences'], $me->id);
        }

        return response()->json(['message' => 'تم التسجيل'], 201);
    }

    /** Its member's own, while not answered yet, in the ten minutes after it was sent */
    public function update(Request $request)
    {
        $me = $request->user();
        $a = AbsenceRequest::findOrFail((int) $request->input('id'));
        abort_unless((int) $a->user_id === (int) $me->id, 403, 'لا يمكنك تعديله');
        abort_unless($a->status === 'pending', 422, 'تمت الإجابة على الطلب');
        Leaders::guardEdit($me, $a->created_at);
        $a->update($this->validated($request));
        $this->takeFile($request, $a);

        return response()->json(['data' => $this->present($a->fresh(['user', 'decider']), $me)]);
    }

    /** The proof, added (or changed) later by its member, whatever the answer */
    public function attach(Request $request)
    {
        $me = $request->user();
        $request->validate([
            'id' => 'required|integer|exists:absence_requests,id',
            'attachment' => 'required|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ], ['attachment.required' => 'اختر الملف', 'attachment.max' => 'الملف أكبر من 5 ميغا', 'attachment.mimes' => 'صورة أو PDF فقط']);
        $a = AbsenceRequest::findOrFail((int) $request->input('id'));
        abort_unless((int) $a->user_id === (int) $me->id, 403, 'لا يمكنك تعديله');
        $this->takeFile($request, $a);
        // A recorded one still unjustified: its new proof waits for an answer
        if ($a->recorded_by && $a->status === 'unjustified') {
            $a->update(['decided_by' => null, 'decided_at' => null]);
        }
        if ($a->status !== 'pending') {
            Push::send($this->approvers(), 'مبرر غياب', "{$me->name} أضاف مبرراً لغيابه", ['link' => '/absences'], $me->id);
        }

        return response()->json(['data' => $this->present($a->fresh(['user', 'decider']), $me)]);
    }

    /** Several (ids): one's own while not answered, or anyone's with «delete» — in the ten minutes after it was sent */
    public function destroy(Request $request)
    {
        $me = $request->user();
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:absence_requests,id']);
        $list = AbsenceRequest::whereIn('id', $request->ids)->get();
        $canDelete = RolePermissions::can($me, 'absences', 'delete');
        foreach ($list as $a) {
            $own = (int) $a->user_id === (int) $me->id && $a->status === 'pending';
            $recordedByMe = (int) $a->recorded_by === (int) $me->id;
            abort_unless($canDelete || $own || $recordedByMe, 403, 'لا يمكنك حذفه');
            Leaders::guardEdit($me, $a->created_at);
        }
        $list->each(function (AbsenceRequest $a) {
            $this->drop($a->attachment);
            $a->delete();
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    /** «approve»: several accepted or refused at once (a refusal may say why); each member is told */
    public function decide(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['absences', 'approve']]);
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:absence_requests,id',
            'status' => ['required', Rule::in(['approved', 'rejected', 'pending', 'unjustified'])],
            'reason' => 'nullable|string|max:500',
        ]);
        $reason = trim((string) ($data['reason'] ?? ''));

        AbsenceRequest::whereIn('id', $data['ids'])->get()->each(function (AbsenceRequest $a) use ($data, $reason, $me) {
            // A recorded one is justified (approved) or not (unjustified); a request is accepted, refused or waiting
            $status = $a->recorded_by
                ? ($data['status'] === 'approved' ? 'approved' : 'unjustified')
                : ($data['status'] === 'unjustified' ? 'rejected' : $data['status']);
            if ($a->recorded_by) {
                // Answered either way (a proof sent later waits again)
                $a->update(['status' => $status, 'decided_by' => $me->id, 'decided_at' => now(), 'reject_reason' => null]);
                Push::send($a->user_id, $status === 'approved' ? 'تم تبرير غيابك' : 'غيابك غير مبرر', $this->days($a), ['link' => '/absences'], $me->id);

                return;
            }
            $data['status'] = $status;
            $a->update([
                'status' => $data['status'],
                'decided_by' => $data['status'] === 'pending' ? null : $me->id,
                'decided_at' => $data['status'] === 'pending' ? null : now(),
                'reject_reason' => $data['status'] === 'rejected' && $reason !== '' ? $reason : null,
            ]);
            if ($data['status'] !== 'pending') {
                $title = $data['status'] === 'approved' ? 'تم قبول طلب غيابك' : 'تم رفض طلب غيابك';
                $body = $this->days($a) . ($data['status'] === 'rejected' && $reason !== '' ? " · {$reason}" : '');
                Push::send($a->user_id, $title, $body, ['link' => '/absences'], $me->id);
            }
        });

        return response()->json(['message' => 'تم الحفظ']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'reason' => 'required|string|max:500',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'attachment' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ], [
            'reason.required' => 'اكتب السبب',
            'start_date.required' => 'اختر التاريخ',
            'end_date.after_or_equal' => 'تاريخ النهاية قبل البداية',
            'attachment.max' => 'الملف أكبر من 5 ميغا',
            'attachment.mimes' => 'صورة أو PDF فقط',
        ]);
        unset($data['attachment']);
        $data['reason'] = trim($data['reason']);
        $data['end_date'] = $data['end_date'] ?? $data['start_date'];

        return $data;
    }

    private function takeFile(Request $request, AbsenceRequest $a): void
    {
        if ($request->hasFile('attachment')) {
            $this->drop($a->attachment);
            $a->update(['attachment' => $this->keep($request->file('attachment'), $a)]);
        } elseif ($request->boolean('remove_attachment')) {
            $this->drop($a->attachment);
            $a->update(['attachment' => null]);
        }
    }

    /** «يوم 2026/12/22» or «من 2026/12/22 إلى 2026/12/24» */
    private function days(AbsenceRequest $a): string
    {
        $s = $a->start_date->format('Y/m/d');
        if ($a->start_date->equalTo($a->end_date)) {
            return 'يوم ' . $s;
        }

        return "من {$s} إلى " . $a->end_date->format('Y/m/d');
    }

    /** Who may answer: told of each new one */
    private function approvers(): array
    {
        return User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->get()
            ->filter(fn (User $u) => RolePermissions::can($u, 'absences', 'approve'))->pluck('id')->all();
    }

    private function present(AbsenceRequest $a, User $me): array
    {
        return [
            'id' => $a->id,
            'mine' => (int) $a->user_id === (int) $me->id,
            'user' => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name, 'photo' => $a->user->photo, 'position' => $a->user->position] : null,
            'reason' => $a->reason,
            'start_date' => $a->start_date?->format('Y-m-d'),
            'end_date' => $a->end_date?->format('Y-m-d'),
            'days' => (int) $a->start_date->diffInDays($a->end_date) + 1,
            'attachment' => $a->attachment,
            'status' => $a->status,
            // Recorded by a manager (not asked for)
            'recorded' => (bool) $a->recorded_by,
            'recorded_by' => $a->recorder?->name,
            'recorded_by_me' => (int) $a->recorded_by === (int) $me->id,
            'decided_by' => $a->decider?->name,
            'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
            'reject_reason' => $a->reject_reason,
            'created_at' => $a->created_at?->format('Y-m-d H:i'),
            // Until when it may still be edited or deleted (ms; null: always, a leader)
            'editable_until' => Leaders::editableUntil($me, $a->created_at),
        ];
    }

    private function keep(UploadedFile $file, AbsenceRequest $a): string
    {
        $folder = public_path('uploads/absences');
        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = 'absence_' . $a->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/absences/' . $name);
    }

    private function drop(?string $link): void
    {
        if (! $link || ! str_contains($link, '/uploads/absences/')) {
            return;
        }
        $file = public_path('uploads/absences/' . basename(parse_url($link, PHP_URL_PATH) ?: ''));
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
