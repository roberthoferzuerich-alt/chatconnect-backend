<?php

namespace App\Services;

use App\Models\CopilotReminder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class CopilotReminderService
{
    /**
     * Prüft, ob die Erinnerungen-Tabelle bereits migriert wurde.
     */
    protected static function isReady(): bool
    {
        try {
            return Schema::hasTable('copilot_reminders');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Erkennt direkte Erinnerungs- oder Merklisten-Befehle im Chat.
     */
    public static function handleReminderMessage(User $sender, string $rawContent): ?string
    {
        $text = trim($rawContent);
        if ($text === '') {
            return null;
        }

        $lower = mb_strtolower($text, 'UTF-8');

        // 1. Liste anzeigen
        if (preg_match('/^(?:zeig(?:e)?\s+(?:mir\s+)?|was\s+(?:sind|steht\s+auf|habe\s+ich\s+mir\s+)|meine\s+)(?:meine\s+)?(erinnerungen|merkliste|termin[-\s]?notizen|notizen|gemerkt)/iu', $lower)
            || in_array($lower, ['erinnerungen', 'merkliste', 'notizen', 'liste'], true)) {
            if (!self::isReady()) {
                return "⚠️ Die Erinnerungen-Funktion ist fast startklar – auf dem Server muss nur noch einmal `php artisan migrate` ausgeführt werden.";
            }
            return self::formatActiveReminders($sender);
        }

        // 2. Erinnerung abhaken / löschen (z. B. "Erledigt 1", "Erinnerung 2 löschen", "abhaken 1")
        if (preg_match('/^(?:erledigt|abhaken|abgehakt|lösche(?:n)?\s+erinnerung|erinnerung\s+löschen|erinnerung\s+erledigt)\s*(?:#|nr\.?\s*)?(\d+)/iu', $text, $m)) {
            if (!self::isReady()) {
                return "⚠️ Die Erinnerungen-Tabelle fehlt noch – bitte einmal `php artisan migrate` ausführen.";
            }
            return self::markDoneByIndex($sender, (int) $m[1]);
        }

        // 3. Neue Erinnerung / Notiz speichern
        if (preg_match('/^(?:erinner(?:e)?\s+mich|merk(?:e)?\s+dir|notier(?:e)?\s+(?:mir|dir)?|speicher(?:e)?\s+(?:als\s+)?(?:notiz|erinnerung))\s*[:,\-]?\s*(.+)$/iu', $text, $m)) {
            if (!self::isReady()) {
                return "⚠️ Die Erinnerungen-Tabelle fehlt noch – bitte einmal `php artisan migrate` ausführen.";
            }

            $note = trim($m[1]);
            $note = preg_replace('/^(?:an|dass|für)\s+/iu', '', $note);
            $note = trim((string) $note);
            if ($note === '') {
                return "Sag mir einfach kurz, was ich mir merken soll – z. B. *„Merk dir: Leon will eine Schnauzer-Figur drucken“*.";
            }

            $forPerson = self::detectPerson($note);

            $reminder = CopilotReminder::create([
                'user_id' => $sender->id,
                'content' => $note,
                'for_person' => $forPerson,
                'remind_at' => self::detectSimpleDate($note),
                'is_done' => false,
            ]);

            $activeCount = CopilotReminder::where('user_id', $sender->id)
                ->where('is_done', false)
                ->count();

            $personTag = $forPerson ? " (für **{$forPerson}**)" : '';
            $dateTag = $reminder->remind_at
                ? "\n📅 Vormerk-Datum: **" . $reminder->remind_at->format('d.m.Y') . "**"
                : '';

            return "📝 Gemerkt{$personTag}: **{$note}**{$dateTag}\n\n"
                . "Du hast aktuell **{$activeCount}** offene Erinnerung(en). "
                . "Mit *„Meine Erinnerungen“* siehst du alle, und mit *„Erledigt 1“* hakst du sie ab.";
        }

        return null;
    }

    /**
     * Liefert aktive Erinnerungen als kompakten Kontext für die KI.
     */
    public static function getActiveRemindersContext(?User $sender): string
    {
        if (!$sender || !self::isReady()) {
            return '';
        }

        $items = CopilotReminder::where('user_id', $sender->id)
            ->where('is_done', false)
            ->orderBy('id')
            ->limit(10)
            ->get();

        if ($items->isEmpty()) {
            return '';
        }

        $lines = [];
        foreach ($items as $idx => $item) {
            $num = $idx + 1;
            $meta = [];
            if ($item->for_person) {
                $meta[] = $item->for_person;
            }
            if ($item->remind_at) {
                $meta[] = $item->remind_at->format('d.m.Y');
            }
            $suffix = !empty($meta) ? ' (' . implode(', ', $meta) . ')' : '';
            $lines[] = "  {$num}. {$item->content}{$suffix}";
        }

        return "\n\n- OFFENE FAMILIEN-ERINNERUNGEN / MERKLISTE VON {$sender->name}:\n" . implode("\n", $lines);
    }

    protected static function formatActiveReminders(User $sender): string
    {
        $items = CopilotReminder::where('user_id', $sender->id)
            ->where('is_done', false)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return "📭 Deine Merkliste ist gerade leer!\n\nTipp: Schreib einfach *„Merk dir: Leon will eine Schnauzer-Figur drucken“* oder *„Erinner mich am Freitag an den Zahnarzt“*.";
        }

        $lines = ["📌 **Deine offenen Erinnerungen & Merkliste:**"];
        foreach ($items as $idx => $item) {
            $num = $idx + 1;
            $tags = [];
            if ($item->for_person) {
                $tags[] = "👤 {$item->for_person}";
            }
            if ($item->remind_at) {
                $tags[] = "📅 " . $item->remind_at->format('d.m.Y');
            }
            $meta = !empty($tags) ? ' — ' . implode(' · ', $tags) : '';
            $lines[] = "{$num}. {$item->content}{$meta}";
        }
        $lines[] = "\nZum Abhaken einfach *„Erledigt 1“* schreiben.";

        return implode("\n", $lines);
    }

    protected static function markDoneByIndex(User $sender, int $index): string
    {
        $items = CopilotReminder::where('user_id', $sender->id)
            ->where('is_done', false)
            ->orderBy('id')
            ->get();

        if ($index < 1 || $index > $items->count()) {
            return "Ich habe keine offene Erinnerung mit der Nummer **{$index}** gefunden. Mit *„Meine Erinnerungen“* siehst du die aktuellen Nummern.";
        }

        $target = $items->values()->get($index - 1);
        $target->is_done = true;
        $target->save();

        return "✅ Erledigt und abgehakt: **{$target->content}**";
    }

    protected static function detectPerson(string $text): ?string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach (['Leon', 'Dario', 'Jil', 'Zoe', 'Robert'] as $name) {
            if (preg_match('/\b' . mb_strtolower($name, 'UTF-8') . '\b/u', $lower)) {
                return $name;
            }
        }
        return null;
    }

    protected static function detectSimpleDate(string $text): ?\Carbon\Carbon
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $now = now('Europe/Zurich');

        if (str_contains($lower, 'heute')) {
            return $now->copy();
        }
        if (str_contains($lower, 'morgen')) {
            return $now->copy()->addDay();
        }
        if (str_contains($lower, 'übermorgen')) {
            return $now->copy()->addDays(2);
        }

        $weekdays = [
            'montag' => \Carbon\Carbon::MONDAY,
            'dienstag' => \Carbon\Carbon::TUESDAY,
            'mittwoch' => \Carbon\Carbon::WEDNESDAY,
            'donnerstag' => \Carbon\Carbon::THURSDAY,
            'freitag' => \Carbon\Carbon::FRIDAY,
            'samstag' => \Carbon\Carbon::SATURDAY,
            'sonntag' => \Carbon\Carbon::SUNDAY,
        ];
        foreach ($weekdays as $de => $dayConst) {
            if (str_contains($lower, $de)) {
                return $now->copy()->next($dayConst);
            }
        }

        if (preg_match('/\b(\d{1,2})\.(\d{1,2})\.(?:(\d{2,4}))?\b/', $text, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = isset($m[3]) ? (strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3]) : $now->year;
            if (checkdate($month, $day, $year)) {
                return \Carbon\Carbon::createFromDate($year, $month, $day, 'Europe/Zurich');
            }
        }

        return null;
    }
}
