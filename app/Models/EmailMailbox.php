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

    public static function connectedForUser(?int $userId): ?self
    {
        if (! $userId) {
            return null;
        }

        return static::query()
            ->with('user:id,name')
            ->where('user_id', $userId)
            ->where('status', 'connected')
            ->latest('id')
            ->first();
    }

    /**
     * Derive SMTP transport settings from the connected IMAP mailbox.
     *
     * @return array<string, mixed>
     */
    public function smtpConfig(): array
    {
        $provider = strtolower((string) $this->provider);
        $imapHost = strtolower((string) $this->imap_host);

        [$host, $port, $scheme] = match (true) {
            $provider === 'gmail' || str_contains($imapHost, 'gmail.com') => ['smtp.gmail.com', 465, 'smtps'],
            $provider === 'hostinger' || str_contains($imapHost, 'hostinger.com') => ['smtp.hostinger.com', 465, 'smtps'],
            $provider === 'zoho' || str_contains($imapHost, 'zoho.') => [
                str_contains($imapHost, 'zoho.in') ? 'smtp.zoho.in' : 'smtp.zoho.com',
                465,
                'smtps',
            ],
            $provider === 'outlook' || str_contains($imapHost, 'office365.com') => ['smtp.office365.com', 587, 'smtp'],
            default => [
                preg_replace('/^imap\./i', 'smtp.', (string) $this->imap_host) ?: (string) $this->imap_host,
                465,
                'smtps',
            ],
        };

        return [
            'transport' => 'smtp',
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'username' => $this->email,
            'password' => $this->getPlainPassword(),
            'timeout' => 20,
        ];
    }
}
