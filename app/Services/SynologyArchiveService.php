<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SynologyArchiveService
{
    /**
     * Sichert (kopiert oder verschiebt) das Bild einer Chat-Nachricht auf den
     * gemounteten Synology-NAS-Ordner (Weg A: SMB/CIFS-Mount am Raspberry Pi).
     *
     * @return array{ok: bool, message: string, target_relative?: string, mode?: string}
     */
    public static function archiveMessageImage(Message $message, User $user, ?string $requestedMode = null): array
    {
        $mountPath = rtrim((string) (config('services.synology.mount_path') ?: env('SYNOLOGY_MOUNT_PATH', '/mnt/synology/chatconnect')), '/\\');
        $defaultMode = (string) (config('services.synology.mode') ?: env('SYNOLOGY_MOVE_MODE', 'copy'));
        $mode = in_array($requestedMode, ['copy', 'move'], true) ? $requestedMode : $defaultMode;

        if ($mountPath === '' || !is_dir($mountPath)) {
            return [
                'ok' => false,
                'message' => "Synology-Ordner ({$mountPath}) ist auf dem Server noch nicht gemountet oder nicht erreichbar.",
            ];
        }

        if (!is_writable($mountPath)) {
            return [
                'ok' => false,
                'message' => "Keine Schreibrechte im Synology-Ordner ({$mountPath}). Bitte Mount-Rechte (uid/gid) prüfen.",
            ];
        }

        // Quell-Bildpfad ermitteln (image_path oder eingebettetes /storage/-Bild im Markdown)
        $relativeStoragePath = self::resolveStorageImagePath($message);
        if (!$relativeStoragePath || !Storage::disk('public')->exists($relativeStoragePath)) {
            return [
                'ok' => false,
                'message' => 'In dieser Nachricht wurde kein lokal gespeichertes Bild zum Sichern gefunden.',
            ];
        }

        $sourceFullPath = Storage::disk('public')->path($relativeStoragePath);
        $ext = strtolower(pathinfo($sourceFullPath, PATHINFO_EXTENSION) ?: 'png');
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $ext = 'png';
        }

        // Benutzer-Unterordner (z. B. Zoe_Thaler)
        $safeUserFolder = Str::slug($user->name ?: 'Familie', '_');
        if ($safeUserFolder === '') {
            $safeUserFolder = 'Familie';
        }
        $targetDir = $mountPath . DIRECTORY_SEPARATOR . $safeUserFolder;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true)) {
            return [
                'ok' => false,
                'message' => "Zielordner auf der Synology konnte nicht erstellt werden ({$safeUserFolder}).",
            ];
        }

        $timestamp = ($message->created_at ?: now())->format('Y-m-d_H-i');
        $fileName = "{$timestamp}_msg{$message->id}.{$ext}";
        $targetFullPath = $targetDir . DIRECTORY_SEPARATOR . $fileName;

        // Sicher kopieren & prüfen
        if (!@copy($sourceFullPath, $targetFullPath) || !file_exists($targetFullPath) || filesize($targetFullPath) === 0) {
            return [
                'ok' => false,
                'message' => 'Kopieren auf die Synology ist fehlgeschlagen. Bitte Netzwerkverbindung zur NAS prüfen.',
            ];
        }

        // Optionales Verschieben (move): Original auf dem Pi erst nach erfolgreichem Kopieren entfernen
        if ($mode === 'move') {
            @unlink($sourceFullPath);
            if ($message->image_path === $relativeStoragePath) {
                $note = trim((string) ($message->content ?? ''));
                $archiveBadge = "💾 *Bild auf Synology archiviert ({$safeUserFolder}/{$fileName})*";
                $message->update([
                    'image_path' => null,
                    'content' => $note !== '' ? ($note . "\n\n" . $archiveBadge) : $archiveBadge,
                ]);
            }
        }

        $relDisplay = "{$safeUserFolder}/{$fileName}";
        $verb = $mode === 'move' ? 'verschoben' : 'gesichert';

        return [
            'ok' => true,
            'message' => "💾 Bild erfolgreich auf Synology {$verb}: {$relDisplay}",
            'target_relative' => $relDisplay,
            'mode' => $mode,
        ];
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
}
