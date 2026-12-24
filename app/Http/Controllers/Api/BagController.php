<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BagItem;
use App\Services\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * «الحقيبة المؤسسية الرقمية»: the institution's documents, links and notes («مذكرة»), each with a title. Its rights:
 * view, add, edit, delete. The files are on the private disk: only seen through /bag/file, with the right to view.
 */
class BagController extends Controller
{
    private const SEE = [['bag', 'view'], ['bag', 'add'], ['bag', 'edit'], ['bag', 'delete']];

    public function index(Request $request)
    {
        RolePermissions::require($request->user(), self::SEE);

        return response()->json([
            'data' => BagItem::with('creator:id,first_name,last_name')->latest()->latest('id')->limit(2000)->get()
                ->map(fn (BagItem $b) => $this->present($b)),
        ]);
    }

    public function store(Request $request)
    {
        $me = $request->user();
        RolePermissions::require($me, [['bag', 'add']]);
        $request->validate(['type' => ['required', Rule::in(BagItem::TYPES)]], ['type.*' => 'اختر النوع']);
        $type = (string) $request->input('type');
        $data = $this->validated($request, $type, true);
        if ($type === 'document') {
            $data += $this->keep($request->file('file'));
        }
        $item = BagItem::create($data + ['type' => $type, 'created_by' => $me->id]);

        return response()->json(['data' => $this->present($item->fresh('creator'))], 201);
    }

    /** Its type stays; a document without a new file keeps its own */
    public function update(Request $request)
    {
        RolePermissions::require($request->user(), [['bag', 'edit']]);
        $item = BagItem::findOrFail((int) $request->input('id'));
        $data = $this->validated($request, $item->type, false);
        $old = null;
        if ($item->type === 'document' && $request->hasFile('file')) {
            $old = $item->file;
            $data += $this->keep($request->file('file'));
        }
        $item->update($data);
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return response()->json(['data' => $this->present($item->fresh('creator'))]);
    }

    public function destroy(Request $request)
    {
        RolePermissions::require($request->user(), [['bag', 'delete']]);
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer|exists:bag_items,id']);
        BagItem::whereIn('id', $request->ids)->get()->each(function (BagItem $b) {
            $file = $b->file;
            $b->delete();
            if ($file) {
                Storage::disk('local')->delete($file);
            }
        });

        return response()->json(['message' => 'تم الحذف']);
    }

    /** A document's file itself */
    public function file(Request $request)
    {
        RolePermissions::require($request->user(), self::SEE);
        $item = BagItem::findOrFail((int) $request->query('id'));
        abort_unless($item->file && Storage::disk('local')->exists($item->file), 404, 'لا يوجد ملف');

        return response()->file(Storage::disk('local')->path($item->file), [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Its title, and what its type asks for */
    private function validated(Request $request, string $type, bool $new): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'link' => $type === 'link' ? ['required', 'string', 'max:2000', 'url:http,https'] : 'prohibited',
            'body' => $type === 'note' ? 'required|string|max:50000' : 'prohibited',
            'file' => $type === 'document'
                ? ($new ? 'required' : 'nullable') . '|file|mimes:pdf,jpeg,jpg,png,webp,doc,docx,xls,xlsx,ppt,pptx,txt|max:10240'
                : 'prohibited',
        ], [
            'title.required' => 'أدخل العنوان',
            'title.max' => 'العنوان طويل',
            'link.required' => 'أدخل الرابط',
            'link.url' => 'الرابط غير صحيح',
            'link.max' => 'الرابط طويل',
            'body.required' => 'اكتب النص',
            'body.max' => 'النص طويل',
            'file.required' => 'أرفق الوثيقة',
            'file.mimes' => 'نوع الملف غير مقبول',
            'file.max' => 'الملف أكبر من 10 ميغا',
            'file.uploaded' => 'تعذر رفع الملف، قد يكون كبيراً',
        ]);
        unset($data['file']);

        return $data;
    }

    private function present(BagItem $b): array
    {
        return [
            'id' => $b->id,
            'type' => $b->type,
            'title' => $b->title,
            'link' => $b->link,
            'body' => $b->body,
            'file_name' => $b->file_name,
            'file_size' => $b->file_size,
            'created_by' => $b->creator?->name,
            'created_at' => $b->created_at?->format('Y-m-d H:i'),
        ];
    }

    /** Kept on the private disk under a random name; its own name is only shown */
    private function keep(UploadedFile $file): array
    {
        $size = $file->getSize();
        $path = $file->store('bag', 'local');
        abort_unless($path, 500, 'تعذر حفظ الملف');

        return ['file' => $path, 'file_name' => mb_substr($file->getClientOriginalName(), -200), 'file_size' => $size];
    }
}
