<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * «العتاد» (OEO's page): each equipment with its picture, how many in all and in store, and its movements (who has
 * some: their member). Seen with «العتاد» or «عمليات العتاد» (whose form lists it); added, edited, deleted with its rights.
 */
class EquipmentController extends Controller
{
    public function index(Request $request)
    {
        RolePermissions::require($request->user(), [['equipment', 'view'], ['equipmentOperations', 'view']]);

        return response()->json(
            Equipment::with(['movements.operation.member:id,first_name,last_name,photo,position'])->orderBy('name')->get()
        );
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['equipment', 'add']]);
        $data = $this->validated($request);
        $data['available_quantity'] ??= $data['total_quantity'];
        if ($data['available_quantity'] > $data['total_quantity']) {
            throw ValidationException::withMessages(['available_quantity' => 'المتوفر أكثر من العدد الكلي']);
        }
        $equipment = Equipment::create($data + ['added_by' => $request->user()->id]);
        if ($request->hasFile('image')) {
            $equipment->update(['image' => $this->keep($request->file('image'), $equipment)]);
        }

        return response()->json(['message' => 'تمت إضافة العتاد', 'equipment' => $equipment], 201);
    }

    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['equipment', 'edit']]);
        $request->validate(['id' => 'required|exists:equipments,id']);
        $equipment = Equipment::findOrFail($request->id);
        $data = $this->validated($request);
        // What members still have stays lent out: the store is the new total less it
        $lent = $equipment->total_quantity - $equipment->available_quantity;
        if ($data['total_quantity'] < $lent) {
            throw ValidationException::withMessages(['total_quantity' => "العدد الكلي أقل من المعار حالياً ({$lent})"]);
        }
        $data['available_quantity'] = $data['total_quantity'] - $lent;
        $equipment->update($data);
        if ($request->hasFile('image')) {
            $this->drop($equipment->image);
            $equipment->update(['image' => $this->keep($request->file('image'), $equipment)]);
        }

        return response()->json(['message' => 'تم تعديل العتاد', 'equipment' => $equipment]);
    }

    /** Gone, with its movements and its picture */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['equipment', 'delete']]);
        $request->validate(['id' => 'required|exists:equipments,id']);
        $equipment = Equipment::findOrFail($request->id);
        $this->drop($equipment->image);
        $equipment->delete();

        return response()->json(['message' => 'تم حذف العتاد']);
    }

    private function validated(Request $request): array
    {
        // The picture is kept apart (its file, then its link)
        return collect($request->validate([
            'name' => 'required|string|max:255',
            'total_quantity' => 'required|integer|min:0',
            'available_quantity' => 'sometimes|integer|min:0',
            'image' => 'nullable|image|max:5120',
        ], [
            'name.required' => 'الاسم مطلوب',
            'image.image' => 'الصورة غير صالحة',
            'image.max' => 'الصورة كبيرة جداً (5 ميغا على الأكثر)',
        ]))->except('image')->all();
    }

    /** The picture kept in public/uploads/equipments: its link */
    private function keep(UploadedFile $file, Equipment $equipment): string
    {
        $folder = public_path('uploads/equipments');
        if (!is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = 'equipment_' . $equipment->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/equipments/' . $name);
    }

    /** An old picture's file, gone (only ours, in uploads/equipments) */
    private function drop(?string $link): void
    {
        if (!$link || !str_contains($link, '/uploads/equipments/')) {
            return;
        }
        $file = public_path('uploads/equipments/' . basename(parse_url($link, PHP_URL_PATH) ?: ''));
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
