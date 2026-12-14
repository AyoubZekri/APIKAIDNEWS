<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SharedPassword;
use App\Services\RolePermissions;
use Illuminate\Http\Request;

/**
 * «كلمات المرور»: the team's shared accounts. The list never carries the passwords: each is asked for alone
 * (/passwords/reveal), when it is shown or copied. Permission «passwords»: view (see and reveal), add, edit, delete.
 */
class SharedPasswordController extends Controller
{
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), [['passwords', 'view']]);
        $list = SharedPassword::with('editor:id,first_name,last_name')->orderBy('title')->get();

        return response()->json(['data' => $list->map(fn ($p) => $this->present($p))]);
    }

    /** One password, in clear */
    public function reveal(Request $request)
    {
        RolePermissions::require($request->user(), [['passwords', 'view']]);
        $item = SharedPassword::findOrFail((int) $request->input('id'));

        return response()->json(['password' => $item->password]);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['passwords', 'add']]);
        $data = $this->validated($request, true);
        $item = SharedPassword::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->present($item->load('editor'))]);
    }

    /** An empty password keeps the old one */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['passwords', 'edit']]);
        $item = SharedPassword::findOrFail((int) $request->input('id'));
        $data = $this->validated($request, false);
        if (($data['password'] ?? '') === '') {
            unset($data['password']);
        }
        $item->update($data + ['updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->present($item->load('editor'))]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['passwords', 'delete']]);
        SharedPassword::findOrFail((int) $request->input('id'))->delete();

        return response()->json(['ok' => true]);
    }

    private function validated(Request $request, bool $new): array
    {
        return $request->validate([
            'title' => 'required|string|max:120',
            'username' => 'nullable|string|max:190',
            'password' => ($new ? 'required' : 'nullable') . '|string|max:500',
            'url' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:500',
        ]);
    }

    private function present(SharedPassword $p): array
    {
        return [
            'id' => $p->id,
            'title' => $p->title,
            'username' => $p->username,
            'url' => $p->url,
            'note' => $p->note,
            'updated_by' => $p->editor ? ['id' => $p->editor->id, 'name' => $p->editor->name] : null,
            'updated_at' => $p->updated_at?->getTimestampMs(),
        ];
    }
}
