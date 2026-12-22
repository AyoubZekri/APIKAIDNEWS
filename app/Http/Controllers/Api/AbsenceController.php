<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbsenceRequest;
use App\Models\User;
use App\Services\Push;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * «الغيابات»: every member asks for their own (a reason, the days, a note, a proof now or later) and sees theirs;
 * with «approve» all of them, accepted or refused (the member is told); «delete» anyone's.
 */
class AbsenceController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        $all = RolePermissions::can($me, 'absences', 'approve');

        return response()->json([
            'data' => AbsenceRequest::with(['user:id,first_name,last_name,photo,position', 'decider:id,first_name,last_name'])
                ->when(! $all, fn ($q) => $q->where('user_id', $me->id))
                ->latest()->latest('id')->limit(1000)->get()
                ->map(fn (AbsenceRequest $a) => $this->present($a, $me)),
        ]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        $data = $this->validated($request);
        $a = AbsenceRequest::create($data + ['user_id' => $me->id, 'status' => 'pending']);
        if ($request->hasFile('attachment')) {
            $a->update(['attachment' => $this->keep($request->file('attachment'), $a)]);
        }

        // Who answers is told
        Push::send($this->approvers(), 'طلب غياب جديد', "{$me->name}: " . AbsenceRequest::REASON_LABEL[$a->reason] . ' · ' . $this->days($a), ['link' => '/absences'], $me->id);

        return response()->json(['data' => $this->present($a->fresh(['user', 'decider']), $me)], 201);
    }

    /** Its member's own, while not answered yet */
    public function update(Request $request)
    {
        $me = $request->user();
        $a = AbsenceRequest::findOrFail((int) $request->input('id'));
        abort_unless((int) $a->user_id === (int) $me->id, 403, 'لا يمكنك تعديله');
        abort_unless($a->status === 'pending', 422, 'تمت الإجابة على الطلب');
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
        if ($a->status !== 'pending') {
            Push::send($this->approvers(), 'مبرر غياب', "{$me->name} أضاف مبرراً لغيابه", ['link' => '/absences'], $me->id);
        }

        return response()->json(['data' => $this->present($a->fresh(['user', 'decider']), $me)]);
    }

    /** Several (ids): one's own while not answered, or anyone's with «delete» */
    public function destroy(Request $request)
    {
        $me = $request->user();
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:absence_requests,id']);
        $list = AbsenceRequest::whereIn('id', $request->ids)->get();
        $canDelete = RolePermissions::can($me, 'absences', 'delete');
        foreach ($list as $a) {
            abort_unless($canDelete || ((int) $a->user_id === (int) $me->id && $a->status === 'pending'), 403, 'لا يمكنك حذفه');
        }
        $list->each(function (AbsenceRequest $a) {
            $this->drop($a->attachment);
            $a->delete();
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    /** «approve»: several accepted or refused at once (a refusal says why); each member is told */
    public function decide(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['absences', 'approve']]);
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:absence_requests,id',
            'status' => ['required', Rule::in(['approved', 'rejected', 'pending'])],
            'reason' => 'nullable|string|max:500',
        ]);
        $reason = trim((string) ($data['reason'] ?? ''));
        abort_if($data['status'] === 'rejected' && $reason === '', 422, 'اكتب سبب الرفض');

        AbsenceRequest::whereIn('id', $data['ids'])->get()->each(function (AbsenceRequest $a) use ($data, $reason, $me) {
            $a->update([
                'status' => $data['status'],
                'decided_by' => $data['status'] === 'pending' ? null : $me->id,
                'decided_at' => $data['status'] === 'pending' ? null : now(),
                'reject_reason' => $data['status'] === 'rejected' ? $reason : null,
            ]);
            if ($data['status'] !== 'pending') {
                $title = $data['status'] === 'approved' ? 'تم قبول طلب غيابك' : 'تم رفض طلب غيابك';
                $body = $this->days($a) . ($data['status'] === 'rejected' ? " · {$reason}" : '');
                Push::send($a->user_id, $title, $body, ['link' => '/absences'], $me->id);
            }
        });

        return response()->json(['message' => 'تم الحفظ']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(AbsenceRequest::REASONS)],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'half_day' => 'nullable|boolean',
            'note' => 'nullable|string|max:2000',
            'attachment' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ], [
            'reason.required' => 'اختر السبب',
            'start_date.required' => 'اختر التاريخ',
            'end_date.after_or_equal' => 'تاريخ النهاية قبل البداية',
            'attachment.max' => 'الملف أكبر من 5 ميغا',
            'attachment.mimes' => 'صورة أو PDF فقط',
        ]);
        unset($data['attachment']);
        $data['end_date'] = $data['end_date'] ?? $data['start_date'];
        // Half a day: one day only
        $data['half_day'] = (bool) ($data['half_day'] ?? false) && $data['end_date'] === $data['start_date'];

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

    /** «يوم 2026/12/22», «نصف يوم 2026/12/22» or «من 2026/12/22 إلى 2026/12/24» */
    private function days(AbsenceRequest $a): string
    {
        $s = $a->start_date->format('Y/m/d');
        if ($a->start_date->equalTo($a->end_date)) {
            return ($a->half_day ? 'نصف يوم ' : 'يوم ') . $s;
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
            'days' => $a->half_day ? 0.5 : $a->start_date->diffInDays($a->end_date) + 1,
            'half_day' => $a->half_day,
            'note' => $a->note,
            'attachment' => $a->attachment,
            'status' => $a->status,
            'decided_by' => $a->decider?->name,
            'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
            'reject_reason' => $a->reject_reason,
            'created_at' => $a->created_at?->format('Y-m-d H:i'),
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
