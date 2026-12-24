<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** «الحقيبة المؤسسية الرقمية»: a document, a link or a note («مذكرة») */
class BagItem extends Model
{
    public const TYPES = ['document', 'link', 'note'];

    protected $fillable = ['type', 'title', 'link', 'body', 'file', 'file_name', 'file_size', 'created_by'];

    /** Where its file is on the private disk: never sent */
    protected $hidden = ['file'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
