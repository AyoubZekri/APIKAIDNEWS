<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coverage;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use App\Services\TaskSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

/**
 * «تقويم التغطيات»: the coverages of the days asked (the page shows a month's week, as «الشبكة البرامجية»), each
 * with its poster, its activity's name and time, who covers it, its reminders (minutes before) and its evaluation.
 * Permission «coverages»: view (the calendar), add, edit, delete, evaluate («تمّت التغطية» and the note).
 * Its members are reminded on their phones (AlertRules::coverages, from /coverages/mine).
 */
class CoverageController extends Controller
{
    /** The coverages from one day to another (at most two months), and the members to choose from */
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'view']]);
        $asked = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $from = Carbon::parse($asked['from'])->startOfDay();
        $to = Carbon::parse($asked['to'])->endOfDay();
        if ($from->diffInDays($to) > 62) {
            $to = $from->copy()->addDays(62)->endOfDay();
        }
        $me = $request->user();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => TaskSchedule::localNow()->toDateString(),
            'now' => TaskSchedule::localNow()->format('Y-m-d H:i'),
            'members' => User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->whereNotIn('id', Leaders::hiddenFor($me))
                ->orderBy('first_name')->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name', 'photo'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'photo' => $u->photo]),
            'data' => Coverage::with(['members:id,first_name,last_name,photo', 'doneBy:id,first_name,last_name', 'creator:id,first_name,last_name'])
                ->whereBetween('starts_at', [$from, $to])
                ->orderBy('starts_at')->orderBy('id')
                ->get()->map(fn (Coverage $c) => $this->present($c)),
        ]);
    }

    /** Mine still to come (the next week): their reminders, on the phone and in the app */
    public function mine(Request $request)
    {
        $now = TaskSchedule::localNow();
        $list = Coverage::with(['members:id,first_name,last_name,photo'])
            ->whereHas('members', fn ($q) => $q->whereKey($request->user()->id))
            ->whereBetween('starts_at', [$now->copy()->subHour(), $now->copy()->addDays(8)])
            ->orderBy('starts_at')->get();

        return response()->json(['data' => $list->map(fn (Coverage $c) => $this->present($c))]);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'add']]);
        $data = $this->validated($request);
        $coverage = Coverage::create([
            'title' => $data['title'],
            'starts_at' => "{$data['date']} {$data['time']}:00",
            'reminders' => $this->reminders($request->has('reminders') ? ($data['reminders'] ?? []) : null),
            'created_by' => $request->user()->id,
        ]);
        $coverage->members()->sync($this->memberIds($data));
        if ($request->hasFile('poster')) {
            $coverage->update(['poster_path' => $this->keep($request->file('poster'), $coverage)]);
        }

        return response()->json(['data' => $this->present($coverage->fresh())], 201);
    }

    /** Its fields as sent; its poster: a new one replaces it, «remove_poster» takes it away, nothing keeps it */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'edit']]);
        $coverage = Coverage::findOrFail((int) $request->input('id'));
        $data = $this->validated($request);
        $coverage->update([
            'title' => $data['title'],
            'starts_at' => "{$data['date']} {$data['time']}:00",
            'reminders' => $this->reminders($request->has('reminders') ? ($data['reminders'] ?? []) : null),
        ]);
        $coverage->members()->sync($this->memberIds($data));
        if ($request->hasFile('poster')) {
            $this->drop($coverage->poster_path);
            $coverage->update(['poster_path' => $this->keep($request->file('poster'), $coverage)]);
        } elseif ($request->boolean('remove_poster')) {
            $this->drop($coverage->poster_path);
            $coverage->update(['poster_path' => null]);
        }

        return response()->json(['data' => $this->present($coverage->fresh())]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'delete']]);
        $coverage = Coverage::findOrFail((int) $request->input('id'));
        $this->drop($coverage->poster_path);
        $coverage->delete();

        return response()->json(['ok' => true]);
    }

    /** Its evaluation, each part on its own: «done» (covered or not) and / or «note» */
    public function evaluate(Request $request)
    {
        RolePermissions::require($request->user(), [['coverages', 'evaluate']]);
        $data = $request->validate([
            'id' => 'required|integer',
            'done' => 'sometimes|boolean',
            'note' => 'sometimes|nullable|string|max:2000',
        ], ['note.max' => 'الملاحظة طويلة جداً']);
        $coverage = Coverage::findOrFail((int) $data['id']);
        if (array_key_exists('done', $data)) {
            $done = (bool) $data['done'];
            $coverage->fill($done
                ? ['done' => true, 'done_at' => TaskSchedule::localNow(), 'done_by' => $request->user()->id]
                : ['done' => false, 'done_at' => null, 'done_by' => null]);
        }
        if (array_key_exists('note', $data)) {
            $note = trim((string) $data['note']);
            $coverage->note = $note === '' ? null : $note;
        }
        $coverage->save();

        return response()->json(['data' => $this->present($coverage->fresh())]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:200',
            'date' => 'required|date_format:Y-m-d',
            'time' => 'required|date_format:H:i',
            'member_ids' => 'required|array|min:1',
            'member_ids.*' => 'integer|exists:users,id',
            'reminders' => 'nullable|array|max:6',
            'reminders.*' => 'integer|min:1|max:43200',
            'poster' => 'nullable|file|mimes:jpg,jpeg,png,webp,gif|max:10240',
        ], [
            'title.required' => 'اكتب اسم النشاط',
            'date.required' => 'اختر يوم التغطية',
            'time.required' => 'اختر ساعة النشاط',
            'time.date_format' => 'اختر ساعة النشاط',
            'member_ids.required' => 'اختر المكلّف بالتغطية',
            'member_ids.min' => 'اختر المكلّف بالتغطية',
            'poster.mimes' => 'صورة الإعلان: JPG أو PNG أو WEBP',
            'poster.max' => 'صورة الإعلان كبيرة جداً (10 ميغا على الأكثر)',
        ]);
    }

    /** Each once, the earliest first; not sent at all: the default ones (a day and an hour before); sent empty: none */
    private function reminders(?array $minutes): array
    {
        if ($minutes === null) {
            return Coverage::DEFAULT_REMINDERS;
        }
        $list = array_values(array_unique(array_map('intval', $minutes)));
        rsort($list);

        return $list;
    }

    private function memberIds(array $data): array
    {
        return array_values(array_unique(array_map('intval', $data['member_ids'])));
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
        return [
            'id' => $c->id,
            'title' => $c->title,
            'date' => $c->starts_at->toDateString(),
            'time' => $c->starts_at->format('H:i'),
            'starts_at' => $c->starts_at->format('Y-m-d H:i'),
            'poster' => $c->poster_path,
            'reminders' => $c->reminders ?? Coverage::DEFAULT_REMINDERS,
            'members' => $c->members->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'photo' => $u->photo])->values(),
            'done' => (bool) $c->done,
            'done_at' => $c->done_at?->format('Y-m-d H:i'),
            'done_by' => $c->doneBy?->name,
            'note' => $c->note,
            'created_by' => $c->creator?->name,
        ];
    }
}
