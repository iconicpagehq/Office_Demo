<?php

namespace App\Console\Commands;

use App\Models\ContentMedia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class SecureContentMedia extends Command
{
    protected $signature = 'content:secure-media
                            {--dry-run : Report changes without copying or deleting files}
                            {--remove-public : Remove verified source files from the public disk}';

    protected $description = 'Copy legacy content media to private storage with SHA-256 verification';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $removePublic = (bool) $this->option('remove-public');
        $publicDisk = Storage::disk('public');
        $localDisk = Storage::disk('local');
        $counts = [
            'already_private' => 0,
            'pending_copy' => 0,
            'copied' => 0,
            'verified_public' => 0,
            'removed_public' => 0,
            'missing' => 0,
            'invalid' => 0,
            'conflicts' => 0,
            'failed' => 0,
        ];

        ContentMedia::query()->chunkById(200, function ($mediaItems) use ($dryRun, $removePublic, $publicDisk, $localDisk, &$counts) {
            foreach ($mediaItems as $media) {
                $path = $media->storagePath();
                if ($path === null) {
                    $counts['invalid']++;
                    $this->error("Media {$media->id}: unsafe or invalid storage path.");
                    continue;
                }

                $publicExists = $publicDisk->exists($path);
                $privateExists = $localDisk->exists($path);

                if (! $publicExists && ! $privateExists) {
                    $counts['missing']++;
                    $this->warn("Media {$media->id}: file is missing from both disks.");
                    continue;
                }

                if (! $publicExists) {
                    $counts['already_private']++;
                    continue;
                }

                $publicHash = $this->hashPath($publicDisk, $path);
                if ($publicHash === null) {
                    $counts['failed']++;
                    $this->error("Media {$media->id}: could not read the public file.");
                    continue;
                }

                if ($privateExists) {
                    $privateHash = $this->hashPath($localDisk, $path);
                    if ($privateHash === null || ! hash_equals($privateHash, $publicHash)) {
                        $counts['conflicts']++;
                        $this->error("Media {$media->id}: private/public hash conflict; no files changed.");
                        continue;
                    }

                    if ($dryRun) {
                        $counts['verified_public']++;
                        continue;
                    }

                    if ($removePublic && $this->removeVerifiedPublicFile($media, $publicDisk, $localDisk, $path, $publicHash)) {
                        $counts['removed_public']++;
                        $this->recordManifest($media, $path, $publicHash, 'public_removed', $counts);
                    } elseif ($removePublic) {
                        $counts['failed']++;
                    } else {
                        $counts['verified_public']++;
                    }

                    continue;
                }

                if ($dryRun) {
                    $counts['pending_copy']++;
                    $this->line("Media {$media->id}: would copy {$path} to private storage.");
                    continue;
                }

                try {
                    $privateHash = $this->copyVerifiedFile($publicDisk, $localDisk, $path, $publicHash);
                } catch (Throwable $exception) {
                    $counts['failed']++;
                    $this->error("Media {$media->id}: copy failed ({$exception->getMessage()}).");
                    continue;
                }

                $counts['copied']++;
                $this->recordManifest($media, $path, $privateHash, 'migrated', $counts);

                if ($removePublic) {
                    if ($this->removeVerifiedPublicFile($media, $publicDisk, $localDisk, $path, $privateHash)) {
                        $counts['removed_public']++;
                        $this->recordManifest($media, $path, $privateHash, 'public_removed', $counts);
                    } else {
                        $counts['failed']++;
                    }
                }
            }
        });

        $this->table(['Result', 'Count'], array_map(fn ($label, $count) => [$label, $count], array_keys($counts), $counts));

        if ($dryRun) {
            $this->info('Dry run complete; no files were copied or deleted.');
        }

        return in_array(true, [
            $counts['missing'] > 0,
            $counts['invalid'] > 0,
            $counts['conflicts'] > 0,
            $counts['failed'] > 0,
        ], true) ? self::FAILURE : self::SUCCESS;
    }

    private function hashPath($disk, string $path): ?string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } catch (Throwable) {
            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function copyVerifiedFile($publicDisk, $localDisk, string $path, string $publicHash): string
    {
        $source = $publicDisk->readStream($path);
        if (! is_resource($source)) {
            throw new RuntimeException('Public file could not be opened.');
        }

        $temporaryPath = $path . '.migrating-' . bin2hex(random_bytes(8));

        try {
            if (! $localDisk->writeStream($temporaryPath, $source)) {
                throw new RuntimeException('Private copy could not be written.');
            }

            if (is_resource($source)) {
                fclose($source);
            }

            $copyHash = $this->hashPath($localDisk, $temporaryPath);
            if ($copyHash === null || ! hash_equals($publicHash, $copyHash)) {
                throw new RuntimeException('Copied file failed SHA-256 verification.');
            }

            if ($localDisk->exists($path)) {
                $existingHash = $this->hashPath($localDisk, $path);
                if ($existingHash === null || ! hash_equals($existingHash, $copyHash)) {
                    throw new RuntimeException('A different private file already exists.');
                }
                $localDisk->delete($temporaryPath);
            } elseif (! $localDisk->move($temporaryPath, $path)) {
                throw new RuntimeException('Verified copy could not be moved into place.');
            }

            $finalHash = $this->hashPath($localDisk, $path);
            if ($finalHash === null || ! hash_equals($publicHash, $finalHash)) {
                throw new RuntimeException('Final private file failed SHA-256 verification.');
            }

            return $finalHash;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if ($localDisk->exists($temporaryPath)) {
                $localDisk->delete($temporaryPath);
            }
        }
    }

    private function removeVerifiedPublicFile(ContentMedia $media, $publicDisk, $localDisk, string $path, string $privateHash): bool
    {
        $currentPublicHash = $this->hashPath($publicDisk, $path);
        $currentPrivateHash = $this->hashPath($localDisk, $path);

        if ($currentPublicHash === null || $currentPrivateHash === null
            || ! hash_equals($currentPublicHash, $privateHash)
            || ! hash_equals($currentPrivateHash, $privateHash)) {
            $this->error("Media {$media->id}: file changed or failed verification; public file was not deleted.");
            return false;
        }

        if (! $publicDisk->delete($path)) {
            $this->error("Media {$media->id}: verified public file could not be deleted.");
            return false;
        }

        $this->info("Media {$media->id}: removed verified public copy.");
        return true;
    }

    private function recordManifest(ContentMedia $media, string $path, string $hash, string $action, array &$counts): void
    {
        try {
            $written = Storage::disk('local')->append('content_media_migration/manifest.jsonl', json_encode([
                'recorded_at' => now()->toIso8601String(),
                'media_id' => $media->id,
                'path' => $path,
                'sha256' => $hash,
                'action' => $action,
            ], JSON_UNESCAPED_SLASHES) . PHP_EOL);

            if (! $written) {
                throw new RuntimeException('Manifest write returned false.');
            }
        } catch (Throwable $exception) {
            $counts['failed']++;
            $this->error("Media {$media->id}: manifest could not be written ({$exception->getMessage()}).");
        }
    }
}
