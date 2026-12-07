<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProgramEntry;
use App\Models\ProgramSeason;
use App\Models\ProgramSlot;
use App\Models\ProgramTemplate;
use App\Models\User;
use App\Services\ProgramTasks;
use App\Services\Push;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The program's templates (Ramadan, summer, winter…) and seasons. A template is a model week: its own slots and
 * activities (edited in the grid itself, on the week of 2000-01-01). A season is a template applied from one day to
 * another: its activities are copied into the grid for that time (each on its weekday, every week, until the season's
 * end); the usual activities are hidden then (no tasks), back after it. Changing the template later does not change a
 * season already applied (its copies); cancelling a season takes its activities away.
 */
class ProgramTemplateController extends Controller
{
    private const COLORS = ['green', 'amber', 'blue', 'teal', 'red', 'purple', 'gray'];

    /** The templates (each with how many activities and slots), and the seasons (the latest first) */
    public function index(Request $request)
    {
        $this->allow($request);

        return response()->json([
            'templates' => ProgramTemplate::withCount(['entries', 'slots'])->orderBy('id')->get()
                ->map(fn (ProgramTemplate $t) => $this->present($t)),
            'seasons' => ProgramSeason::with('template')->orderByDesc('from_date')->get()
                ->map(fn (ProgramSeason $s) => ProgramController::presentSeason($s)),
        ]);
    }

    /**
     * A new template (its slots: the usual grid's, to change in it), or one renamed / recoloured. «from_date»: made
     * from the week of that day as the grid shows it (its activities, each on its weekday).
     */
    public function save(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'id' => 'nullable|integer|exists:program_templates,id',
            'name' => 'required|string|max:60',
            'color' => 'nullable|in:' . implode(',', self::COLORS),
            'from_date' => 'nullable|date',
            'copy_of' => 'nullable|integer|exists:program_templates,id',
        ], ['name.required' => 'اكتب اسم النموذج']);

        if (!empty($data['id'])) {
            $template = ProgramTemplate::findOrFail($data['id']);
            $template->update(['name' => $data['name'], 'color' => $data['color'] ?? $template->color]);

            return response()->json(['template' => $this->present($template->loadCount(['entries', 'slots']))]);
        }

        $template = DB::transaction(function () use ($data, $request) {
            $template = ProgramTemplate::create([
                'name' => $data['name'], 'color' => $data['color'] ?? 'green', 'created_by' => $request->user()->id,
            ]);
            if (!empty($data['copy_of'])) {
                $this->copyTemplate(ProgramTemplate::findOrFail($data['copy_of']), $template, $request->user()->id);
            } else {
                $map = $this->copySlots(ProgramSlot::ofGroup(null), $template->id);
                if (!empty($data['from_date'])) {
                    $this->copyWeek(Carbon::parse($data['from_date']), $template, $map, $request->user()->id);
                }
            }

            return $template;
        });

        return response()->json(['template' => $this->present($template->loadCount(['entries', 'slots']))], 201);
    }

    /** A template thrown away: not while seasons use it */
    public function destroy(Request $request)
    {
        $this->allow($request);
        $template = ProgramTemplate::findOrFail($request->validate(['id' => 'required|integer'])['id']);
        if ($template->seasons()->exists()) {
            return response()->json(['message' => 'هذا النموذج مطبّق في مواسم، احذف مواسمه أولاً'], 422);
        }
        $template->delete();

        return response()->json(['message' => 'تم الحذف']);
    }

    /** What applying a template from one day to another would do: its activities there, the members gone, a clash */
    public function preview(Request $request)
    {
        $this->allow($request);
        [$template, $from, $to] = $this->period($request);

        return response()->json($this->plan($template, $from, $to) + ['clash' => $this->clash($from, $to)]);
    }

    /** A template applied from one day to another: a season */
    public function apply(Request $request)
    {
        $this->allow($request);
        [$template, $from, $to] = $this->period($request);
        if ($clash = $this->clash($from, $to)) {
            return response()->json(['message' => $clash], 422);
        }
        $plan = $this->plan($template, $from, $to);

        $season = DB::transaction(function () use ($template, $from, $to, $request) {
            $season = ProgramSeason::create([
                'template_id' => $template->id, 'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
                'created_by' => $request->user()->id,
            ]);
            ProgramTasks::forgetSeasons();
            // The usual activities' unfinished tasks of those days go (they are hidden then)
            $this->forgetUsualTasks($from, $to);
            foreach ($this->landing($template, $from, $to) as [$item, $first]) {
                $entry = ProgramEntry::create([
                    'season_id' => $season->id, 'date' => $first->toDateString(), 'until' => $to->toDateString(),
                    'user_id' => $item->user_id, 'slot_id' => $item->slot_id, 'span' => $item->span,
                    'type' => $item->type ?: 'other', 'title' => $item->title, 'alert_offset' => $item->alert_offset,
                    'nature' => $item->nature, 'created_by' => $request->user()->id,
                ]);
                ProgramTasks::ensureAhead($entry->load('occurrences'));
            }

            return $season;
        });
        // Every member with activities in it is told (its first day opens with the notification)
        Push::send(
            $season->entries()->distinct()->pluck('user_id'),
            "برنامج {$template->name}",
            "تمت إضافة برنامج {$template->name}، لديك أنشطة فيه",
            ['link' => '/program?date=' . $from->toDateString()],
        );

        return response()->json(['season' => ProgramController::presentSeason($season->load('template'))] + $plan, 201);
    }

    /**
     * A season's days changed: its activities follow — those that began with it begin on the new first day (their
     * weekday), the others keep their day unless now before it; all end on the new last day (none left after it). Its
     * activities' tasks, and the usual ones', follow.
     */
    public function updateSeason(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'id' => 'required|integer|exists:program_seasons,id',
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ], ['to.after_or_equal' => 'تاريخ النهاية بعد تاريخ البداية']);
        $season = ProgramSeason::findOrFail($data['id']);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->startOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'الموسم سنة على الأكثر');
        if ($clash = $this->clash($from, $to, $season->id)) {
            return response()->json(['message' => $clash], 422);
        }
        $oldFrom = $season->from_date->copy()->startOfDay();
        $oldTo = $season->to_date->toDateString();

        DB::transaction(function () use ($season, $from, $to, $oldFrom, $oldTo) {
            $season->update(['from_date' => $from->toDateString(), 'to_date' => $to->toDateString()]);
            ProgramTasks::forgetSeasons();
            $season->entries()->get()->each(function (ProgramEntry $e) use ($from, $to, $oldFrom, $oldTo) {
                $first = $e->date->copy()->startOfDay();
                // Began with the season (its first week): on the new first week; else not before the new first day
                if ($first->lt($oldFrom->copy()->addDays(7)) || $first->lt($from)) {
                    $first = $from->copy()->addDays(($e->date->dayOfWeek - $from->dayOfWeek + 7) % 7);
                }
                $until = !$e->until || $e->until->toDateString() === $oldTo || $e->until->gt($to) ? $to->copy() : $e->until->copy();
                if ($first->gt($until)) {
                    ProgramTasks::forgetFrom($e);
                    $e->delete();

                    return;
                }
                // Its days out of the season now: their unfinished tasks and their own marks go
                $e->occurrences()->where(fn ($q) => $q->whereDate('date', '<', $first->toDateString())->orWhereDate('date', '>', $until->toDateString()))
                    ->with('task')->get()->each(function ($occ) {
                        if ($occ->task && $occ->task->isOpen()) {
                            $occ->task->forceDelete();
                        }
                        $occ->delete();
                    });
                $e->update(['date' => $first->toDateString(), 'until' => $until->toDateString()]);
                ProgramTasks::resync($e->fresh());
            });
            // The usual activities: none on the season's days, back on the others
            $this->forgetUsualTasks($from, $to);
        });
        ProgramTasks::generate();

        return response()->json(['season' => ProgramController::presentSeason($season->fresh()->load('template'))]);
    }

    /** A season cancelled: its activities go (their unfinished tasks too), the usual ones come back */
    public function destroySeason(Request $request)
    {
        $this->allow($request);
        $season = ProgramSeason::findOrFail($request->validate(['id' => 'required|integer'])['id']);
        DB::transaction(function () use ($season) {
            $season->entries()->get()->each(function (ProgramEntry $e) {
                ProgramTasks::forgetFrom($e);
                $e->delete();
            });
            $season->delete();
        });
        ProgramTasks::forgetSeasons();
        // The usual activities' tasks of the coming days, back
        ProgramTasks::generate();

        return response()->json(['message' => 'تم إلغاء الموسم']);
    }

    // ── Helpers ──

    private function allow(Request $request): void
    {
        abort_unless(RolePermissions::can($request->user(), 'program', 'templates'), 403, 'ليست لديك صلاحية');
    }

    private function present(ProgramTemplate $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'color' => $t->color,
            'entries' => (int) ($t->entries_count ?? 0), 'slots' => (int) ($t->slots_count ?? 0),
        ];
    }

    /** The template and the days asked (at most a year) */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'template_id' => 'required|integer|exists:program_templates,id',
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ], ['to.after_or_equal' => 'تاريخ النهاية بعد تاريخ البداية']);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->startOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'الموسم سنة على الأكثر');

        return [ProgramTemplate::findOrFail($data['template_id']), $from, $to];
    }

    /** Another season on some of those days */
    private function clash(Carbon $from, Carbon $to, ?int $except = null): ?string
    {
        $other = ProgramSeason::with('template')->when($except, fn ($q) => $q->whereKeyNot($except))
            ->where('from_date', '<=', $to->toDateString())
            ->where('to_date', '>=', $from->toDateString())->first();

        return $other ? "يتداخل مع موسم «{$other->template?->name}» ({$other->from_date->format('d/m/Y')} – {$other->to_date->format('d/m/Y')})" : null;
    }

    /** The template's activities that land in the season (an active member's), each with its first day there */
    private function landing(ProgramTemplate $template, Carbon $from, Carbon $to): Collection
    {
        $active = $this->activeMembers();

        return $template->entries()->get()
            ->filter(fn (ProgramEntry $e) => $active->contains($e->user_id))
            ->map(fn (ProgramEntry $e) => [$e, $from->copy()->addDays(($e->date->dayOfWeek - $from->dayOfWeek + 7) % 7)])
            ->filter(fn ($pair) => $pair[1]->lte($to))
            ->values();
    }

    /** How many activities land, and the members gone (their activities left out) */
    private function plan(ProgramTemplate $template, Carbon $from, Carbon $to): array
    {
        $active = $this->activeMembers();
        $gone = $template->entries()->with('user:id,first_name,last_name')->get()
            ->reject(fn (ProgramEntry $e) => $active->contains($e->user_id))
            ->map(fn (ProgramEntry $e) => $e->user?->name)->filter()->unique()->values();

        return [
            'template' => $this->present($template->loadCount(['entries', 'slots'])),
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'count' => $this->landing($template, $from, $to)->count(),
            'missing' => $gone,
        ];
    }

    private function activeMembers(): Collection
    {
        return User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->pluck('id');
    }

    /** The usual activities' unfinished tasks from one day to another */
    private function forgetUsualTasks(Carbon $from, Carbon $to): void
    {
        ProgramEntry::whereNull('template_id')->whereNull('season_id')
            ->where('date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', $from->toDateString()))
            ->get()
            ->each(function (ProgramEntry $e) use ($from, $to) {
                $e->occurrences()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->with('task')->get()
                    ->each(function ($occ) {
                        if ($occ->task && $occ->task->isOpen()) {
                            $occ->task->forceDelete();
                        }
                    });
            });
    }

    /** Slots copied into a template; old id → new id (and by position, for slots of another group) */
    private function copySlots(Collection $slots, int $templateId): array
    {
        $map = ['ids' => [], 'order' => []];
        foreach ($slots->values() as $i => $s) {
            $new = ProgramSlot::create([
                'template_id' => $templateId, 'label' => $s->label, 'start_time' => $s->start_time,
                'end_time' => $s->end_time, 'position' => $i,
            ]);
            $map['ids'][$s->id] = $new->id;
            $map['order'][] = $new->id;
        }

        return $map;
    }

    /** A template copied: its slots and activities */
    private function copyTemplate(ProgramTemplate $source, ProgramTemplate $target, int $by): void
    {
        $map = $this->copySlots(ProgramSlot::ofGroup($source->id), $target->id);
        $source->entries()->get()->each(function (ProgramEntry $e) use ($target, $map, $by) {
            if (!isset($map['ids'][$e->slot_id])) {
                return;
            }
            ProgramEntry::create([
                'template_id' => $target->id, 'date' => $e->date->toDateString(), 'user_id' => $e->user_id,
                'slot_id' => $map['ids'][$e->slot_id], 'span' => $e->span, 'type' => $e->type, 'title' => $e->title,
                'alert_offset' => $e->alert_offset, 'nature' => $e->nature, 'created_by' => $by,
            ]);
        });
    }

    /** The week of a day (Saturday → Friday), as the grid shows it, into a template's model week */
    private function copyWeek(Carbon $day, ProgramTemplate $template, array $map, int $by): void
    {
        $from = $day->copy()->subDays(($day->dayOfWeek + 1) % 7)->startOfDay();
        $shown = app(ProgramController::class)->between($from, $from->copy()->addDays(6), null);
        $model = Carbon::parse(ProgramController::MODEL_WEEK);
        foreach ($shown as $e) {
            $slotId = $map['ids'][$e['slot_id']] ?? $this->byPosition($e['slot_id'], $map);
            if (!$slotId) {
                continue;
            }
            $date = Carbon::parse($e['date']);
            ProgramEntry::create([
                'template_id' => $template->id, 'date' => $model->copy()->addDays(($date->dayOfWeek + 1) % 7)->toDateString(),
                'user_id' => $e['user_id'], 'slot_id' => $slotId, 'span' => $e['span'], 'type' => $e['type'] ?: 'other',
                'title' => $e['title'], 'alert_offset' => $e['alert_offset'], 'nature' => $e['nature'], 'created_by' => $by,
            ]);
        }
    }

    /** A slot of another group (a season's): the new slot at its place in its own list */
    private function byPosition(int $slotId, array $map): ?int
    {
        $slot = ProgramSlot::find($slotId);
        if (!$slot) {
            return null;
        }
        $i = ProgramSlot::ofGroup($slot->template_id)->search(fn ($s) => $s->id === $slot->id);

        return $i === false || !$map['order'] ? null : $map['order'][min($i, count($map['order']) - 1)];
    }
}
