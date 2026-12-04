<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\RolePermissions;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), RolePermissions::SEE_ROLES);
        // Each role with how many accounts have it (and its section)
        return response()->json(Role::withCount('users')->orderBy('id')->get());
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['usersAndRoles', 'addRoles']]);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|string|in:full,partial',
            'permissions' => 'nullable|string',
            'user_ids' => 'sometimes|array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $role = Role::create(collect($validated)->except('user_ids')->all());
        if ($request->has('user_ids')) {
            $this->syncUsers($role, $validated['user_ids'] ?? [], $request->user());
        }

        return response()->json(['message' => 'Role created successfully', 'role' => $role], 201);
    }

    public function show(Request $request)
    {
        RolePermissions::require($request->user(), RolePermissions::SEE_ROLES);
        return response()->json(Role::with('users:id,first_name,last_name,email,role_id')->findOrFail($request->id));
    }

    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['usersAndRoles', 'editRoles']]);
        $role = Role::findOrFail($request->id);
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'type' => 'sometimes|string|in:full,partial',
            'permissions' => 'nullable|string',
            'user_ids' => 'sometimes|array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $role->update(collect($validated)->except('user_ids')->all());
        if ($request->has('user_ids')) {
            $this->syncUsers($role, $validated['user_ids'] ?? [], $request->user());
        }

        return response()->json(['message' => 'Role updated successfully', 'role' => $role]);
    }

    /**
     * The role's users, chosen from the role's window (as OEO's): the ones chosen take this role,
     * the ones taken off it are left without a role (never the one saving it, so nobody locks themselves out).
     */
    private function syncUsers(Role $role, array $userIds, ?User $actor): void
    {
        $ids = array_map('intval', $userIds);
        // Coming from another role (or none): their own permissions were for that one
        User::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('role_id')->orWhere('role_id', '!=', $role->id))
            ->update(['role_id' => $role->id, 'permissions' => null]);
        User::where('role_id', $role->id)
            ->whereNotIn('id', $ids)
            ->when($actor, fn ($q) => $q->where('id', '!=', $actor->id))
            ->update(['role_id' => null, 'permissions' => null]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['usersAndRoles', 'deleteRoles']]);
        $role = Role::findOrFail($request->id);
        // Its accounts stay, without a role (role_id is set to null)
        $role->delete();

        return response()->json(['message' => 'Role deleted successfully']);
    }
}
