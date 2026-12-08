<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class EmailMailbox extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'email',
        'provider',
        'imap_host',
        'imap_port',
        'encryption',
        'password_encrypted',
        'label',
        'color',
        'status',
        'last_error',
        'last_synced_at',
    ];

    protected $hidden = [
        'password_encrypted',
    ];

    protected $casts = [
        'imap_port' => 'integer',
        'last_synced_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EmailMessage::class, 'mailbox_id');
    }

    public function setPlainPassword(string $password): void
    {
        $this->password_encrypted = Crypt::encryptString($password);
    }

    public function getPlainPassword(): string
    {
        return Crypt::decryptString($this->password_encrypted);
    }
}
