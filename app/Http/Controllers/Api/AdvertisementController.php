<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\User;
use App\Services\Leaders;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * «الإشهارات»: audiovisual ones (a contract: client, legal representative, address, phone, email, its end, its price)
 * and newspaper ones (a picture or file, client, phone, price); both with what was paid. Its rights: view, add, edit,
 * pay (a payment added to what was paid), delete (edit and delete in the ten minutes after, a leader always).
 */
class AdvertisementController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'view'], ['ads', 'add'], ['ads', 'edit'], ['ads', 'pay'], ['ads', 'delete']]);

        return response()->json([
            'data' => Advertisement::with('creator:id,first_name,last_name')->latest()->latest('id')->limit(2000)->get()
                ->map(fn (Advertisement $a) => $this->present($a, $me)),
            // Where a payment is received (the pay dialog's choice)
            'funds' => $this->funds(),
        ]);
    }

    /** «مستحقات غير مستلمة» (on the debts and finance pages): the ads with something still to pay */
    public function receivables(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['debts', 'view'], ['dashboard', 'viewDebts'], ['ads', 'view'], ['ads', 'pay'], ['ads', 'edit']]);

        return response()->json([
            'data' => Advertisement::whereRaw('COALESCE(paid, 0) < price')->latest()->latest('id')->limit(2000)->get()
                ->map(fn (Advertisement $a) => $this->present($a, $me)),
            'funds' => $this->funds(),
        ]);
    }

    /** Money received for an ad: a deposit (إيداع) in the fund, counted with «المداخيل» */
    private function deposit(Advertisement $ad, float $amount, int $fundId, User $me, ?string $date = null): void
    {
        $fund = Fund::lockForUpdate()->findOrFail($fundId);
        FundTransaction::create([
            'fund_id' => $fund->id,
            'type' => 'إيداع',
            'amount' => $amount,
            'transaction_date' => $date ?: now()->toDateString(),
            'description' => 'إشهار (' . ($ad->type === 'newspaper' ? 'جريدة' : 'سمعي بصري') . '): ' . $ad->name,
            'created_by' => $me->id,
        ]);
        $fund->current_balance = round((float) $fund->current_balance + $amount, 2);
        $fund->save();
    }

    private function funds()
    {
        return Fund::orderBy('name')->get(['id', 'name'])->map(fn (Fund $f) => ['id' => $f->id, 'name' => $f->name]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'add']]);
        $data = $this->validated($request);
        // Something paid already: it comes into a fund (an income), so the fund is needed
        $paid = round((float) ($data['paid'] ?? 0), 2);
        if ($paid > 0) {
            $request->validate(['fund_id' => 'required|integer|exists:funds,id'], [
                'fund_id.required' => 'اختر الصندوق الذي استُلم فيه المبلغ المدفوع',
                'fund_id.exists' => 'الصندوق غير موجود',
            ]);
        }
        $ad = DB::transaction(function () use ($data, $paid, $request, $me) {
            $ad = Advertisement::create($data + ['created_by' => $me->id]);
            if ($paid > 0) {
                $this->deposit($ad, $paid, (int) $request->fund_id, $me);
            }

            return $ad;
        });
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
        // What was paid changes only by «دفع» (each payment an income in its fund)
        $data = $this->validated($request, $ad->type);
        unset($data['paid']);
        if ((float) $data['price'] + 0.001 < (float) ($ad->paid ?? 0)) {
            throw ValidationException::withMessages(['price' => 'السعر أقل من المبلغ المدفوع']);
        }
        $ad->update($data);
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

    /**
     * A payment on one (either kind): added to what was paid, at most what is left (not bound to the ten minutes), and
     * deposited in a fund as an income
     */
    public function pay(Request $request)
    {
        $me = $request->user();
        // Its own right «pay», or the right to edit
        RolePermissions::require($me, [['ads', 'pay'], ['ads', 'edit']]);
        $request->validate([
            'id' => 'required|integer|exists:advertisements,id',
            'amount' => 'required|numeric|gt:0',
            'fund_id' => 'required|integer|exists:funds,id',
            'date' => 'nullable|date',
        ], [
            'fund_id.required' => 'اختر الصندوق',
            'fund_id.exists' => 'الصندوق غير موجود',
            'amount.required' => 'اكتب المبلغ',
            'amount.numeric' => 'المبلغ غير صحيح',
            'amount.gt' => 'اكتب المبلغ',
        ]);
        $ad = Advertisement::findOrFail($request->id);
        $left = round((float) $ad->price - (float) ($ad->paid ?? 0), 2);
        $amount = round((float) $request->amount, 2);
        if ($amount > $left + 0.001) {
            throw ValidationException::withMessages(['amount' => $left > 0 ? 'المبلغ أكبر من الباقي' : 'الإشهار خالص']);
        }
        // The money comes in: a deposit (إيداع) in the fund chosen, counted with «المداخيل»
        DB::transaction(function () use ($ad, $amount, $request, $me) {
            $this->deposit($ad, $amount, (int) $request->fund_id, $me, $request->input('date'));
            $ad->update(['paid' => round((float) ($ad->paid ?? 0) + $amount, 2)]);
        });

        return response()->json(['message' => 'تم الدفع', 'data' => $this->present($ad->fresh(), $me)]);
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
            'paid' => 'nullable|numeric|min:0|lte:price',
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

    /** An ad's picture or file itself, through the API (the app sends the file, not its link) */
    public function file(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['ads', 'view'], ['ads', 'add'], ['ads', 'edit'], ['ads', 'pay'], ['ads', 'delete']]);
        $ad = Advertisement::findOrFail((int) $request->query('id'));
        $path = $ad->image && str_contains($ad->image, '/uploads/ads/')
            ? public_path('uploads/ads/' . basename(parse_url($ad->image, PHP_URL_PATH) ?: ''))
            : null;
        abort_unless($path && is_file($path), 404, 'لا يوجد ملف');

        return response()->file($path, ['Cache-Control' => 'private, max-age=300']);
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
