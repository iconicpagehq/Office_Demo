<?php

namespace App\Imports;

use App\Models\Lead;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * High-throughput chunked & batched CSV/Excel importer for Leads.
 * Handles 10,000–50,000+ rows in seconds using 500-row chunk reading,
 * single-query duplicate email lookup per chunk, and bulk SQL inserts.
 */
class LeadsImport implements ToCollection, WithHeadingRow, WithChunkReading, SkipsEmptyRows
{
    /** @var array<string, array<int, string>> */
    protected const FIELD_ALIASES = [
        'name' => ['name', 'full_name', 'fullname', 'contact_name', 'lead_name'],
        'email' => ['email', 'email_address', 'e_mail'],
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'contact_number'],
        'company' => ['company', 'company_name', 'business_name', 'website'],
        'source' => ['source', 'platform', 'form_name', 'campaign_name'],
        'status' => ['status', 'lead_status'],
    ];

    protected const ALLOWED_STATUSES = ['new', 'contacted', 'follow_up', 'interested', 'qualified', 'converted', 'won', 'lost'];

    protected const MAX_STORED_ERRORS = 100;

    protected int $successCount = 0;

    protected int $duplicateCount = 0;

    protected int $skippedCount = 0;

    protected int $currentRowNumber = 1; // Heading row is row 1; first data row is 2

    /** @var array<int, string> */
    protected array $errors = [];

    /** @var array<string, true> */
    protected array $seenEmails = [];

    /** @var array<string, true> */
    protected array $seenPhones = [];

    protected ?int $actorId;

    public function __construct(protected ?int $leadSheetId = null, ?int $actorId = null)
    {
        $this->actorId = $actorId ?? Auth::id();
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function collection(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $candidates = [];
        $emailsToCheck = [];
        $phonesToCheck = [];

        foreach ($rows as $row) {
            $this->currentRowNumber++;
            $rowNumber = $this->currentRowNumber;
            $raw = $row instanceof Collection ? $row->toArray() : (array) $row;

            $mapped = $this->mapRow($raw);

            // Fast inline validation (avoids instantiating 10,000 Validator objects)
            $rowErrors = [];
            $name = $mapped['name'];
            $email = $mapped['email'];

            if ($name === null || $name === '') {
                $rowErrors[] = 'The name field is required.';
            } elseif (mb_strlen($name) > 255) {
                $rowErrors[] = 'The name may not be greater than 255 characters.';
            }

            if ($email === null || $email === '') {
                $rowErrors[] = 'The email field is required.';
            } elseif (! Lead::isValidEmail($email)) {
                $rowErrors[] = 'The email must be a valid email address (e.g. name@company.com).';
            }

            if ($rowErrors !== []) {
                $this->skip($rowNumber, $rowErrors);

                continue;
            }

            $emailKey = strtolower(trim($email));
            $phoneKey = $this->normalizePhoneKey($mapped['phone']);

            if (isset($this->seenEmails[$emailKey]) || ($phoneKey !== null && isset($this->seenPhones[$phoneKey]))) {
                $this->duplicateCount++;

                continue;
            }

            $this->seenEmails[$emailKey] = true;
            $emailsToCheck[$emailKey] = $emailKey;
            if ($phoneKey !== null) {
                $this->seenPhones[$phoneKey] = true;
                $phonesToCheck[$phoneKey] = true;
            }

            $extraFields = $this->extractExtraFields($raw, $mapped['consumed_keys']);

            $candidates[] = [
                'email_key' => $emailKey,
                'phone_key' => $phoneKey,
                'name' => $name,
                'email' => $emailKey,
                'phone' => $mapped['phone'] !== null ? mb_substr($mapped['phone'], 0, 255) : null,
                'company' => $mapped['company'] !== null ? mb_substr($mapped['company'], 0, 255) : null,
                'source' => mb_substr($mapped['source'] ?: 'Meta Ads', 0, 255),
                'status' => $mapped['status'],
                'extra_fields' => $extraFields !== [] ? json_encode($extraFields, JSON_UNESCAPED_UNICODE) : null,
            ];
        }

        if ($candidates === []) {
            return;
        }

        // Single batch duplicate check across active leads (excluding soft-deleted) for email + phone
        $existingEmailLookup = [];
        foreach (array_chunk(array_keys($emailsToCheck), 500) as $emailChunk) {
            $placeholders = implode(',', array_fill(0, count($emailChunk), '?'));
            $found = DB::table('leads')
                ->whereNull('deleted_at')
                ->whereRaw("LOWER(TRIM(email)) IN ({$placeholders})", $emailChunk)
                ->pluck('email');
            foreach ($found as $existingEmail) {
                $existingEmailLookup[strtolower(trim((string) $existingEmail))] = true;
            }
        }

        $existingPhoneLookup = [];
        if ($phonesToCheck !== []) {
            foreach (array_chunk(array_keys($phonesToCheck), 500) as $phoneChunk) {
                $placeholders = implode(',', array_fill(0, count($phoneChunk), '?'));
                $foundPhones = DB::table('leads')
                    ->whereNull('deleted_at')
                    ->whereNotNull('phone')
                    ->where('phone', '!=', '')
                    ->whereRaw(
                        "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), 10) IN ({$placeholders})",
                        $phoneChunk
                    )
                    ->pluck('phone');
                foreach ($foundPhones as $existingPhone) {
                    $norm = $this->normalizePhoneKey((string) $existingPhone);
                    if ($norm !== null) {
                        $existingPhoneLookup[$norm] = true;
                    }
                }
            }
        }

        $now = now()->format('Y-m-d H:i:s');
        $toInsert = [];

        foreach ($candidates as $item) {
            if (
                isset($existingEmailLookup[$item['email_key']])
                || ($item['phone_key'] !== null && isset($existingPhoneLookup[$item['phone_key']]))
            ) {
                $this->duplicateCount++;

                continue;
            }

            $toInsert[] = [
                'name' => $item['name'],
                'email' => $item['email'],
                'phone' => $item['phone'],
                'company' => $item['company'],
                'source' => $item['source'],
                'lead_sheet_id' => $this->leadSheetId,
                'status' => $item['status'],
                'extra_fields' => $item['extra_fields'],
                'created_by' => $this->actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($toInsert !== []) {
            foreach (array_chunk($toInsert, 250) as $insertBatch) {
                DB::table('leads')->insert($insertBatch);
            }
            $this->successCount += count($toInsert);
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{name: ?string, email: ?string, phone: ?string, company: ?string, source: ?string, status: string, consumed_keys: array<int, string>}
     */
    protected function mapRow(array $raw): array
    {
        $consumed = [];

        $name = $this->pick($raw, self::FIELD_ALIASES['name'], $consumed);
        $email = $this->pick($raw, self::FIELD_ALIASES['email'], $consumed);
        $phone = $this->cleanPhone($this->pick($raw, self::FIELD_ALIASES['phone'], $consumed));
        $company = $this->pick($raw, self::FIELD_ALIASES['company'], $consumed);
        $source = $this->pick($raw, self::FIELD_ALIASES['source'], $consumed);
        $statusRaw = $this->pick($raw, self::FIELD_ALIASES['status'], $consumed);

        return [
            'name' => $name !== null ? trim((string) $name) : null,
            'email' => $email !== null ? trim((string) $email) : null,
            'phone' => $phone,
            'company' => $company !== null ? trim((string) $company) : null,
            'source' => $source !== null ? $this->normalizeSource((string) $source) : null,
            'status' => $this->mapStatus($statusRaw),
            'consumed_keys' => $consumed,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $aliases
     * @param  array<int, string>  $consumed
     */
    protected function pick(array $raw, array $aliases, array &$consumed): mixed
    {
        foreach ($aliases as $alias) {
            foreach ($raw as $key => $value) {
                if ($key === null || $key === '') {
                    continue;
                }

                $normalized = $this->normalizeKey((string) $key);
                if ($normalized !== $alias) {
                    continue;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                $consumed[] = (string) $key;

                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $consumedKeys
     * @return array<string, string>
     */
    protected function extractExtraFields(array $raw, array $consumedKeys): array
    {
        $extra = [];
        $consumedLookup = array_fill_keys($consumedKeys, true);

        foreach ($raw as $key => $value) {
            if ($key === null || $key === '' || (! is_string($key) && ! is_int($key))) {
                continue;
            }

            $key = (string) $key;
            if ($key === '' || isset($consumedLookup[$key])) {
                continue;
            }

            // Skip empty unnamed trailing columns from Meta exports
            if (preg_match('/^\d+$/', $key) && ($value === null || $value === '')) {
                continue;
            }

            if ($value === null || $value === '') {
                continue;
            }

            $label = $this->humanizeHeading($key);
            $rawValue = is_scalar($value) ? (string) $value : json_encode($value);
            $extra[$label] = Lead::humanizeExtraValue($rawValue);
        }

        return $extra;
    }

    protected function cleanPhone(mixed $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $phone = trim((string) $phone);
        $phone = preg_replace('/^p:/i', '', $phone) ?? $phone;

        return trim($phone) !== '' ? trim($phone) : null;
    }

    protected function normalizePhoneKey(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 7) {
            return null;
        }

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    protected function normalizeSource(string $source): string
    {
        $source = trim($source);
        $map = [
            'ig' => 'Instagram',
            'fb' => 'Facebook',
            'msg' => 'Messenger',
            'an' => 'Audience Network',
        ];

        $lower = strtolower($source);

        return $map[$lower] ?? $source;
    }

    protected function mapStatus(mixed $status): string
    {
        if ($status === null || $status === '') {
            return 'new';
        }

        $status = strtolower(trim((string) $status));

        $map = [
            'created' => 'new',
            'new' => 'new',
            'contacted' => 'contacted',
            'follow_up' => 'follow_up',
            'interested' => 'interested',
            'qualified' => 'qualified',
            'converted' => 'converted',
            'won' => 'won',
            'lost' => 'lost',
        ];

        $mapped = $map[$status] ?? 'new';

        return in_array($mapped, self::ALLOWED_STATUSES, true) ? $mapped : 'new';
    }

    protected function normalizeKey(string $key): string
    {
        $key = strtolower(trim($key));
        $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? $key;

        return trim($key, '_');
    }

    protected function humanizeHeading(string $key): string
    {
        $key = str_replace(['_', '-'], ' ', $key);
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;

        return ucwords(trim($key));
    }

    /**
     * @param  array<int, string>  $messages
     */
    protected function skip(int $rowNumber, array $messages): void
    {
        $this->skippedCount++;
        if (count($this->errors) < self::MAX_STORED_ERRORS) {
            foreach ($messages as $message) {
                $this->errors[] = "Row {$rowNumber}: {$message}";
                if (count($this->errors) >= self::MAX_STORED_ERRORS) {
                    break;
                }
            }
        }
    }

    public function getSuccessCount(): int
    {
        return $this->successCount;
    }

    public function getDuplicateCount(): int
    {
        return $this->duplicateCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    /**
     * @return array<int, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
