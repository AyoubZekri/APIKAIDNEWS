<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Honor;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «سجلّ الوفاء والتحفيز»: a member, or a person or an organisation from outside, what they gave, the appreciation
 * they received, and its day. Its rights: view, add, edit, delete.
 */
class HonorController extends Controller
{
    private const WITH = ['member:id,first_name,last_name'];

    public function index(Request $request)
    {
        $this->allow($request, 'view');

        return response()->json([
            'data' => Honor::with(self::WITH)->orderByDesc('honored_on')->orderByDesc('id')->get()
                ->map(fn (Honor $h) => $this->present($h, $request->user())),
        ]);
    }

    /** The members the form picks from */
    public function options(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['honors', 'add'], ['honors', 'edit']]);

        return response()->json(['data' => [
            'members' => User::orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
        ]]);
    }

    public function store(Request $request)
    {
        $this->allow($request, 'add');
        $honor = Honor::create($this->validated($request) + ['created_by' => $request->user()->id]);

        return response()->json(['data' => $this->present($honor->fresh(self::WITH), $request->user())], 201);
    }

    public function update(Request $request)
    {
        $this->allow($request, 'edit');
        $honor = Honor::findOrFail((int) $request->input('id'));
        Leaders::guardEdit($request->user(), $honor->created_at);
        $honor->update($this->validated($request, $honor));

        return response()->json(['data' => $this->present($honor->fresh(self::WITH), $request->user())]);
    }

    /** One or several; anyone but a leader: only those added in the last ten minutes. Answers which are gone */
    public function destroy(Request $request)
    {
        $this->allow($request, 'delete');
        $data = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);
        $ids = Honor::whereIn('id', $data['ids'])->get()
            ->filter(fn (Honor $h) => Leaders::canEdit($request->user(), $h->created_at))->pluck('id')->values();
        Honor::whereIn('id', $ids)->delete();

        return response()->json(['ids' => $ids]);
    }

    private function allow(Request $request, string $action): void
    {
        RolePermissions::require($request->user(), [['honors', $action]]);
    }

    private function validated(Request $request, ?Honor $honor = null): array
    {
        // A member deleted since: their line can still be edited, with the name it kept
        $gone = $honor && $honor->is_member && !$honor->member_id;

        $data = $request->validate([
            'kind' => ['required', Rule::in(Honor::KINDS)],
            'is_member' => 'required|boolean',
            'member_id' => [Rule::requiredIf(fn () => $request->boolean('is_member') && !$gone), 'nullable', 'integer', 'exists:users,id'],
            'name' => [Rule::requiredIf(fn () => !$request->boolean('is_member')), 'nullable', 'string', 'max:255'],
            'contribution' => 'required|string|max:5000',
            'appreciation' => 'required|string|max:255',
            'honored_on' => 'required|date_format:Y-m-d',
        ], [
            'kind.*' => 'اختر وفاء أو تحفيز',
            'is_member.*' => 'اختر من الداخل أو من الخارج',
            'member_id.*' => 'اختر العضو',
            'name.required' => 'اكتب الاسم أو المؤسسة',
            'contribution.required' => 'اكتب ماذا قدّم',
            'appreciation.required' => 'اكتب نوع التقدير',
            'honored_on.*' => 'اختر تاريخ التكريم',
        ]);

        $inside = $request->boolean('is_member');
        $member = $inside && !empty($data['member_id']) ? User::find($data['member_id']) : null;

        return [
            'kind' => $data['kind'],
            'is_member' => $inside,
            'member_id' => $member?->id,
            'name' => $member ? $member->name : ($inside ? $honor->name : trim($data['name'])),
            'contribution' => trim($data['contribution']),
            'appreciation' => trim($data['appreciation']),
            'honored_on' => $data['honored_on'],
        ];
    }

    private function present(Honor $h, User $me): array
    {
        return [
            'id' => $h->id,
            'kind' => $h->kind,
            'is_member' => $h->is_member,
            'member_id' => $h->member_id,
            'name' => $h->member?->name ?: $h->name,
            // The signed-in user is the one honoured: not alerted of it before its day
            'mine' => $h->member_id !== null && (int) $h->member_id === (int) $me->id,
            'contribution' => $h->contribution,
            'appreciation' => $h->appreciation,
            'date' => $h->honored_on->format('Y-m-d'),
            // Until when it may still be edited or deleted (ms; null: always, a leader)
            'editable_until' => Leaders::editableUntil($me, $h->created_at),
        ];
    }
}
