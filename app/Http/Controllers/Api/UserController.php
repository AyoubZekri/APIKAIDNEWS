<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The members and their accounts (one table, users): the members page and the users page both use it.
 * Same as OEO's members: the photo, the information, the three fixed documents and the other ones.
 */
class UserController extends Controller
{
    /** The three fixed documents, beside the other ones (member_documents) */
    private const FILES = ['national_id_document', 'medical_certificate', 'insurance_document'];

    public function index(Request $request)
    {
        RolePermissions::require($request->user(), RolePermissions::SEE_USERS);

        return response()->json(
            User::with(['role:id,name,type', 'documents', 'addedBy:id,first_name,last_name'])->orderByDesc('id')->get()
        );
    }

    public function show(Request $request)
    {
        RolePermissions::require($request->user(), RolePermissions::SEE_USERS);

        return response()->json(User::with(['role', 'documents'])->findOrFail($request->id));
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['members', 'add'], ['usersAndRoles', 'addUsers']]);
        $validated = $request->validate($this->rules(null));
        // Empty: a random one, shown once in the answer
        $plain = $validated['password'] ?? Str::password(10, symbols: false);
        $validated = $this->clean($validated);
        $validated = $this->storeFiles($request, $validated);
        $validated['added_by'] = $request->user()?->id;
        $validated['status'] = $validated['status'] ?? 'active';

        $email = trim((string) ($validated['email'] ?? ''));
        $user = DB::transaction(function () use ($validated, $plain, $request, $email) {
            $user = new User($validated);
            // No email: a temporary one, then kaidnews<id>@kaidnews.com once the id is known
            $user->email = $email !== '' ? $email : 'new-' . Str::uuid() . '@' . User::DEFAULT_EMAIL_DOMAIN;
            $user->setPasswordWithCopy($plain);
            $user->save();
            if ($email === '') {
                $user->email = User::defaultEmail($user->id);
                $user->save();
            }
            $this->saveDocuments($user, $request);
            return $user;
        });

        return response()->json([
            'message' => 'User created successfully',
            'user' => $user->fresh(['role', 'documents']),
            'account' => ['email' => $user->email, 'password' => $plain],
        ], 201);
    }

    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['members', 'edit'], ['usersAndRoles', 'editUsers']]);
        $request->validate(['id' => 'required|exists:users,id']);
        $user = User::findOrFail($request->id);

        $validated = $request->validate($this->rules($user));
        $plain = $validated['password'] ?? null;
        $removePhoto = $request->boolean('remove_photo');
        $validated = $this->clean($validated);
        $old = $user->only(array_merge(['photo'], self::FILES));
        $validated = $this->storeFiles($request, $validated);
        if ($removePhoto && !$request->hasFile('photo')) {
            $validated['photo'] = null;
        }
        // The email emptied: back to the default one
        if (array_key_exists('email', $validated) && trim((string) $validated['email']) === '') {
            $validated['email'] = User::defaultEmail($user->id);
        }
        // Another role: their own permissions were for the old one
        if (array_key_exists('role_id', $validated) && (string) $validated['role_id'] !== (string) $user->role_id) {
            $user->permissions = null;
        }

        DB::transaction(function () use ($user, $validated, $plain, $request) {
            $user->fill($validated);
            if ($plain) {
                $user->setPasswordWithCopy($plain);
            }
            $user->save();
            $this->saveDocuments($user, $request);
        });

        // Replaced (or removed) files are deleted from storage
        foreach ($old as $field => $path) {
            if ($path && array_key_exists($field, $validated) && $validated[$field] !== $path) {
                Storage::disk('public')->delete($path);
            }
        }

        return response()->json(['message' => 'User updated successfully', 'user' => $user->fresh(['role', 'documents'])]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['members', 'delete'], ['usersAndRoles', 'deleteUsers']]);
        $user = User::with('documents')->findOrFail($request->id);
        if ((int) $user->id === (int) $request->user()->id) {
            return response()->json(['message' => 'لا يمكنك حذف حسابك الحالي'], 422);
        }
        $files = array_filter(array_merge(
            [$user->photo],
            array_map(fn ($f) => $user->{$f}, self::FILES),
            $user->documents->pluck('file')->all(),
        ));
        $user->tokens()->delete();
        $user->delete();
        Storage::disk('public')->delete($files);

        return response()->json(['message' => 'User deleted successfully']);
    }

    /** The account's password in clear, for those allowed to edit users (null: set before copies were kept) */
    public function password(Request $request)
    {
        if (!RolePermissions::can($request->user(), 'usersAndRoles', 'editUsers')) {
            return response()->json(['message' => 'لا تملك صلاحية عرض كلمات المرور'], 403);
        }
        $user = User::findOrFail($request->input('id'));

        return response()->json(['status' => 'success', 'password' => $user->passwordCopy()]);
    }

    /** A new random password for the account, returned so it can be handed to its owner */
    public function generatePassword(Request $request)
    {
        if (!RolePermissions::can($request->user(), 'usersAndRoles', 'editUsers')) {
            return response()->json(['message' => 'لا تملك صلاحية تغيير كلمات المرور'], 403);
        }
        $user = User::findOrFail($request->input('id'));
        $plain = Str::password(10, symbols: false);
        $user->setPasswordWithCopy($plain);
        $user->save();

        return response()->json(['status' => 'success', 'password' => $plain]);
    }

    /**
     * A user's own permissions, in place of their role's (null: back to the role's). One's own too, with
     * the roles' right, which they keep (or they could not come back); «القائد»: always, even without it.
     */
    public function permissions(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate(['id' => 'required|integer|exists:users,id', 'permissions' => 'nullable|string']);
        $self = (int) $data['id'] === (int) $actor->id;
        $leaderSelf = $self && Leaders::isLeader($actor);
        if (!$leaderSelf && !RolePermissions::can($actor, 'usersAndRoles', 'editRoles')) {
            return response()->json(['message' => 'ليست لديك صلاحية تعديل الأدوار'], 403);
        }
        $user = User::findOrFail($data['id']);
        $user->permissions = $data['permissions'] ?? null;
        if ($self && !$leaderSelf && !(RolePermissions::can($user, 'usersAndRoles', 'editRoles') && RolePermissions::canAny($user, RolePermissions::SEE_ROLES))) {
            return response()->json(['message' => 'لا يمكنك نزع صلاحية تعديل الأدوار من نفسك'], 422);
        }
        $user->save();

        return response()->json(['message' => 'تم الحفظ', 'permissions' => $user->permissions]);
    }

    private function rules(?User $user): array
    {
        $creating = $user === null;
        $doc = 'nullable|file|mimes:pdf,jpeg,png,jpg,webp|max:5120';

        return [
            // Empty: the default one, kaidnews<id>@kaidnews.com
            'email' => ['nullable', 'email', 'max:255', function ($attribute, $value, $fail) use ($user) {
                if ($value && User::emailTaken($value, $user?->id)) {
                    $fail('هذا البريد الإلكتروني مستعمل في حساب آخر');
                }
            }],
            'password' => 'nullable|string|min:6|max:50',
            'role_id' => 'nullable|exists:roles,id',
            'first_name' => ($creating ? 'required' : 'sometimes') . '|string|max:255',
            'last_name' => ($creating ? 'required' : 'sometimes') . '|string|max:255',
            'national_id' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:255',
            'birth_date' => 'nullable|date',
            'place_of_birth' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'position' => 'nullable|string|max:255',
            'status' => 'nullable|string|in:active,inactive,suspended',
            'photo' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp|max:5120',
            'remove_photo' => 'sometimes|boolean',
            'national_id_document' => $doc,
            'medical_certificate' => $doc,
            'insurance_document' => $doc,
            // Other documents: each a name and its file; and (editing) the ones taken off
            'extra_documents' => 'sometimes|array',
            'extra_documents.*.name' => 'required|string|max:255',
            'extra_documents.*.file' => 'required|file|mimes:pdf,jpeg,png,jpg,webp|max:5120',
            'remove_documents' => 'sometimes|array',
            'remove_documents.*' => 'integer',
        ];
    }

    /** What is not a column of the table (handled on its own) */
    private function clean(array $validated): array
    {
        unset($validated['password'], $validated['remove_photo'], $validated['extra_documents'], $validated['remove_documents']);
        return $validated;
    }

    /** The photo and the three fixed documents, stored; the validated fields get their paths */
    private function storeFiles(Request $request, array $validated): array
    {
        foreach (array_merge(['photo'], self::FILES) as $field) {
            if ($request->hasFile($field)) {
                $validated[$field] = $request->file($field)->store($field === 'photo' ? 'photos' : 'documents', 'public');
            } else {
                unset($validated[$field]);
            }
        }
        return $validated;
    }

    /** The other documents: the new ones (a name and a file each) stored, the removed ones deleted */
    private function saveDocuments(User $user, Request $request): void
    {
        foreach ((array) $request->input('extra_documents', []) as $i => $doc) {
            $file = $request->file("extra_documents.$i.file");
            if (!$file) {
                continue;
            }
            $user->documents()->create([
                'name' => trim((string) ($doc['name'] ?? '')) ?: 'وثيقة',
                'file' => $file->store('documents', 'public'),
            ]);
        }
        $remove = array_map('intval', (array) $request->input('remove_documents', []));
        if ($remove) {
            $user->documents()->whereIn('id', $remove)->get()->each(function ($doc) {
                Storage::disk('public')->delete($doc->file);
                $doc->delete();
            });
        }
    }
}
