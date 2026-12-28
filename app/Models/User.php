<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\HasApiTokens;

/** A member and its account, in one table */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    protected $fillable = [
        'email',
        'password',
        'role_id',
        'photo',
        'first_name',
        'last_name',
        'national_id',
        'phone',
        'birth_date',
        'place_of_birth',
        'bank_account_number',
        'position',
        'national_id_document',
        'medical_certificate',
        'insurance_document',
        'status',
        'added_by',
    ];

    protected $hidden = [
        'password',
        'password_copy',
        'remember_token',
        // The phone's Firebase token: never sent in an answer
        'fcm_token',
        'reception_sound',
    ];

    /** The full name, sent with every user */
    protected $appends = ['name'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'birth_date' => 'date:Y-m-d',
            'password' => 'hashed',
        ];
    }

    /** The default email's domain: an account without an email gets kaidnews<id>@kaidnews.com */
    public const DEFAULT_EMAIL_DOMAIN = 'kaidnews.com';

    public static function defaultEmail(int $id): string
    {
        return 'kaidnews' . $id . '@' . self::DEFAULT_EMAIL_DOMAIN;
    }

    /** An account by its email, whatever the letters' case (Admin@ = admin@) */
    public static function findByEmail(string $email): ?self
    {
        return static::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    /** Is this email another account's (whatever the case)? */
    public static function emailTaken(string $email, ?int $ignoreId = null): bool
    {
        return static::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    public function getNameAttribute(): string
    {
        return trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));
    }

    /** Set the password (hashed for the login) and keep an encrypted copy the managers can show */
    public function setPasswordWithCopy(string $plain): void
    {
        $this->password = Hash::make($plain);
        $this->password_copy = Crypt::encryptString($plain);
    }

    /** The password in clear, or null when it was set before copies were kept */
    public function passwordCopy(): ?string
    {
        if (!$this->password_copy) {
            return null;
        }
        try {
            return Crypt::decryptString($this->password_copy);
        } catch (\Throwable) {
            return null; // encrypted with another APP_KEY
        }
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    /** Its other documents (beside the three fixed ones), oldest first */
    public function documents()
    {
        return $this->hasMany(MemberDocument::class)->orderBy('id');
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /**
     * The role this user's rights are read from: their role, or — when they have permissions of their own — the same
     * role with those permissions instead (partial, never saved).
     */
    public function effectiveRole(): ?Role
    {
        $role = $this->role;
        if ($this->permissions === null || $this->permissions === '') {
            return $role;
        }
        $own = $role ? $role->replicate() : new Role(['name' => '']);
        if ($role) {
            $own->id = $role->id;
        }
        $own->type = 'partial';
        $own->permissions = $this->permissions;

        return $own;
    }
}
