<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class SynologyArchiveService
{
    /**
     * Sichert (kopiert oder verschiebt) das Bild einer Chat-Nachricht in Originalgröße
     * auf den gemounteten Synology-NAS-Ordner: `photo/ChatConnect/[Username]`.
     *
     * @return array{ok: bool, message: string, target_relative?: string, mode?: string, original_used?: bool}
     */
    public static function archiveMessageImage(Message $message, User $user, ?string $requestedMode = null): array
    {
        $mountPath = rtrim((string) (config('services.synology.mount_path') ?: env('SYNOLOGY_MOUNT_PATH', '/mnt/synology/photo/ChatConnect')), '/\\');
        $subPath = trim((string) (config('services.synology.sub_path') ?: env('SYNOLOGY_SUB_PATH', '')), '/\\');
        $defaultMode = (string) (config('services.synology.mode') ?: env('SYNOLOGY_MOVE_MODE', 'copy'));
        $mode = in_array($requestedMode, ['copy', 'move'], true) ? $requestedMode : $defaultMode;

        $baseTargetDir = $mountPath;
        if ($subPath !== '') {
            $baseTargetDir .= DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $subPath);
        }

        // Falls der übergeordnete photo-Share gemountet ist, Unterordner `ChatConnect` automatisch anlegen
        if ($baseTargetDir !== '' && !is_dir($baseTargetDir)) {
            $parentDir = dirname($baseTargetDir);
            if ($parentDir !== '' && $parentDir !== $baseTargetDir && is_dir($parentDir) && is_writable($parentDir)) {
                @mkdir($baseTargetDir, 0775, true);
            }
        }

        if ($baseTargetDir === '' || !is_dir($baseTargetDir)) {
            return [
                'ok' => false,
                'message' => "Synology-Ordner ({$baseTargetDir}) ist auf dem Server noch nicht gemountet oder nicht erreichbar.",
            ];
        }

        if (!is_writable($baseTargetDir)) {
            return [
                'ok' => false,
                'message' => "Keine Schreibrechte im Synology-Ordner ({$baseTargetDir}). Bitte Mount-Rechte (uid=www-data,gid=www-data) prüfen.",
            ];
        }

        // Benutzer-Unterordner: photo/ChatConnect/[Username] (z. B. Robert_Hofer)
        $safeUserFolder = self::sanitizeFolderName((string) ($user->name ?: 'Familie'));
        $targetDir = $baseTargetDir . DIRECTORY_SEPARATOR . $safeUserFolder;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true)) {
            return [
                'ok' => false,
                'message' => "Zielordner auf der Synology konnte nicht erstellt werden ({$safeUserFolder}).",
            ];
        }

        $timestamp = ($message->created_at ?: now())->format('Y-m-d_H-i');

        // 1. Lokales Bild ermitteln (und bevorzugt die gespeicherte Originalgröße verwenden)
        $relativeStoragePath = self::resolveStorageImagePath($message);
        $sourceFullPath = null;
        $originalFullPath = null;
        $ext = 'png';
        $downloadedBytes = null;

        if ($relativeStoragePath && Storage::disk('public')->exists($relativeStoragePath)) {
            $originalFullPath = self::findOriginalImagePath($relativeStoragePath);
            if ($originalFullPath !== null && is_file($originalFullPath)) {
                $sourceFullPath = $originalFullPath;
                $ext = strtolower(pathinfo($originalFullPath, PATHINFO_EXTENSION) ?: 'png');
            } else {
                $sourceFullPath = Storage::disk('public')->path($relativeStoragePath);
                $ext = strtolower(pathinfo($sourceFullPath, PATHINFO_EXTENSION) ?: 'png');
            }
        } else {
            // 2. Fallback für ältere Beifahrer-Nachrichten mit externer Bild-URL (z. B. Pollinations.ai)
            $externalUrl = self::resolveExternalImageUrl($message);
            if ($externalUrl !== null) {
                $downloaded = self::downloadExternalImage($externalUrl);
                if ($downloaded !== null) {
                    $downloadedBytes = $downloaded['bytes'];
                    $ext = $downloaded['ext'];
                }
            }
        }

        if ($sourceFullPath === null && $downloadedBytes === null) {
            return [
                'ok' => false,
                'message' => 'In dieser Nachricht wurde kein Bild zum Sichern auf die Synology gefunden.',
            ];
        }

        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $ext = 'png';
        }

        $fileName = "{$timestamp}_msg{$message->id}.{$ext}";
        $targetFullPath = $targetDir . DIRECTORY_SEPARATOR . $fileName;

        // Sicher auf die Synology schreiben & prüfen
        if ($downloadedBytes !== null) {
            $written = @file_put_contents($targetFullPath, $downloadedBytes);
            $copyOk = ($written !== false && file_exists($targetFullPath) && filesize($targetFullPath) > 0);
        } else {
            $copyOk = (@copy($sourceFullPath, $targetFullPath) && file_exists($targetFullPath) && filesize($targetFullPath) > 0);
        }

        if (!$copyOk) {
            return [
                'ok' => false,
                'message' => 'Kopieren auf die Synology ist fehlgeschlagen. Bitte Netzwerkverbindung und Schreibrechte zur NAS prüfen.',
            ];
        }

        // Optionales Verschieben (move): Bei `copy` bleibt das webkonforme Bild im Beifahrer-Chat erhalten
        if ($mode === 'move' && $relativeStoragePath && Storage::disk('public')->exists($relativeStoragePath)) {
            @unlink(Storage::disk('public')->path($relativeStoragePath));
            if ($originalFullPath !== null && is_file($originalFullPath)) {
                @unlink($originalFullPath);
            }
            if ($message->image_path === $relativeStoragePath) {
                $note = trim((string) ($message->content ?? ''));
                $archiveBadge = "💾 *Bild auf Synology archiviert (photo/ChatConnect/{$safeUserFolder}/{$fileName})*";
                $message->update([
                    'image_path' => null,
                    'content' => $note !== '' ? ($note . "\n\n" . $archiveBadge) : $archiveBadge,
                ]);
            }
        }

        $relDisplay = "photo/ChatConnect/{$safeUserFolder}/{$fileName}";
        $verb = $mode === 'move' ? 'verschoben' : 'gesichert';
        $origHint = ($originalFullPath !== null || $downloadedBytes !== null) ? ' in Originalgröße' : '';

        return [
            'ok' => true,
            'message' => "💾 Bild{$origHint} auf Synology {$verb}: {$relDisplay}",
            'target_relative' => $relDisplay,
            'mode' => $mode,
            'original_used' => ($originalFullPath !== null || $downloadedBytes !== null),
        ];
    }

    /**
     * Erzeugt einen sauberen, lesbaren Ordnernamen für `[Username]` (z. B. `Robert_Hofer`).
     */
    protected static function sanitizeFolderName(string $name): string
    {
        $clean = trim($name);
        $clean = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $clean) ?? '';
        $clean = trim($clean, '_.- ');

        return $clean !== '' ? $clean : 'Familie';
    }

    /**
     * Sucht nach der unveränderten Originaldatei im privaten `local`-Disk (`originals/<base>.*`).
     */
    protected static function findOriginalImagePath(string $relativePublicPath): ?string
    {
        $baseName = pathinfo($relativePublicPath, PATHINFO_FILENAME);
        if ($baseName === '') {
            return null;
        }

        foreach (['png', 'jpg', 'jpeg', 'webp', 'gif'] as $ext) {
            $candidate = "originals/{$baseName}.{$ext}";
            if (Storage::disk('local')->exists($candidate)) {
                return Storage::disk('local')->path($candidate);
            }
        }

        return null;
    }

    /**
     * Ermittelt den relativen Pfad im `public`-Disk aus `image_path` oder Markdown-Inhalt.
     */
    protected static function resolveStorageImagePath(Message $message): ?string
    {
        if (!empty($message->image_path)) {
            $clean = ltrim((string) $message->image_path, '/');
            if (str_starts_with($clean, 'storage/')) {
                $clean = substr($clean, strlen('storage/'));
            }
            if (!str_starts_with($clean, 'http://') && !str_starts_with($clean, 'https://')) {
                return $clean;
            }
        }

        $content = (string) ($message->content ?? '');
        if ($content !== '' && preg_match('#/storage/([^\s\)"\']+\.(?:png|jpe?g|webp|gif))#i', $content, $m)) {
            return ltrim($m[1], '/');
        }

        return null;
    }

    /**
     * Extrahiert eine externe Bild-URL (z. B. Pollinations.ai) aus `image_path` oder Markdown-Inhalt.
     */
    protected static function resolveExternalImageUrl(Message $message): ?string
    {
        if (!empty($message->image_path) && (str_starts_with($message->image_path, 'http://') || str_starts_with($message->image_path, 'https://'))) {
            return $message->image_path;
        }

        $content = (string) ($message->content ?? '');
        if ($content !== '' && preg_match('/!\[[^\]]*\]\((https?:\/\/[^\s\)]+)\)/i', $content, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Lädt ein externes Bild in Originalgröße herunter.
     *
     * @return array{bytes: string, ext: string}|null
     */
    protected static function downloadExternalImage(string $url): ?array
    {
        try {
            $response = Http::timeout(25)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) ChatConnectAI/2.0',
                    'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
                ])
                ->get($url);

            if (!$response->successful()) {
                return null;
            }

            $bytes = $response->body();
            if (!is_string($bytes) || strlen($bytes) < 512) {
                return null;
            }

            $mime = strtolower((string) ($response->header('Content-Type') ?? ''));
            $ext = match (true) {
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                str_contains($mime, 'gif') => 'gif',
                default => 'jpg',
            };

            return ['bytes' => $bytes, 'ext' => $ext];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
