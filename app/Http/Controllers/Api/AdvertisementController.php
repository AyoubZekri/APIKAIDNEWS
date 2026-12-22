<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * «الإشهارات»: audiovisual ones (a contract: client, legal representative, address, phone, email, its end, its price)
 * and newspaper ones (a picture, client, phone, price, paid). Its rights: view, add, edit, delete (edit and delete in
 * the ten minutes after, a leader always).
 */
class AdvertisementController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'view'], ['ads', 'add'], ['ads', 'edit'], ['ads', 'delete']]);

        return response()->json([
            'data' => Advertisement::with('creator:id,first_name,last_name')->latest()->latest('id')->limit(2000)->get()
                ->map(fn (Advertisement $a) => $this->present($a, $me)),
        ]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'add']]);
        $ad = Advertisement::create($this->validated($request) + ['created_by' => $me->id]);
        if ($request->hasFile('image')) {
            $ad->update(['image' => $this->keep($request->file('image'), $ad)]);
        }

        return response()->json(['data' => $this->present($ad->fresh('creator'), $me)], 201);
    }

    public function update(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'edit']]);
        $ad = Advertisement::findOrFail((int) $request->input('id'));
        Leaders::guardEdit($me, $ad->created_at);
        $ad->update($this->validated($request, $ad->type));
        if ($request->hasFile('image')) {
            $this->drop($ad->image);
            $ad->update(['image' => $this->keep($request->file('image'), $ad)]);
        } elseif ($request->boolean('remove_image')) {
            $this->drop($ad->image);
            $ad->update(['image' => null]);
        }

        return response()->json(['data' => $this->present($ad->fresh('creator'), $me)]);
    }

    public function destroy(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'delete']]);
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:advertisements,id']);
        $list = Advertisement::whereIn('id', $request->ids)->get();
        foreach ($list as $a) {
            Leaders::guardEdit($me, $a->created_at);
        }
        $list->each(function (Advertisement $a) {
            $this->drop($a->image);
            $a->delete();
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    /** Its fields by its type ($type: an existing one keeps its own) */
    private function validated(Request $request, ?string $type = null): array
    {
        $type ??= (string) $request->input('type');
        $av = $type === 'audiovisual';
        $data = $request->validate([
            'type' => [$type ? 'nullable' : 'required', Rule::in(Advertisement::TYPES)],
            'name' => 'required|string|max:200',
            'legal_rep' => $av ? 'nullable|string|max:200' : 'prohibited',
            'address' => $av ? 'nullable|string|max:255' : 'prohibited',
            'phone' => 'nullable|string|max:40',
            'email' => $av ? 'nullable|email|max:150' : 'prohibited',
            'contract_end' => $av ? 'nullable|date' : 'prohibited',
            'price' => 'required|numeric|min:0|max:999999999',
            'paid' => $av ? 'prohibited' : 'nullable|numeric|min:0|lte:price',
            'image' => $av ? 'prohibited' : 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:5120',
        ], [
            'type.required' => 'اختر النوع',
            'name.required' => $av ? 'أدخل الاسم أو المؤسسة' : 'أدخل اسم العميل',
            'email.email' => 'البريد الإلكتروني غير صحيح',
            'price.required' => 'أدخل السعر',
            'price.numeric' => 'السعر غير صحيح',
            'paid.numeric' => 'المبلغ المدفوع غير صحيح',
            'paid.lte' => 'المبلغ المدفوع أكبر من السعر',
            'image.mimes' => 'صورة أو ملف PDF فقط',
            'image.max' => 'الملف أكبر من 5 ميغا',
        ]);
        unset($data['image']);
        $data['type'] = $type;

        return $data;
    }

    private function present(Advertisement $a, User $me): array
    {
        return [
            'id' => $a->id,
            'type' => $a->type,
            'name' => $a->name,
            'legal_rep' => $a->legal_rep,
            'address' => $a->address,
            'phone' => $a->phone,
            'email' => $a->email,
            'contract_end' => $a->contract_end?->format('Y-m-d'),
            'price' => (float) $a->price,
            'paid' => $a->paid === null ? null : (float) $a->paid,
            'image' => $a->image,
            'created_by' => $a->creator?->name,
            'created_at' => $a->created_at?->format('Y-m-d H:i'),
            // Until when it may still be edited or deleted (ms; null: always, a leader)
            'editable_until' => Leaders::editableUntil($me, $a->created_at),
        ];
    }

    private function keep(UploadedFile $file, Advertisement $a): string
    {
        $folder = public_path('uploads/ads');
        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = 'ad_' . $a->id . '_' . time() . '.' . $ext;
        $file->move($folder, $name);

        return asset('uploads/ads/' . $name);
    }

    private function drop(?string $link): void
    {
        if (! $link || ! str_contains($link, '/uploads/ads/')) {
            return;
        }
        $file = public_path('uploads/ads/' . basename(parse_url($link, PHP_URL_PATH) ?: ''));
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
