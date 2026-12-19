<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Feedback;
use App\Models\User;
use App\Services\Leaders;
use App\Services\Push;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * «الشكاوي والآراء والاقتراحات»: every member writes one (anonymous if wanted: no one else ever sees who) and sees
 * their own; with «view» all of them; «reply» changes the state and answers (the writer is told); «delete».
 */
class FeedbackController extends Controller
{
    private const KIND_LABEL = ['complaint' => 'شكوى', 'opinion' => 'رأي', 'suggestion' => 'اقتراح'];

    private const STATUS_LABEL = ['new' => 'جديدة', 'in_progress' => 'قيد المعالجة', 'done' => 'تمت المعالجة', 'rejected' => 'مرفوضة'];

    public function index(Request $request)
    {
        $me = $request->user();
        $all = RolePermissions::can($me, 'feedback', 'view');

        return response()->json([
            'data' => Feedback::with(['user:id,first_name,last_name,photo', 'replier:id,first_name,last_name'])
                ->when(! $all, fn ($q) => $q->where('user_id', $me->id))
                ->latest()->latest('id')->limit(1000)->get()
                ->map(fn (Feedback $f) => $this->present($f, $me)),
        ]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        $data = $this->validated($request);
        $feedback = Feedback::create($data + ['user_id' => $me->id, 'status' => 'new']);
        if ($request->hasFile('attachment')) {
            $feedback->update(['attachment' => $this->keep($request->file('attachment'), $feedback)]);
        }

        // Who answers them is told (the writer's name only when not anonymous)
        $who = $feedback->anonymous ? 'عضو' : $me->name;
        Push::send($this->answerers(), self::KIND_LABEL[$feedback->kind] . ' جديدة', "{$who}: {$feedback->title}", [], $me->id);

        return response()->json(['data' => $this->present($feedback->fresh(['user', 'replier']), $me)], 201);
    }

    /** Only its writer, in the ten minutes after, and while not answered */
    public function update(Request $request)
    {
        $me = $request->user();
        $feedback = Feedback::findOrFail((int) $request->input('id'));
        abort_unless((int) $feedback->user_id === (int) $me->id, 403, 'لا يمكنك تعديلها');
        Leaders::guardEdit($me, $feedback->created_at);
        abort_if($feedback->status !== 'new', 422, 'تمت معالجتها، لا يمكن تعديلها');
        $data = $this->validated($request);
        $feedback->update($data);
        if ($request->hasFile('attachment')) {
            $this->drop($feedback->attachment);
            $feedback->update(['attachment' => $this->keep($request->file('attachment'), $feedback)]);
        } elseif ($request->boolean('remove_attachment')) {
            $this->drop($feedback->attachment);
            $feedback->update(['attachment' => null]);
        }

        return response()->json(['data' => $this->present($feedback->fresh(['user', 'replier']), $me)]);
    }

    /** One (id) or several (ids): with «delete», or one's own in the ten minutes after */
    public function destroy(Request $request)
    {
        $me = $request->user();
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:feedbacks,id']);
        $list = Feedback::whereIn('id', $request->ids)->get();
        $canDelete = RolePermissions::can($me, 'feedback', 'delete');
        foreach ($list as $f) {
            if (! $canDelete) {
                abort_unless((int) $f->user_id === (int) $me->id, 403, 'لا يمكنك حذفها');
                Leaders::guardEdit($me, $f->created_at);
            }
        }
        $list->each(function (Feedback $f) {
            $this->drop($f->attachment);
            $f->delete();
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    /** «reply»: the state of one or several, and the answer (one); the writers are told */
    public function reply(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['feedback', 'reply']]);
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:feedbacks,id',
            'status' => ['required', Rule::in(Feedback::STATUSES)],
            'reply' => 'nullable|string|max:5000',
        ], ['status.required' => 'اختر الحالة']);

        foreach (Feedback::whereIn('id', $data['ids'])->get() as $f) {
            $changes = ['status' => $data['status']];
            if ($request->has('reply')) {
                $text = trim((string) $data['reply']);
                $changes += ['reply' => $text ?: null, 'replied_by' => $text ? $me->id : null, 'replied_at' => $text ? now() : null];
            }
            $f->update($changes);
            Push::send($f->user_id, self::KIND_LABEL[$f->kind] . ': ' . self::STATUS_LABEL[$f->status], $f->reply ?: $f->title, [], $me->id);
        }

        return response()->json(['message' => 'تم الحفظ']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(Feedback::KINDS)],
            'title' => 'required|string|max:200',
            'body' => 'required|string|max:5000',
            'anonymous' => 'nullable|boolean',
            'attachment' => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ], [
            'kind.required' => 'اختر النوع',
            'title.required' => 'أدخل العنوان',
            'body.required' => 'أدخل النص',
            'attachment.max' => 'الملف أكبر من 5 ميغا',
            'attachment.mimes' => 'صورة أو PDF فقط',
        ]);
        $data['anonymous'] = $request->boolean('anonymous');
        unset($data['attachment']);

        return $data;
    }

    /** Who may answer: told of each new one */
    private function answerers(): array
    {
        return User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->get()
            ->filter(fn (User $u) => RolePermissions::can($u, 'feedback', 'reply'))->pluck('id')->all();
    }

    private function present(Feedback $f, User $me): array
    {
        $mine = (int) $f->user_id === (int) $me->id;
        // Anonymous: no one but its writer knows who wrote it
        $shown = ! $f->anonymous || $mine;

        return [
            'id' => $f->id,
            'kind' => $f->kind,
            'title' => $f->title,
            'body' => $f->body,
            'anonymous' => $f->anonymous,
            'mine' => $mine,
            'author' => $shown && $f->user ? ['id' => $f->user->id, 'name' => $f->user->name, 'photo' => $f->user->photo] : null,
            'attachment' => $f->attachment,
            'status' => $f->status,
            'reply' => $f->reply,
            'replied_by' => $f->replier?->name,
            'replied_at' => $f->replied_at?->format('Y-m-d H:i'),
            'created_at' => $f->created_at?->format('Y-m-d H:i'),
            // Its writer: until when it may still be edited or deleted (ms); null: always (a leader)
            'editable_until' => $mine ? Leaders::editableUntil($me, $f->created_at) : 0,
        ];
    }

    private function keep(UploadedFile $file, Feedback $f): string
    {
        $folder = public_path('uploads/feedback');
        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = 'feedback_' . $f->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/feedback/' . $name);
    }

    private function drop(?string $link): void
    {
        if (! $link || ! str_contains($link, '/uploads/feedback/')) {
            return;
        }
        $file = public_path('uploads/feedback/' . basename(parse_url($link, PHP_URL_PATH) ?: ''));
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
