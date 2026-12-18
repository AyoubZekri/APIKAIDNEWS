<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Models\EquipmentOperation;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «عمليات العتاد» (OEO's page): equipment handed to a member on a date (each item with its quantity and its state),
 * then given back item by item (its date and state). The store's count follows: less when handed, more when returned.
 */
class EquipmentOperationController extends Controller
{
    /** The operations, newest first, and the members one can hand equipment to */
    public function index(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['equipmentOperations', 'view']]);

        return response()->json([
            'data' => EquipmentOperation::with(['member:id,first_name,last_name,photo,position', 'movements.equipment', 'addedBy:id,first_name,last_name'])
                ->orderByDesc('operation_date')->orderByDesc('id')->get(),
            'members' => User::where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->whereNotIn('id', Leaders::hiddenFor($me))
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name', 'photo', 'position']),
        ]);
    }

    public function store(Request $request)
    {
        RolePermissions::require($request->user(), [['equipmentOperations', 'handover']]);
        $data = $this->validated($request);

        $operation = DB::transaction(function () use ($data, $request) {
            $operation = EquipmentOperation::create([
                'member_id' => $data['member_id'],
                'operation_date' => $data['operation_date'],
                'added_by' => $request->user()->id,
            ]);
            $this->hand($operation, $data['items'], $data['operation_date']);

            return $operation;
        });

        return response()->json(['message' => 'تم تسليم العتاد', 'operation' => $operation->load('movements.equipment')], 201);
    }

    /** Its member, date and items written again: the old items back in store first, then the new ones handed */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['equipmentOperations', 'edit']]);
        $request->validate(['id' => 'required|exists:equipment_operations,id']);
        $data = $this->validated($request);

        $operation = DB::transaction(function () use ($data, $request) {
            $operation = EquipmentOperation::with('movements')->lockForUpdate()->findOrFail($request->id);
            $this->restock($operation);
            $operation->movements()->delete();
            $operation->update(['member_id' => $data['member_id'], 'operation_date' => $data['operation_date']]);
            $this->hand($operation, $data['items'], $data['operation_date']);

            return $operation;
        });

        return response()->json(['message' => 'تم تعديل العملية', 'operation' => $operation->load('movements.equipment')]);
    }

    /** Gone: what was still with the member back in store */
    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['equipmentOperations', 'delete']]);
        $request->validate(['id' => 'required|exists:equipment_operations,id']);

        DB::transaction(function () use ($request) {
            $operation = EquipmentOperation::with('movements')->lockForUpdate()->findOrFail($request->id);
            $this->restock($operation);
            $operation->movements()->delete();
            $operation->delete();
        });

        return response()->json(['message' => 'تم حذف العملية']);
    }

    /** One item given back: its date and state, its quantity back in store */
    public function returnEquipment(Request $request)
    {
        RolePermissions::require($request->user(), [['equipmentOperations', 'return']]);
        $data = $request->validate([
            'movement_id' => 'required|exists:equipment_movements,id',
            'return_date' => 'required|date',
            'return_condition' => 'required|string|max:255',
        ], ['return_condition.required' => 'الحالة عند الإرجاع مطلوبة']);

        DB::transaction(function () use ($data) {
            $movement = EquipmentMovement::lockForUpdate()->findOrFail($data['movement_id']);
            if ($movement->movement_status === EquipmentMovement::RETURNED) {
                throw ValidationException::withMessages(['movement_id' => 'هذا العتاد أُرجع من قبل']);
            }
            $movement->update([
                'movement_status' => EquipmentMovement::RETURNED,
                'return_date' => $data['return_date'],
                'return_condition' => $data['return_condition'],
            ]);
            Equipment::whereKey($movement->equipment_id)->increment('available_quantity', $movement->quantity);
        });

        return response()->json(['message' => 'تم إرجاع العتاد']);
    }

    /** A return taken back: the item with the member again (if the store still has it) */
    public function undoReturnEquipment(Request $request)
    {
        RolePermissions::require($request->user(), [['equipmentOperations', 'return']]);
        $data = $request->validate(['movement_id' => 'required|exists:equipment_movements,id']);

        DB::transaction(function () use ($data) {
            $movement = EquipmentMovement::lockForUpdate()->findOrFail($data['movement_id']);
            if ($movement->movement_status !== EquipmentMovement::RETURNED) {
                return;
            }
            $equipment = Equipment::lockForUpdate()->findOrFail($movement->equipment_id);
            if ($equipment->available_quantity < $movement->quantity) {
                throw ValidationException::withMessages(['movement_id' => "الكمية غير متوفرة في المخزن ({$equipment->name})"]);
            }
            $movement->update(['movement_status' => EquipmentMovement::HANDED, 'return_date' => null, 'return_condition' => null]);
            $equipment->decrement('available_quantity', $movement->quantity);
        });

        return response()->json(['message' => 'تم التراجع عن الإرجاع']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'member_id' => 'required|exists:users,id',
            'operation_date' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.equipment_id' => 'required|exists:equipments,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.condition' => 'required|string|max:255',
        ], [
            'member_id.required' => 'اختر العضو',
            'operation_date.required' => 'التاريخ مطلوب',
            'items.required' => 'أضف عتاداً واحداً على الأقل',
            'items.min' => 'أضف عتاداً واحداً على الأقل',
            'items.*.condition.required' => 'حالة العتاد مطلوبة',
        ]);
    }

    /** The items handed: each taken from the store (enough of it, or nothing is saved) */
    private function hand(EquipmentOperation $operation, array $items, string $date): void
    {
        foreach ($items as $item) {
            $equipment = Equipment::lockForUpdate()->findOrFail($item['equipment_id']);
            if ($equipment->available_quantity < $item['quantity']) {
                throw ValidationException::withMessages(['items' => "الكمية المطلوبة من «{$equipment->name}» غير متوفرة (المتوفر {$equipment->available_quantity})"]);
            }
            $operation->movements()->create([
                'equipment_id' => $equipment->id,
                'quantity' => $item['quantity'],
                'movement_status' => EquipmentMovement::HANDED,
                'delivery_date' => $date,
                'delivery_condition' => $item['condition'],
            ]);
            $equipment->decrement('available_quantity', $item['quantity']);
        }
    }

    /** What the member still has, back in store */
    private function restock(EquipmentOperation $operation): void
    {
        foreach ($operation->movements as $movement) {
            if ($movement->movement_status === EquipmentMovement::HANDED) {
                Equipment::whereKey($movement->equipment_id)->increment('available_quantity', $movement->quantity);
            }
        }
    }
}
