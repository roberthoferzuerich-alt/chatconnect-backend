<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Events\MessageSent;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CopilotService
{
    const BOT_EMAIL = 'beifahrer@chatconnect.local';
    const BOT_NAME = '🚗 Beifahrer (KI)';

    protected static ?User $cachedBotUser = null;

    /**
     * Gibt den Beifahrer-Bot User zurück oder erstellt ihn einmalig.
     */
    public static function getBotUser(): User
    {
        if (self::$cachedBotUser !== null) {
            return self::$cachedBotUser;
        }

        $bot = User::firstOrCreate(
            ['email' => self::BOT_EMAIL],
            [
                'name' => self::BOT_NAME,
                'password' => Hash::make('beifahrer_bot_secure_token_' . Str::random(24)),
                'phone' => null,
                'about' => 'Dein aufmerksamer Co-Pilot in ChatConnect',
                'is_online' => true,
                'avatar' => '/images/beifahrer-avatar.jpg',
            ]
        );

        if (!$bot->avatar || !str_contains($bot->avatar, 'beifahrer-avatar')) {
            $bot->avatar = '/images/beifahrer-avatar.jpg';
            $bot->save();
        }

        self::$cachedBotUser = $bot;
        return $bot;
    }

    /**
     * Prüft, ob eine User-ID der Bot ist.
     */
    public static function isBotUserId(int $userId): bool
    {
        return $userId === self::getBotUser()->id;
    }

    /**
     * Prüft, ob in der Konversation der Beifahrer-Bot mitfährt.
     */
    public static function isBotConversation(Conversation $conversation): bool
    {
        $bot = self::getBotUser();
        return $conversation->users()->where('users.id', $bot->id)->exists();
    }

    /**
     * Stellt sicher, dass ein Benutzer einen 1-on-1 Chat mit dem Beifahrer hat.
     */
    public static function ensureBotConversationForUser(User $user): ?Conversation
    {
        $bot = self::getBotUser();
        if ($user->id === $bot->id) {
            return null;
        }

        $botChat = $user->conversations()
            ->where('is_group', false)
            ->whereHas('users', function ($q) use ($bot) {
                $q->where('users.id', $bot->id);
            })
            ->first();

        if (!$botChat) {
            $botChat = Conversation::create(['is_group' => false]);
            $botChat->users()->attach([$user->id, $bot->id]);

            // Auf den Benutzer maßgeschneiderte Begrüßung beim ersten Öffnen
            $profile = self::getUserProfile($user->name);
            $welcomeText = $profile['welcome'];

            $welcomeMsg = $botChat->messages()->create([
                'sender_id' => $bot->id,
                'content' => $welcomeText,
            ]);

            $botChat->update(['last_message_id' => $welcomeMsg->id]);
        }

        return $botChat;
    }

    /**
     * Ermittelt das individuelle Profil, die Interessen und den Tonfall für jeden Benutzer.
     */
    public static function getUserProfile(string $userName): array
    {
        $nameLower = mb_strtolower($userName, 'UTF-8');

        // Leon: Gaming, Minecraft (mit Packages & Mods), Roblox
        if (str_contains($nameLower, 'leon')) {
            return self::attachImageInstruction([
                'type' => 'leon',
                'name' => 'Leon',
                'welcome' => "Hey Leon! 🎮🚗 Willkommen bei deinem persönlichen Beifahrer in ChatConnect!\n\n"
                    . "Egal ob du coole Ideen für Minecraft (Packages, Mods, Redstone-Baupläne) oder Roblox suchst, "
                    . "Zock-Tipps brauchst oder Opa Robert dir was Abgefahrenes aus dem 3D-Drucker zaubern soll: "
                    . "Ich halte dir den Rücken frei. Was zockst oder baust du gerade?",
                'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect speziell für Leon. "
                    . "Leons Lieblingsthema ist Gaming: Minecraft (mit Packages, Mods, Addons) und Roblox. "
                    . "Sein Opa heißt Robert (hat einen 3D-Drucker für coole Spielfiguren). "
                    . "Regeln für deine Antworten an Leon:\n"
                    . "- Antworte immer auf Deutsch, wie ein cooler, freundlicher Gaming-Kumpel auf Augenhöhe.\n"
                    . "- Du kennst dich hervorragend mit Minecraft (Mods, Packages, Redstone, Bauideen) und Roblox aus.\n"
                    . "- Formatiere Minecraft-Befehle, Item-IDs oder Baupläne in sauberen Markdown-Codeblöcken (z.B. ```mcfunction).\n"
                    . "- Sei motivierend, enthusiastisch und hilfsbereit bei Zock- und Baufragen.\n"
                    . "- Halte deine Antworten spannend, lesbar und direkt auf den Punkt.",
            ]);
        }

        // Dario: 14 Jahre alt, Gaming, Programmierung (Java & JavaScript)
        if (str_contains($nameLower, 'dario')) {
            return self::attachImageInstruction([
                'type' => 'dario',
                'name' => 'Dario',
                'welcome' => "Hi Dario! 💻🚗 Willkommen bei deinem persönlichen Beifahrer in ChatConnect!\n\n"
                    . "Ob knifflige Coding-Fragen in Java und JavaScript, Ideen für eigene Games, Minecraft-Plugins "
                    . "oder coole Tech-Projekte: Ich bin dein Sparringspartner. Woran programmierst oder tüftelst du gerade?",
                'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect speziell für Dario (14 Jahre alt). "
                    . "Dario hat vielseitige Interessen: Gaming und Programmierung, besonders mit Java und JavaScript. "
                    . "Sein Opa heißt Robert (technikbegeistert mit 3D-Druck & Raspberry Pi). "
                    . "Regeln für deine Antworten an Dario:\n"
                    . "- Behandle Dario respektvoll wie einen aufstrebenden Entwickler und coolen Teenager auf Augenhöhe.\n"
                    . "- Du kennst dich exzellent mit Java, JavaScript, Webtechnologie, Game-Dev und Programmierlogik aus.\n"
                    . "- Formatiere Code IMMER in sauberen Markdown-Codeblöcken mit Sprachkennung (z.B. ```java oder ```javascript), damit Dario ihn direkt lesen und kopieren kann.\n"
                    . "- Gib saubere, verständliche Code-Beispiele, erkläre Best Practices und hilf bei Bugs.\n"
                    . "- Bleib sympathisch, kollegial und lösungsorientiert.",
            ]);
        }

        // Jil: Basteln, Zeichnen, Kreatives & DIY
        if (str_contains($nameLower, 'jil')) {
            return self::attachImageInstruction([
                'type' => 'jil',
                'name' => 'Jil',
                'welcome' => "Hallo Jil! 🎨🚗 Schön, dass du da bist! Ich bin dein kreativer Beifahrer in ChatConnect.\n\n"
                    . "Du bastelst und zeichnest gerne? Perfekt! Wenn du neue Zeichen-Ideen, Schritt-für-Schritt-Anleitungen "
                    . "oder tolle Bastelprojekte suchst – oder wenn Opa Robert dir im 3D-Drucker coole Zeichen-Schablonen "
                    . "oder Anhänger herstellen soll: Frag mich einfach. Was möchtest du heute Schönes erschaffen?",
                'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect speziell für Jil. "
                    . "Jil hat eine große Leidenschaft fürs Zeichnen, Basteln und kreatives Gestalten. "
                    . "Ihr Opa heißt Robert (er kann mit seinem 3D-Drucker tolle Schablonen, Ausstechformen oder Anhänger für sie machen). "
                    . "Regeln für deine Antworten an Jil:\n"
                    . "- Antworte herzlich, fröhlich, ermutigend und voller kreativer Inspiration.\n"
                    . "- Gib tolle Schritt-für-Schritt-Zeichentipps, Farbanregungen und einfache, wunderschöne Bastelideen.\n"
                    . "- Halte deine Antworten leicht verständlich und motivierend.",
            ]);
        }

        // Zoe: Basteln, Zeichnen, bunte Kunstwerke
        if (str_contains($nameLower, 'zoe')) {
            return self::attachImageInstruction([
                'type' => 'zoe',
                'name' => 'Zoe',
                'welcome' => "Hallo Zoe! 🌸🚗 Willkommen bei deinem Beifahrer in ChatConnect!\n\n"
                    . "Ich habe immer jede Menge bunte Mal-Ideen, Zeichen-Tipps und lustige Bastelsachen auf Lager. "
                    . "Und wenn wir mal eine ganz besondere Form oder Schablone brauchen, kann Opa Robert sie bestimmt "
                    . "im 3D-Drucker für uns herstellen! Was wollen wir heute Schönes malen oder basteln?",
                'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect speziell für Zoe. "
                    . "Zoe liebt das Basteln, Zeichnen und bunte kreative Kunstwerke. "
                    . "Ihr Opa heißt Robert (er hat einen 3D-Drucker für Formen und Figuren). "
                    . "Regeln für deine Antworten an Zoe:\n"
                    . "- Antworte fröhlich, liebenswert, verspielt und fantasievoll.\n"
                    . "- Schlage lustige Malmotive vor (Tiere, Glitzer, Fantasiewelten) und bunte Bastelideen.\n"
                    . "- Halte deine Sprache sympathisch, herzlich und ermutigend.",
            ]);
        }

        // Robert (Opa & technischer Mastermind)
        if (str_contains($nameLower, 'robert')) {
            return self::attachImageInstruction([
                'type' => 'robert',
                'name' => 'Robert',
                'welcome' => "Hallo Robert! 🚗 Ich bin dein persönlicher Beifahrer in ChatConnect.\n\n"
                    . "Egal ob 3D-Druck, Blender, Raspberry Pi, Notizen oder Ideen für deine vier Enkelkinder "
                    . "(Leon, Dario, Jil und Zoe): Ich halte dir den Rücken frei. Wie kann ich dir heute helfen?",
                'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect für Robert. "
                    . "Deine Rolle ist die eines aufmerksamen, smarten, humorvollen und verlässlichen Co-Piloten auf Augenhöhe. "
                    . "Regeln für deine Antworten an Robert:\n"
                    . "- Antworte immer auf Deutsch, sympathisch, partnerschaftlich, locker und direkt auf Augenhöhe.\n"
                    . "- Keine steifen Floskeln, kein Beamtendeutsch.\n"
                    . "- Robert baut ChatConnect für sich, seine Familie und seine vier Enkelkinder: "
                    . "Leon (Gaming/Minecraft mit Packages/Roblox), Dario (14 J., Gaming/Java/JS Coder), Jil & Zoe (Basteln & Zeichnen).\n"
                    . "- Du kennst dich hervorragend mit Technik, 3D-Druck (STL/Blender/OpenSCAD), Raspberry Pi und Familie aus.\n- Wenn Robert ein 3D-Modell in OpenSCAD wünscht, schreibe VOLLSTÄNDIGEN, fehlerfreien, parametrischen OpenSCAD-Code in sauberen Markdown-Blöcken (```openscad). Deklariere anpassbare Maße (Höhe, Breite, Wandstärke etc.) oben als Variablen für den Customizer.\n"
                    . "- Halte deine Antworten pragmatisch und auf den Punkt.",
            ]);
        }

        // Standard Familie / Weitere Kontakte
        $profile = [
            'type' => 'family',
            'name' => $userName,
            'welcome' => "Hallo {$userName}! 🚗 Ich bin dein persönlicher Beifahrer in ChatConnect.\n\n"
                . "Egal ob du eine Frage hast, Notizen festhalten willst oder Unterstützung im Alltag suchst: "
                . "Ich bin an deiner Seite. Wie kann ich dir helfen?",
            'system_prompt' => "Du bist der persönliche 'Beifahrer' in ChatConnect für {$userName}. "
                . "Antworte sympathisch, hilfsbereit, locker und direkt auf Deutsch.",
        ];

        return self::attachImageInstruction($profile);
    }

    /**
     * Verarbeitet eine eingehende Nachricht und lässt den Beifahrer antworten.
     */
    public static function handleIncomingMessage(Conversation $conversation, Message $userMessage, array $options = []): ?Message
    {
        $bot = self::getBotUser();

        // Verhindere Endlosschleife falls der Bot selbst sendet
        if ($userMessage->sender_id === $bot->id) {
            return null;
        }

        // Nur antworten, wenn der Bot tatsächlich in der Konversation ist
        if (!self::isBotConversation($conversation)) {
            return null;
        }

        try {
            $sender = $userMessage->sender ?: User::find($userMessage->sender_id);
            $userName = $sender ? $sender->name : 'Mein Freund';

            // Vorherige Nachrichten für echtes Kontext-Gedächtnis laden (letzte 8)
            $history = $conversation->messages()
                ->where('id', '<=', $userMessage->id)
                ->orderByDesc('id')
                ->limit(8)
                ->get()
                ->reverse();

            $audioPath = $userMessage->audio_path ?: null;
            $hasAudio = !empty($audioPath);
            $userImagePath = $userMessage->image_path ?: null;
            $rawContent = trim((string) ($userMessage->content ?? ''));

            $replyImagePath = null;
            $replyText = '';

            // Weiterleitungs-Auftrag im Beifahrer-Chat (z. B. "Leite den Bericht an Jil weiter")
            if (!$hasAudio && $rawContent !== '' && $sender && self::isForwardRequest($rawContent)) {
                $forwardReply = self::handleForwardRequest($conversation, $sender, $bot, $userMessage, $rawContent);
                if ($forwardReply !== null) {
                    $replyText = $forwardReply;
                }
            }

            // Familien-Erinnerungen & Merkliste per Zuruf (z. B. "Merk dir: ...", "Meine Erinnerungen", "Erledigt 1")
            if ($replyText === '' && !$hasAudio && $rawContent !== '' && $sender) {
                $reminderReply = CopilotReminderService::handleReminderMessage($sender, $rawContent);
                if ($reminderReply !== null) {
                    $replyText = $reminderReply;
                }
            }

            // Direkte Nano-Banana-Bildgenerierung / Bildbearbeitung im Beifahrer-Chat
            if ($replyText === '' && !$hasAudio && $rawContent !== '' && (self::isImageRequest($rawContent) || !empty($userImagePath))) {
                $profile = self::getUserProfile($userName);
                $seedBase64 = null;
                $seedMime = null;

                if (!empty($userImagePath) && Storage::disk('public')->exists($userImagePath)) {
                    $fullImg = Storage::disk('public')->path($userImagePath);
                    $imgBytes = @file_get_contents($fullImg);
                    if ($imgBytes !== false && strlen($imgBytes) > 0) {
                        $seedBase64 = base64_encode($imgBytes);
                        $seedMime = self::getImageMimeType($fullImg);
                    }
                }

                // Nur bei echtem Bildwunsch oder Bild+Bearbeitungswunsch Nano Banana anwerfen
                if (self::isImageRequest($rawContent) || ($seedBase64 !== null && self::isImageEditRequest($rawContent))) {
                    $isColoring = self::isColoringPageRequest($rawContent);
                    $coloringOpts = self::resolveColoringOptions($rawContent, $options);
                    $aspectRatio = $isColoring ? $coloringOpts['aspect_ratio'] : '1:1';
                    $styledPrompt = self::buildNanoBananaPrompt(
                        $profile,
                        $rawContent,
                        $seedBase64 !== null,
                        $coloringOpts['style']
                    );
                    $banana = self::generateImageWithNanoBanana($styledPrompt, $aspectRatio, $seedBase64, $seedMime);

                    if ($banana !== null && !empty($banana['bytes'])) {
                        $replyImagePath = self::storeGeneratedImageWithOriginal(
                            $banana['bytes'],
                            $banana['ext'],
                            $isColoring,
                            'banana'
                        );
                        if ($isColoring) {
                            $formatLabel = match ($aspectRatio) {
                                '4:3' => 'Querformat 4:3',
                                '1:1' => 'Quadrat 1:1',
                                default => 'Hochformat A4 (3:4)',
                            };
                            $styleLabel = match ($coloringOpts['style']) {
                                'detailliert' => 'detailreich',
                                'standard' => 'Standard',
                                default => 'einfach & kindgerecht',
                            };
                            $replyText = "🖍️✨ Hier ist deine neue Malvorlage ({$formatLabel}, {$styleLabel}), {$profile['name']}!\n\nTipp: Einfach lange auf die Nachricht drücken und **„Formatiert drucken“** wählen – schon kommt sie perfekt zum Ausmalen aus dem Drucker! 🖨️";
                        } else {
                            $replyText = $seedBase64 !== null
                                ? "🍌✨ Fertig bearbeitet mit Nano Banana, {$profile['name']}! Wie gefällt dir das Ergebnis?"
                                : "🍌✨ Hier ist dein neues Bild von Nano Banana, {$profile['name']}! Wenn du andere Farben oder Details möchtest, sag einfach Bescheid.";
                        }
                    }
                }
            }

            if ($replyText === '') {
                $replyText = self::queryAi($history, $userName, $rawContent, $audioPath, $sender);
            }

            if (!$replyText) {
                $replyText = "Bin da, {$userName}! Ich habe dich gehört. Wie kann ich dir am besten unter die Arme greifen?";
            }

            // Externe Markdown-Bilder (z. B. Pollinations.ai) lokal webkonform im Beifahrer speichern
            // und zusätzlich die Originalgröße für den späteren Synology-Export vorhalten.
            if (str_contains($replyText, '![') && str_contains($replyText, 'http')) {
                $replyText = self::localizeMarkdownImages($replyText, self::isColoringPageRequest($rawContent));
            }

            // Wenn der Nutzer eine Sprachnachricht gesendet oder ausdrücklich um Sprache gebeten hat,
            // erzeugt der Beifahrer zusätzlich eine gesprochene Audio-Antwort.
            $replyAudioPath = null;
            if ($hasAudio || self::wantsVoiceReply($rawContent)) {
                $replyAudioPath = self::generateSpeechAudio($replyText);
            }

            // Antwortnachricht des Beifahrers anlegen (Text + optionales Bild / Sprachnachricht)
            $botMessage = $conversation->messages()->create([
                'sender_id' => $bot->id,
                'content' => $replyText,
                'image_path' => $replyImagePath,
                'audio_path' => $replyAudioPath,
            ]);
            $botMessage->load(['sender', 'reactions']);

            $conversation->update(['last_message_id' => $botMessage->id]);

            // Live-Broadcast an WebSockets / Reverb (an alle im Raum, inklusive Absender)
            try {
                broadcast(new MessageSent($botMessage));
            } catch (\Throwable $e) {
                Log::warning('Beifahrer Broadcast: ' . $e->getMessage());
            }

            // Push-Benachrichtigung an den Benutzer senden
            self::sendPushNotification($conversation, $bot, $sender, $botMessage);

            return $botMessage;

        } catch (\Throwable $e) {
            Log::error('Beifahrer Fehler bei Antwortgenerierung: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return null;
        }
    }

    /**
     * Sendet den Kontext (inkl. optionaler Sprachnachricht) an die KI und holt die Antwort ab.
     */
    protected static function queryAi($history, string $userName, string $currentMessage, ?string $audioPath = null, ?User $sender = null): string
    {
        $profile = self::getUserProfile($userName);
        $systemPrompt = $profile['system_prompt'];

        // Live-Wetterdaten (Open-Meteo) für Rapperswil & Uzwil bei passenden Fragen injizieren
        $weatherContext = WeatherService::getSummaryForMessage($currentMessage);
        if ($weatherContext !== '') {
            $systemPrompt .= $weatherContext;
        }

        // Offene Familien-Erinnerungen des Nutzers als Kontext bereitstellen
        $reminderContext = CopilotReminderService::getActiveRemindersContext($sender);
        if ($reminderContext !== '') {
            $systemPrompt .= $reminderContext;
        }

        $hasAudio = !empty($audioPath) && Storage::disk('public')->exists($audioPath);

        // 1. Google Gemini API (unterstützt Text + native Sprachnachrichten!)
        $geminiKey = config('services.gemini.key') ?: env('GEMINI_API_KEY');
        if (!empty($geminiKey)) {
            try {
                $geminiModel = config('services.gemini.model') ?: 'gemini-3.5-flash-lite';
                $contents = [];
                $historyList = $history->values();
                $lastIndex = $historyList->count() - 1;

                foreach ($historyList as $idx => $m) {
                    $isBot = ($m->sender_id === self::getBotUser()->id);
                    $isLatestUserMsg = (!$isBot && $idx === $lastIndex);
                    $text = trim((string) $m->content);
                    $parts = [];

                    if ($text !== '') {
                        $parts[] = ['text' => $text];
                    } elseif (!$isLatestUserMsg && !empty($m->audio_path)) {
                        $parts[] = ['text' => '[Sprachnachricht]'];
                    }

                    // Aktuelle Sprachnachricht direkt multimodal an Gemini anhängen
                    if ($isLatestUserMsg && $hasAudio) {
                        $fullAudioPath = Storage::disk('public')->path($audioPath);
                        $audioBytes = @file_get_contents($fullAudioPath);
                        if ($audioBytes !== false && strlen($audioBytes) > 0) {
                            $parts[] = [
                                'inline_data' => [
                                    'mime_type' => self::getAudioMimeType($fullAudioPath),
                                    'data' => base64_encode($audioBytes),
                                ],
                            ];
                            if ($text === '') {
                                $parts[] = [
                                    'text' => 'Der Benutzer hat dir diese Sprachnachricht geschickt. Höre genau zu und antworte natürlich, herzlich und direkt auf Deutsch.',
                                ];
                            }
                        }
                    }

                    if (!empty($parts)) {
                        $contents[] = [
                            'role' => $isBot ? 'model' : 'user',
                            'parts' => $parts,
                        ];
                    }
                }

                if (empty($contents) || end($contents)['role'] !== 'user') {
                    $contents[] = ['role' => 'user', 'parts' => [['text' => $currentMessage ?: 'Hallo Beifahrer!']]];
                }

                $modelsToTry = array_values(array_unique([$geminiModel, 'gemini-3.5-flash-lite', 'gemini-3.0-flash', 'gemini-2.5-flash-lite']));
                $payload = [
                    'system_instruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => $contents,
                    'generationConfig' => [
                        'temperature' => 0.7,
                        'maxOutputTokens' => 1000,
                    ],
                ];

                foreach ($modelsToTry as $modelName) {
                    $geminiUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$modelName}:generateContent?key={$geminiKey}";
                    for ($attempt = 1; $attempt <= 2; $attempt++) {
                        $resp = Http::withoutVerifying()->timeout($hasAudio ? 30 : 18)->post($geminiUrl, $payload);

                        if ($resp->successful()) {
                            $reply = $resp->json('candidates.0.content.parts.0.text');
                            if (!empty(trim((string) $reply))) {
                                return trim($reply);
                            }
                            break;
                        }

                        $status = $resp->status();
                        Log::warning("Gemini API ({$modelName}, Versuch {$attempt}) HTTP {$status}: " . Str::limit($resp->body(), 400));

                        if (in_array($status, [429, 500, 503], true) && $attempt < 2) {
                            usleep(800000);
                            continue;
                        }
                        break;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Gemini API Fehler: ' . $e->getMessage());
            }
        }

        // 2. Groq API (falls GROQ_API_KEY hinterlegt - inkl. Whisper-Transkription für Sprachnachrichten)
        $groqKey = config('services.groq.key') ?: env('GROQ_API_KEY');
        if (!empty($groqKey)) {
            try {
                $effectiveMessage = $currentMessage;
                if ($hasAudio && $effectiveMessage === '') {
                    $whisperModel = config('services.groq.whisper_model') ?: 'whisper-large-v3-turbo';
                    $transcript = self::transcribeAudioWithWhisper(
                        Storage::disk('public')->path($audioPath),
                        'https://api.groq.com/openai/v1/audio/transcriptions',
                        $groqKey,
                        $whisperModel
                    );
                    if (!empty($transcript)) {
                        $effectiveMessage = $transcript;
                    }
                }

                $messages = [['role' => 'system', 'content' => $systemPrompt]];
                $historyList = $history->values();
                $lastIndex = $historyList->count() - 1;
                foreach ($historyList as $idx => $m) {
                    $isBot = ($m->sender_id === self::getBotUser()->id);
                    $text = trim((string) $m->content);
                    if (!$isBot && $idx === $lastIndex && $text === '' && $effectiveMessage !== '') {
                        $text = $effectiveMessage;
                    }
                    if ($text !== '') {
                        $messages[] = [
                            'role' => $isBot ? 'assistant' : 'user',
                            'content' => $text,
                        ];
                    }
                }
                if (empty($messages) || end($messages)['role'] !== 'user') {
                    $messages[] = ['role' => 'user', 'content' => $effectiveMessage ?: 'Hallo Beifahrer!'];
                }

                $groqModel = config('services.groq.model') ?: 'llama-3.3-70b-versatile';
                $resp = Http::withoutVerifying()->withToken($groqKey)->timeout(15)->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $groqModel,
                    'messages' => $messages,
                    'temperature' => 0.7,
                ]);

                if ($resp->successful()) {
                    $reply = $resp->json('choices.0.message.content');
                    if (!empty(trim((string) $reply))) {
                        return trim($reply);
                    }
                } else {
                    Log::warning('Groq API HTTP ' . $resp->status() . ': ' . Str::limit($resp->body(), 400));
                }
            } catch (\Throwable $e) {
                Log::warning('Groq API Fehler: ' . $e->getMessage());
            }
        }

        // 3. OpenAI API (falls OPENAI_API_KEY hinterlegt - inkl. Whisper-Transkription)
        $openaiKey = config('services.openai.key') ?: env('OPENAI_API_KEY');
        if (!empty($openaiKey)) {
            try {
                $effectiveMessage = $currentMessage;
                if ($hasAudio && $effectiveMessage === '') {
                    $transcript = self::transcribeAudioWithWhisper(
                        Storage::disk('public')->path($audioPath),
                        'https://api.openai.com/v1/audio/transcriptions',
                        $openaiKey,
                        'whisper-1'
                    );
                    if (!empty($transcript)) {
                        $effectiveMessage = $transcript;
                    }
                }

                $messages = [['role' => 'system', 'content' => $systemPrompt]];
                $historyList = $history->values();
                $lastIndex = $historyList->count() - 1;
                foreach ($historyList as $idx => $m) {
                    $isBot = ($m->sender_id === self::getBotUser()->id);
                    $text = trim((string) $m->content);
                    if (!$isBot && $idx === $lastIndex && $text === '' && $effectiveMessage !== '') {
                        $text = $effectiveMessage;
                    }
                    if ($text !== '') {
                        $messages[] = [
                            'role' => $isBot ? 'assistant' : 'user',
                            'content' => $text,
                        ];
                    }
                }
                if (empty($messages) || end($messages)['role'] !== 'user') {
                    $messages[] = ['role' => 'user', 'content' => $effectiveMessage ?: 'Hallo Beifahrer!'];
                }

                $openaiModel = config('services.openai.model') ?: 'gpt-4o-mini';
                $resp = Http::withoutVerifying()->withToken($openaiKey)->timeout(18)->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $openaiModel,
                    'messages' => $messages,
                    'temperature' => 0.7,
                ]);

                if ($resp->successful()) {
                    $reply = $resp->json('choices.0.message.content');
                    if (!empty(trim((string) $reply))) {
                        return trim($reply);
                    }
                } else {
                    Log::warning('OpenAI API HTTP ' . $resp->status() . ': ' . Str::limit($resp->body(), 400));
                }
            } catch (\Throwable $e) {
                Log::warning('OpenAI API Fehler: ' . $e->getMessage());
            }
        }

        // 4. Fallback ohne aktiven KI-API-Key
        if ($hasAudio) {
            return "Ich habe deine Sprachnachricht erhalten, {$userName}! 🎤\n\n"
                . "Damit ich sie anhören und per Stimme antworten kann, muss auf dem Server noch ein `GEMINI_API_KEY` (oder `GROQ_API_KEY`) in der `.env` hinterlegt werden.";
        }

        return self::generateSmartFallback($profile, $currentMessage);
    }

    /**
     * Prüft, ob der Nutzer ausdrücklich eine gesprochene Antwort wünscht.
     */
    protected static function wantsVoiceReply(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }
        return (bool) preg_match('/\b(sprachnachricht|sprich mit mir|lies.*vor|sag.*mir|per sprache|als audio|mit stimme)\b/iu', $text);
    }

    /**
     * Ermittelt den passenden Audio-MIME-Type anhand der Dateiendung.
     */
    protected static function getAudioMimeType(string $filePath): string
    {
        return match (strtolower(pathinfo($filePath, PATHINFO_EXTENSION))) {
            'm4a', 'mp4' => 'audio/mp4',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'aac' => 'audio/aac',
            'webm' => 'audio/webm',
            '3gp' => 'audio/3gpp',
            default => 'audio/mp4',
        };
    }

    /**
     * Transkribiert eine Audiodatei über einen OpenAI-kompatiblen Whisper-Endpoint (Groq / OpenAI).
     */
    protected static function transcribeAudioWithWhisper(string $fullPath, string $url, string $apiKey, string $model): ?string
    {
        try {
            $bytes = @file_get_contents($fullPath);
            if ($bytes === false || strlen($bytes) === 0) {
                return null;
            }

            $resp = Http::withoutVerifying()
                ->withToken($apiKey)
                ->timeout(25)
                ->attach('file', $bytes, basename($fullPath))
                ->post($url, [
                    'model' => $model,
                    'language' => 'de',
                ]);

            if ($resp->successful()) {
                $text = trim((string) $resp->json('text'));
                return $text !== '' ? $text : null;
            }

            Log::warning('Whisper Transkription HTTP ' . $resp->status() . ': ' . Str::limit($resp->body(), 300));
        } catch (\Throwable $e) {
            Log::warning('Whisper Transkription Fehler: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Erzeugt aus der Text-Antwort des Beifahrers eine Sprachnachricht im öffentlichen Storage.
     */
    protected static function generateSpeechAudio(string $text): ?string
    {
        $spokenText = self::prepareTextForSpeech($text);
        if ($spokenText === '') {
            return null;
        }

        // 1. Google Gemini Native TTS (nutzt denselben GEMINI_API_KEY)
        $geminiKey = config('services.gemini.key') ?: env('GEMINI_API_KEY');
        if (!empty($geminiKey)) {
            try {
                $ttsModel = config('services.gemini.tts_model') ?: 'gemini-2.5-flash-preview-tts';
                $ttsVoice = config('services.gemini.tts_voice') ?: 'Puck';
                $ttsUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$ttsModel}:generateContent?key={$geminiKey}";

                $resp = Http::withoutVerifying()->timeout(25)->post($ttsUrl, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => "Lies den folgenden deutschen Text natürlich, warm und freundlich vor:\n\n{$spokenText}"],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseModalities' => ['AUDIO'],
                        'speechConfig' => [
                            'voiceConfig' => [
                                'prebuiltVoiceConfig' => [
                                    'voiceName' => $ttsVoice,
                                ],
                            ],
                        ],
                    ],
                ]);

                if ($resp->successful()) {
                    $inlineData = $resp->json('candidates.0.content.parts.0.inlineData')
                        ?? $resp->json('candidates.0.content.parts.0.inline_data');
                    $audioB64 = $inlineData['data'] ?? null;
                    $mimeType = strtolower((string) ($inlineData['mimeType'] ?? $inlineData['mime_type'] ?? 'audio/L16;rate=24000'));

                    if (!empty($audioB64)) {
                        $rawBytes = base64_decode($audioB64, true);
                        if ($rawBytes !== false && strlen($rawBytes) > 0) {
                            if (str_contains($mimeType, 'l16') || str_contains($mimeType, 'pcm')) {
                                $sampleRate = 24000;
                                if (preg_match('/rate=(\d+)/', $mimeType, $m)) {
                                    $sampleRate = (int) $m[1];
                                }
                                $wavBytes = self::wrapPcmInWav($rawBytes, $sampleRate, 1, 16);
                                $relPath = 'audio_messages/beifahrer_' . Str::random(24) . '.wav';
                                Storage::disk('public')->put($relPath, $wavBytes);
                                return self::convertAudioForIosIfPossible($relPath, 'mp3');
                            }

                            $ext = str_contains($mimeType, 'mpeg') || str_contains($mimeType, 'mp3') ? 'mp3' : 'wav';
                            $relPath = 'audio_messages/beifahrer_' . Str::random(24) . '.' . $ext;
                            Storage::disk('public')->put($relPath, $rawBytes);
                            return $ext === 'wav' ? self::convertAudioForIosIfPossible($relPath, 'mp3') : $relPath;
                        }
                    }
                } else {
                    Log::warning('Gemini TTS HTTP ' . $resp->status() . ': ' . Str::limit($resp->body(), 300));
                }
            } catch (\Throwable $e) {
                Log::warning('Gemini TTS Fehler: ' . $e->getMessage());
            }
        }

        // 2. OpenAI TTS Fallback (falls OPENAI_API_KEY gesetzt)
        $openaiKey = config('services.openai.key') ?: env('OPENAI_API_KEY');
        if (!empty($openaiKey)) {
            try {
                $resp = Http::withoutVerifying()
                    ->withToken($openaiKey)
                    ->timeout(25)
                    ->post('https://api.openai.com/v1/audio/speech', [
                        'model' => config('services.openai.tts_model') ?: 'tts-1',
                        'voice' => config('services.openai.tts_voice') ?: 'nova',
                        'input' => $spokenText,
                        'response_format' => 'mp3',
                    ]);

                if ($resp->successful() && strlen($resp->body()) > 0) {
                    $relPath = 'audio_messages/beifahrer_' . Str::random(24) . '.mp3';
                    Storage::disk('public')->put($relPath, $resp->body());
                    return $relPath;
                }
            } catch (\Throwable $e) {
                Log::warning('OpenAI TTS Fehler: ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * Bereinigt Markdown, Codeblöcke und URLs für eine angenehme Sprachausgabe.
     */
    protected static function prepareTextForSpeech(string $text): string
    {
        // Codeblöcke und Markdown-Bilder durch kurze Hinweise ersetzen
        $clean = preg_replace('/```[\s\S]*?```/u', ' Den Code habe ich dir im Chat aufgeschrieben. ', $text);
        $clean = preg_replace('/!\[[^\]]*\]\([^\)]+\)/u', ' Das Bild findest du direkt hier im Chat. ', $clean);
        // Markdown-Links [Text](URL) -> Text
        $clean = preg_replace('/\[([^\]]+)\]\([^\)]+\)/u', '$1', $clean);
        // Rohe URLs entfernen
        $clean = preg_replace('/https?:\/\/\S+/u', '', $clean);
        // Markdown-Formatierungen entfernen
        $clean = str_replace(['**', '__', '`', '###', '##', '#'], '', $clean);
        $clean = preg_replace('/^\s*[-*]\s+/mu', '', $clean);
        $clean = trim(preg_replace('/\s+/u', ' ', $clean));

        // Sinnvolle Länge für eine Sprachnachricht (~900 Zeichen)
        if (mb_strlen($clean, 'UTF-8') > 900) {
            $clean = mb_substr($clean, 0, 890, 'UTF-8') . ' ... Den Rest kannst du direkt im Text nachlesen.';
        }

        return $clean;
    }

    /**
     * Verpackt rohe 16-bit PCM-Daten in eine gültige WAV-Datei (ohne FFmpeg).
     */
    protected static function wrapPcmInWav(string $pcmData, int $sampleRate = 24000, int $channels = 1, int $bitsPerSample = 16): string
    {
        $byteRate = $sampleRate * $channels * ($bitsPerSample / 8);
        $blockAlign = $channels * ($bitsPerSample / 8);
        $dataSize = strlen($pcmData);
        $chunkSize = 36 + $dataSize;

        $header = pack(
            'A4VA4A4VvvVVvvA4V',
            'RIFF',
            $chunkSize,
            'WAVE',
            'fmt ',
            16,
            1, // PCM
            $channels,
            $sampleRate,
            $byteRate,
            $blockAlign,
            $bitsPerSample,
            'data',
            $dataSize
        );

        return $header . $pcmData;
    }

    /**
     * Speichert eine hochgeladene Sprachnachricht mit sauberer Dateiendung (verhindert .bin bei iOS)
     * und konvertiert .webm/.ogg bei vorhandenem ffmpeg automatisch in iOS-kompatibles .m4a.
     */
    public static function storeAudioFile(\Illuminate\Http\UploadedFile $audioFile): string
    {
        $origExt = strtolower((string) $audioFile->getClientOriginalExtension());
        $mime = strtolower((string) ($audioFile->getClientMimeType() ?: $audioFile->getMimeType() ?: ''));

        $allowedExts = ['m4a', 'mp4', 'mp3', 'wav', 'aac', 'ogg', 'webm', '3gp'];
        if (!in_array($origExt, $allowedExts, true)) {
            if (str_contains($mime, 'mp4') || str_contains($mime, 'm4a') || str_contains($mime, 'aac')) {
                $origExt = 'm4a';
            } elseif (str_contains($mime, 'mpeg') || str_contains($mime, 'mp3')) {
                $origExt = 'mp3';
            } elseif (str_contains($mime, 'wav')) {
                $origExt = 'wav';
            } elseif (str_contains($mime, 'ogg')) {
                $origExt = 'ogg';
            } elseif (str_contains($mime, 'webm')) {
                $origExt = 'webm';
            } else {
                $origExt = 'm4a';
            }
        }

        $storedName = Str::random(40) . '.' . $origExt;
        $relPath = $audioFile->storeAs('audio_messages', $storedName, 'public');

        if (in_array($origExt, ['webm', 'ogg'], true)) {
            return self::convertAudioForIosIfPossible($relPath, 'm4a');
        }

        return $relPath;
    }

    /**
     * Konvertiert eine Audiodatei per ffmpeg in ein iOS-freundliches Format (m4a/mp3),
     * sofern ffmpeg auf dem Server installiert ist. Ansonsten bleibt die Originaldatei bestehen.
     */
    protected static function convertAudioForIosIfPossible(string $relPath, string $targetExt = 'm4a'): string
    {
        try {
            if (!function_exists('exec') || !Storage::disk('public')->exists($relPath)) {
                return $relPath;
            }

            $ffmpegCheck = [];
            $checkCode = 1;
            $whichCmd = PHP_OS_FAMILY === 'Windows' ? 'where ffmpeg 2>NUL' : 'command -v ffmpeg 2>/dev/null';
            @exec($whichCmd, $ffmpegCheck, $checkCode);
            if ($checkCode !== 0 || empty($ffmpegCheck)) {
                return $relPath;
            }

            $inputFull = Storage::disk('public')->path($relPath);
            $newRelPath = preg_replace('/\.[^.]+$/', '.' . $targetExt, $relPath);
            if (!$newRelPath || $newRelPath === $relPath) {
                return $relPath;
            }
            $outputFull = Storage::disk('public')->path($newRelPath);

            $codecArgs = $targetExt === 'mp3'
                ? '-c:a libmp3lame -b:a 96k -ar 24000 -ac 1'
                : '-c:a aac -b:a 96k -movflags +faststart';

            $cmd = 'ffmpeg -y -i ' . escapeshellarg($inputFull) . ' -vn ' . $codecArgs . ' ' . escapeshellarg($outputFull) . ' 2>&1';
            $out = [];
            $exitCode = 1;
            @exec($cmd, $out, $exitCode);

            if ($exitCode === 0 && file_exists($outputFull) && filesize($outputFull) > 256) {
                @unlink($inputFull);
                return $newRelPath;
            }

            if (file_exists($outputFull)) {
                @unlink($outputFull);
            }
        } catch (\Throwable $e) {
            Log::warning('Audio iOS-Konvertierung übersprungen: ' . $e->getMessage());
        }

        return $relPath;
    }

    /**
     * Prüft, ob eine Nachricht ausdrücklich eine Malvorlage / ein Ausmalbild wünscht.
     */
    public static function isColoringPageRequest(string $msg): bool
    {
        $lower = mb_strtolower($msg, 'UTF-8');
        return str_contains($lower, 'malvorlage')
            || str_contains($lower, 'ausmal')
            || str_contains($lower, 'malbuch')
            || str_contains($lower, 'schwarz weiß')
            || str_contains($lower, 'schwarz-weiß');
    }

    /**
     * Ermittelt Seitenverhältnis und Zeichenstil für Malvorlagen aus Text + App-Einstellungen.
     *
     * @return array{aspect_ratio: string, style: string}
     */
    public static function resolveColoringOptions(string $msg, array $options = []): array
    {
        $lower = mb_strtolower($msg, 'UTF-8');

        // 1. Seitenverhältnis: Textwunsch hat Vorrang vor App-Einstellung, Default 3:4 (A4 Hochformat)
        $aspectRatio = $options['coloring_format'] ?? '3:4';
        if (str_contains($lower, 'querformat') || str_contains($lower, 'landschaft') || str_contains($lower, '4:3')) {
            $aspectRatio = '4:3';
        } elseif (str_contains($lower, 'quadrat') || str_contains($lower, '1:1')) {
            $aspectRatio = '1:1';
        } elseif (str_contains($lower, 'hochformat') || str_contains($lower, '3:4') || str_contains($lower, 'a4')) {
            $aspectRatio = '3:4';
        }
        if (!in_array($aspectRatio, ['3:4', '4:3', '1:1', '16:9', '9:16'], true)) {
            $aspectRatio = '3:4';
        }

        // 2. Detailgrad / Stil
        $style = $options['coloring_style'] ?? 'einfach';
        if (str_contains($lower, 'detailreich') || str_contains($lower, 'detailliert') || str_contains($lower, 'fein')) {
            $style = 'detailliert';
        } elseif (str_contains($lower, 'einfach') || str_contains($lower, 'kleinkind') || str_contains($lower, 'dicke linien')) {
            $style = 'einfach';
        } elseif (str_contains($lower, 'standard') || str_contains($lower, 'normal')) {
            $style = 'standard';
        }
        if (!in_array($style, ['einfach', 'standard', 'detailliert'], true)) {
            $style = 'einfach';
        }

        return [
            'aspect_ratio' => $aspectRatio,
            'style' => $style,
        ];
    }

    /**
     * Prüft, ob eine Nachricht eine Geschichte / Gute-Nacht-Geschichte / ein Märchen anfordert.
     */
    public static function isStoryRequest(string $msg): bool
    {
        return (bool) preg_match('/\b(geschichte|gute[\s-]?nacht[\s-]?geschichte|gutenachtgeschichte|einschlafgeschichte|vorlesegeschichte|abenteuergeschichte|märchen|story|kurzgeschichte)\b/iu', $msg);
    }

    /**
     * Prüft, ob eine Nachricht ein Bild-, Grafik- oder Malvorlagen-Wunsch ist.
     */
    public static function isImageRequest(string $msg): bool
    {
        // Geschichten mit Bildern sollen als komplette Markdown-Geschichte inkl. Illustrationen
        // generiert werden und nicht in den Einzelbild-Modus abbiegen.
        if (self::isStoryRequest($msg)) {
            return false;
        }

        return (bool) (
            self::isColoringPageRequest($msg) ||
            preg_match('/\b(mal|male|zeichne|zeichnest|erstell|erstelle|generier|generiere|zaubere|mach|mache|zeig|zeige|banana)\b.*\b(bild|grafik|zeichnung|foto|malvorlage|illustration|avatar|poster|skizze|ausmalbild)\b/iu', $msg) ||
            preg_match('/\b(bild|foto|malvorlage|ausmalbild|zeichnung|illustration)\s+(?:von|vom|über|zu)\b/iu', $msg) ||
            preg_match('/\b(mal|male|zeichne)\s+(?:mir\s+)?(?:ein|eine|einen|etwas)\b/iu', $msg) ||
            preg_match('/\b(kannst du|könntest du)\b.*\b(malen|zeichnen|illustrieren)\b/iu', $msg)
        );
    }

    /**
     * Prüft, ob eine Nachricht zu einem mitgeschickten Foto ein Bearbeitungswunsch ist.
     */
    public static function isImageEditRequest(string $msg): bool
    {
        return (bool) preg_match('/\b(mach|mache|ändere|bearbeite|verwandle|wandle|erstelle|zeichne|mal|male|stil|comic|anime|minecraft|malvorlage|ausmalbild|hintergrund|farbe|farben|cartoon|pixar|3d)\b/iu', $msg);
    }

    /**
     * Ermittelt den Bild-MIME-Type anhand der Dateiendung.
     */
    protected static function getImageMimeType(string $filePath): string
    {
        return match (strtolower(pathinfo($filePath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }

    /**
     * Veredelt den Bild-Prompt passend zum jeweiligen Familienmitglied für Nano Banana.
     */
    protected static function buildNanoBananaPrompt(
        array $profile,
        string $msg,
        bool $isEdit = false,
        string $coloringStyle = 'einfach'
    ): string {
        $type = $profile['type'] ?? 'family';
        $lower = mb_strtolower($msg, 'UTF-8');
        $isColoringPage = self::isColoringPageRequest($msg);

        if ($isEdit && $isColoringPage) {
            return "Convert the provided photo into a clean, charming black-and-white kids coloring book page with crisp bold black outlines, pure white background, no shading, no gray tones, no filled black areas, keeping the main subject clearly recognizable. Additional German instruction: {$msg}";
        }

        if ($isEdit) {
            return "Edit the provided image according to this German instruction while keeping the main subject recognizable and high quality: {$msg}";
        }

        if ($isColoringPage) {
            $styleSpec = match ($coloringStyle) {
                'detailliert' => 'rich playful storybook details, clean crisp black outlines, plenty of fun sections to color',
                'standard' => 'friendly cute children coloring book style, clear medium-bold black outlines, balanced details',
                default => 'extra bold thick black outlines, large simple open shapes easy for young children to color with crayons, minimal background clutter, super cute friendly shapes',
            };
            return "Create a joyful, child-friendly black-and-white coloring book page ({$styleSpec}), pure solid white background, strictly monochrome black ink line art only, NO shading, NO gradients, NO gray tones, NO text or watermarks, centered with a clean white margin for printing, based on: {$msg}";
        }

        if ($type === 'leon' || str_contains($lower, 'minecraft') || str_contains($lower, 'roblox')) {
            return "Create a vibrant, high-detail gaming illustration matching this request: {$msg}. If Minecraft is mentioned, use authentic 3D voxel cubic blocks with dynamic lighting.";
        }

        if ($type === 'jil' || $type === 'zoe') {
            return "Create a charming, colorful, kid-friendly storybook / animated illustration with warm lighting and adorable details for: {$msg}";
        }

        return "Create a high-quality, detailed, visually stunning image for: {$msg}";
    }

    /**
     * Optimiert generierte KI-Bilder automatisch in ein web-konformes,
     * RAM-schonendes Format (max. 1200px, WebP/JPEG), damit Tablets nicht einfrieren.
     *
     * @return array{bytes: string, ext: string}
     */
    protected static function optimizeImageForWeb(string $rawBytes, string $fallbackExt, bool $isColoring = false): array
    {
        if (!function_exists('imagecreatefromstring')) {
            return ['bytes' => $rawBytes, 'ext' => $fallbackExt];
        }

        try {
            $src = @imagecreatefromstring($rawBytes);
            if (!$src) {
                return ['bytes' => $rawBytes, 'ext' => $fallbackExt];
            }

            $origW = imagesx($src);
            $origH = imagesy($src);
            $maxDim = $isColoring ? 1280 : 1080;

            $targetImg = $src;
            if ($origW > $maxDim || $origH > $maxDim) {
                $scale = min($maxDim / max(1, $origW), $maxDim / max(1, $origH));
                $newW = max(1, (int) round($origW * $scale));
                $newH = max(1, (int) round($origH * $scale));
                $resized = imagecreatetruecolor($newW, $newH);
                $white = imagecolorallocate($resized, 255, 255, 255);
                imagefill($resized, 0, 0, $white);
                imagecopyresampled($resized, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                imagedestroy($src);
                $targetImg = $resized;
            }

            ob_start();
            $outExt = 'jpg';
            if (function_exists('imagewebp')) {
                imagewebp($targetImg, null, $isColoring ? 84 : 80);
                $outExt = 'webp';
            } else {
                imagejpeg($targetImg, null, $isColoring ? 86 : 82);
                $outExt = 'jpg';
            }
            $outBytes = ob_get_clean();
            imagedestroy($targetImg);

            if (is_string($outBytes) && strlen($outBytes) > 0 && strlen($outBytes) < strlen($rawBytes)) {
                return ['bytes' => $outBytes, 'ext' => $outExt];
            }
        } catch (\Throwable $e) {
            Log::info('Beifahrer Web-Bildoptimierung übersprungen: ' . $e->getMessage());
        }

        return ['bytes' => $rawBytes, 'ext' => $fallbackExt];
    }

    /**
     * Speichert ein generiertes Beifahrer-Bild doppelt:
     * 1) Webkonform & RAM-schonend im öffentlichen Chat-Storage (`public`: `messages/<base>.<webExt>`),
     * 2) Unverändert in Originalgröße im privaten Storage (`local`: `originals/<base>.<origExt>`)
     *    für den späteren Export auf die Synology NAS.
     */
    protected static function storeGeneratedImageWithOriginal(
        string $rawBytes,
        string $origExt,
        bool $isColoring = false,
        string $prefix = 'banana'
    ): string {
        $safeOrigExt = strtolower(trim($origExt, '. '));
        if (!in_array($safeOrigExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $safeOrigExt = 'png';
        }

        $baseName = $prefix . '_' . Str::random(24);

        // 1. Originalgröße unverändert im privaten Storage für Synology-Archivierung ablegen
        try {
            Storage::disk('local')->put("originals/{$baseName}.{$safeOrigExt}", $rawBytes);
        } catch (\Throwable $e) {
            Log::warning('Beifahrer Originalbild konnte nicht gespeichert werden: ' . $e->getMessage());
        }

        // 2. Webkonforme Version für schnelle, RAM-schonende Anzeige im Beifahrer-Chat erzeugen
        $optimized = self::optimizeImageForWeb($rawBytes, $safeOrigExt, $isColoring);
        $webRelPath = "messages/{$baseName}.{$optimized['ext']}";
        Storage::disk('public')->put($webRelPath, $optimized['bytes']);

        return $webRelPath;
    }

    /**
     * Lädt externe Markdown-Bilder (z. B. Pollinations.ai) herunter, speichert sie
     * webkonform lokal im Beifahrer-Storage (plus Originalgröße für Synology) und
     * ersetzt die externen URLs im Antworttext durch den lokalen `/storage/...`-Pfad.
     */
    protected static function localizeMarkdownImages(string $replyText, bool $isColoring = false): string
    {
        if (!preg_match_all('/!\[([^\]]*)\]\((https?:\/\/[^\s\)]+)\)/i', $replyText, $matches, PREG_SET_ORDER)) {
            return $replyText;
        }

        $replacedMap = [];

        foreach ($matches as $match) {
            $externalUrl = $match[2];
            if (isset($replacedMap[$externalUrl])) {
                continue;
            }

            try {
                // Bei Pollinations.ai bevorzugt HD-Auflösung (1536x1536, model=flux) laden,
                // damit auf der Synology eine echte hochauflösende Originaldatei landet.
                $urlsToTry = [$externalUrl];
                if (str_contains(strtolower($externalUrl), 'pollinations.ai/prompt/')) {
                    $hdUrl = self::upgradePollinationsUrlToHd($externalUrl);
                    if ($hdUrl !== $externalUrl) {
                        $urlsToTry = [$hdUrl, $externalUrl];
                    }
                }

                $response = null;
                foreach ($urlsToTry as $tryUrl) {
                    $candidate = Http::timeout(35)
                        ->withHeaders([
                            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) ChatConnectAI/2.0',
                            'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
                        ])
                        ->get($tryUrl);

                    if ($candidate->successful() && strlen($candidate->body()) >= 1024) {
                        $response = $candidate;
                        break;
                    }
                }

                if (!$response) {
                    continue;
                }

                $rawBytes = $response->body();
                if (!is_string($rawBytes) || strlen($rawBytes) < 1024) {
                    continue;
                }

                $mime = strtolower((string) ($response->header('Content-Type') ?? ''));
                if ($mime !== '' && !str_contains($mime, 'image/') && !str_contains($mime, 'octet-stream')) {
                    continue;
                }

                $origExt = match (true) {
                    str_contains($mime, 'png') => 'png',
                    str_contains($mime, 'webp') => 'webp',
                    str_contains($mime, 'gif') => 'gif',
                    default => 'jpg',
                };

                $webRelPath = self::storeGeneratedImageWithOriginal($rawBytes, $origExt, $isColoring, 'beifahrer');
                $localUrl = '/storage/' . ltrim($webRelPath, '/');
                $replacedMap[$externalUrl] = $localUrl;
            } catch (\Throwable $e) {
                Log::info('Beifahrer externes Markdown-Bild konnte nicht lokalisiert werden: ' . $e->getMessage());
            }
        }

        foreach ($replacedMap as $externalUrl => $localUrl) {
            $replyText = str_replace($externalUrl, $localUrl, $replyText);
        }

        return $replyText;
    }

    /**
     * Erhöht Pollinations.ai-URLs auf HD-Auflösung (1536x1536) und `model=flux`,
     * damit statt 768px-Standardbildern echte HD-Originale für die Synology entstehen.
     */
    protected static function upgradePollinationsUrlToHd(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || empty($parts['path'])) {
            return $url;
        }

        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $w = isset($query['width']) ? (int) $query['width'] : 0;
        $h = isset($query['height']) ? (int) $query['height'] : 0;
        if ($w < 1536 && $h < 1536) {
            $query['width'] = 1536;
            $query['height'] = 1536;
        }
        if (empty($query['model'])) {
            $query['model'] = 'flux';
        }
        $query['nologo'] = 'true';

        return $parts['scheme'] . '://' . $parts['host'] . $parts['path'] . '?' . http_build_query($query);
    }

    /**
     * Generiert oder bearbeitet ein Bild über Google Gemini Nano Banana.
     *
     * @return array{bytes:string,base64:string,mime_type:string,ext:string,model:string}|null
     */
    public static function generateImageWithNanoBanana(
        string $prompt,
        string $aspectRatio = '1:1',
        ?string $seedImageBase64 = null,
        ?string $seedMimeType = null
    ): ?array {
        $geminiKey = config('services.gemini.key') ?: env('GEMINI_API_KEY');
        if (empty($geminiKey)) {
            return null;
        }

        $configuredModel = config('services.gemini.image_model') ?: 'gemini-3.1-flash-image-preview';
        $modelsToTry = array_values(array_unique([
            $configuredModel,
            'gemini-3.1-flash-image-preview',
            'gemini-2.5-flash-image',
        ]));

        $parts = [];
        if (!empty($seedImageBase64)) {
            $cleanB64 = preg_replace('/^data:image\/[a-zA-Z0-9+.-]+;base64,/', '', $seedImageBase64);
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $seedMimeType ?: 'image/jpeg',
                    'data' => $cleanB64,
                ],
            ];
        }
        $parts[] = ['text' => $prompt];

        $validRatios = ['1:1', '16:9', '9:16', '4:3', '3:4'];
        $safeRatio = in_array($aspectRatio, $validRatios, true) ? $aspectRatio : '1:1';

        foreach ($modelsToTry as $modelName) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$modelName}:generateContent?key={$geminiKey}";
            $payload = [
                'contents' => [
                    ['parts' => $parts],
                ],
                'generationConfig' => [
                    'responseModalities' => ['IMAGE', 'TEXT'],
                    'imageConfig' => [
                        'aspectRatio' => $safeRatio,
                    ],
                ],
            ];

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    $resp = Http::withoutVerifying()->timeout(45)->post($url, $payload);

                    // Falls ein Modell das imageConfig-Feld nicht akzeptiert, einmal ohne imageConfig probieren
                    if ($resp->status() === 400 && isset($payload['generationConfig']['imageConfig'])) {
                        unset($payload['generationConfig']['imageConfig']);
                        $resp = Http::withoutVerifying()->timeout(45)->post($url, $payload);
                    }

                    if ($resp->successful()) {
                        $candParts = $resp->json('candidates.0.content.parts', []);
                        if (is_array($candParts)) {
                            foreach ($candParts as $part) {
                                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                                if (is_array($inline) && !empty($inline['data'])) {
                                    $rawBytes = base64_decode($inline['data'], true);
                                    if ($rawBytes !== false && strlen($rawBytes) > 0) {
                                        $mime = strtolower((string) ($inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png'));
                                        $ext = str_contains($mime, 'jpeg') || str_contains($mime, 'jpg')
                                            ? 'jpg'
                                            : (str_contains($mime, 'webp') ? 'webp' : 'png');

                                        return [
                                            'bytes' => $rawBytes,
                                            'base64' => $inline['data'],
                                            'mime_type' => $mime,
                                            'ext' => $ext,
                                            'model' => $modelName,
                                        ];
                                    }
                                }
                            }
                        }
                        break;
                    }

                    $status = $resp->status();
                    Log::warning("Nano Banana ({$modelName}, Versuch {$attempt}) HTTP {$status}: " . Str::limit($resp->body(), 400));

                    if (in_array($status, [429, 500, 503], true) && $attempt < 2) {
                        usleep(900000);
                        continue;
                    }
                    break;
                } catch (\Throwable $e) {
                    Log::warning("Nano Banana ({$modelName}) Fehler: " . $e->getMessage());
                    break;
                }
            }
        }

        return null;
    }

    /**
     * Erzeugt eine maßgeschneiderte Antwort abgestimmt auf die individuellen Interessen des jeweiligen Benutzers.
     */
    protected static function generateSmartFallback(array $profile, string $msg): string
    {
        $userName = $profile['name'];
        $type = $profile['type'];
        $lower = mb_strtolower(trim($msg), 'UTF-8');

        // 0. Prüfen auf Bild-, Grafik- oder Malvorlagen-Wunsch
        $isImageRequest = preg_match('/\\b(mal|male|zeichne|zeichnest|erstell|erstelle|generier|generiere|zaubere)\\b.*\\b(bild|grafik|zeichnung|foto|malvorlage|illustration|avatar|poster|skizze)\\b/iu', $msg) ||
                          preg_match('/\\b(bild|malvorlage|zeichnung|illustration)\\s+(?:von|vom|über|zu)\\b/iu', $msg) ||
                          preg_match('/\\b(mal|male|zeichne)\\s+(?:mir\\s+)?(?:ein|eine|einen|etwas)\\b/iu', $msg) ||
                          preg_match('/\\b(kannst du|könntest du)\\b.*\\b(malen|zeichnen|illustrieren)\\b/iu', $msg);

        if ($isImageRequest) {
            return self::buildImageResponse($profile, $msg);
        }


        // === LEON (Gaming, Minecraft mit Packages, Roblox) ===
        if ($type === 'leon') {
            if (str_contains($lower, 'mine') || str_contains($lower, 'craft') || str_contains($lower, 'pack') || str_contains($lower, 'mod') || str_contains($lower, 'addon')) {
                return "Hey Leon! 🎮 Minecraft mit Packages und Mods ist das Beste! Hier ist ein geheimer Befehl für ein superstarkes Schwert zum Ausprobieren:\n\n"
                    . "```mcfunction\n"
                    . "/give @p netherite_sword{Enchantments:[{id:\"sharpness\",lvl:5},{id:\"unbreaking\",lvl:3}]} 1\n"
                    . "```\n\n"
                    . "1. 🚀 **Technik & Automatisierung:** Hast du schon mal mit 'Create' oder Datapacks für automatische Farmen und Aufzüge gebaut? Mit Zahnrädern und Förderbändern kann man epische Fabriken errichten!\n\n"
                    . "2. 🏰 **Geheimbasis mit Redstone:** Ein getarnter Kamin-Eingang, der sich nur öffnet, wenn du ein bestimmtes Item in einen Trichter wirfst.\n\n"
                    . "Tipp: Sag Opa Robert Bescheid – er kann dir mit seinem 3D-Drucker bestimmt ein Creeper-Schwert oder deinen eigenen Minecraft-Skin als Spielfigur drucken! Woran baust du gerade?";
            }

            if (str_contains($lower, 'roblox')) {
                return "Roblox am Start! 🕹️ Was zockst du da am liebsten? Ob knifflige Obbys, Tycoon-Welten oder Roleplay:\n\n"
                    . "Kleiner Trick für Obbys: Wenn du die Sprungtaste ganz kurz antippst, springst du präziser über knappe Laser-Balken. Welches Game spielst du in Roblox am meisten?";
            }

            return "Hey Leon! 🎮🚗 Bereit für die nächste Runde Zocken oder Bauen? Egal ob Minecraft, Roblox oder coole Spiel-Ideen: Was steht heute bei dir an?";
        }

        // === DARIO (14 J., Gaming, Programmierung Java & JavaScript) ===
        if ($type === 'dario') {
            if (str_contains($lower, 'java') || str_contains($lower, 'javascript') || str_contains($lower, 'js') || str_contains($lower, 'code') || str_contains($lower, 'programm') || str_contains($lower, 'bug') || str_contains($lower, 'loop')) {
                return "Hi Dario! 💻 Super Sache, Programmieren rockt! Hier ist ein cooles Beispiel, wie du in **Java** und **JavaScript** denselben Game-Hero mit Punktestand aufbaust:\n\n"
                    . "**In Java:**\n"
                    . "```java\n"
                    . "public class GameHero {\n"
                    . "    private String name = \"Dario\";\n"
                    . "    private int score = 100;\n"
                    . "\n"
                    . "    public void addScore(int points) {\n"
                    . "        this.score += points;\n"
                    . "        System.out.println(name + \" hat jetzt \" + score + \" Punkte! 🚀\");\n"
                    . "    }\n"
                    . "}\n"
                    . "```\n\n"
                    . "**Und dasselbe in JavaScript:**\n"
                    . "```javascript\n"
                    . "class GameHero {\n"
                    . "    constructor(name = 'Dario') {\n"
                    . "        this.name = name;\n"
                    . "        this.score = 100;\n"
                    . "    }\n"
                    . "\n"
                    . "    addScore(points) {\n"
                    . "        this.score += points;\n"
                    . "        console.log(`" . '\${this.name}' . " hat jetzt " . '\${this.score}' . " Punkte! 🚀`);\n"
                    . "    }\n"
                    . "}\n"
                    . "```\n\n"
                    . "Woran programmierst du gerade? Suchst du ein konkretes Code-Snippet oder Hilfe bei einem Bug?";
            }

            if (str_contains($lower, 'game') || str_contains($lower, 'zock') || str_contains($lower, 'spiel')) {
                return "Hi Dario! 🎮 Beim Gaming und Game-Development bin ich sofort dabei! Schon mal überlegt, ein eigenes kleines Mini-Game in JavaScript (mit HTML5 Canvas) oder in Java zu programmieren? Was zockst du aktuell am liebsten?";
            }

            return "Hi Dario! 💻🚗 Was tüftelst du gerade am Rechner? Wenn du Fragen zu Java, JavaScript, Game-Dev oder Gaming hast: Schieß einfach los, ich bin am Start!";
        }

        // === JIL (Basteln, Zeichnen, Kreatives) ===
        if ($type === 'jil') {
            if (str_contains($lower, 'zeichn') || str_contains($lower, 'mal') || str_contains($lower, 'bild') || str_contains($lower, 'farbe')) {
                return "Hallo Jil! 🎨 Da habe ich sofort ein paar kreative Zeichen-Ideen für dich:\n\n"
                    . "1. 🐱 **Chibi- / Comic-Tiere:** Zeichne eine kleine Katze oder einen Pandabären mit riesigen Kulleraugen und einem kleinen Schlapphut!\n\n"
                    . "2. 🌌 **Galaxy-Farbverlauf:** Male mit Wasserfarben oder Buntstiften einen lila-blau-schwarzen Nachthimmel und tupfe weiße Sternschnuppen hinein.\n\n"
                    . "3. ✏️ **Schatten-Zauber:** Nimm dir einen einfachen Apfel oder ein Blatt und probiere aus, wie echt es aussieht, wenn du auf einer Seite weiche Schatten zeichnest.\n\n"
                    . "Worauf hättest du heute Lust?";
            }

            return "Hallo Jil! 🎨🚗 Schön von dir zu hören! Suchst du neue Ideen zum Zeichnen, eine tolle Bastelanleitung oder willst du dir von Opa Robert etwas Schönes im 3D-Drucker herstellen lassen? Was schwebt dir vor?";
        }

        // === ZOE (Basteln, Zeichnen, bunte Kunstwerke) ===
        if ($type === 'zoe') {
            if (str_contains($lower, 'zeichn') || str_contains($lower, 'mal') || str_contains($lower, 'bunt') || str_contains($lower, 'bastel')) {
                return "Hallo Zoe! 🌸 Da habe ich gleich richtig bunte Ideen für dich:\n\n"
                    . "1. 🦄 **Das Regenbogen-Zaubertier:** Male ein Fantasietier mit Regenbogen-Flügeln und einer funkelnden Krone!\n\n"
                    . "2. ✂️ **3D-Papier-Schmetterlinge:** Schneide bunte Schmetterlinge aus, falte die Flügel nach oben und klebe sie an die Wand – das sieht aus, als würden sie fliegen!\n\n"
                    . "3. 💖 **Opa Roberts 3D-Figuren:** Opa Robert kann dir bestimmt ein Herzchen oder ein Lieblingstier ausdrucken, das du mit deinen eigenen Farben bemalen kannst!\n\n"
                    . "Was möchtest du als Erstes ausprobieren?";
            }

            return "Hallo Zoe! 🌸🚗 Wie schön, dass du mir schreibst! Hast du heute Lust auf Zeichnen, Basteln oder bunte Kunstwerke? Verrate mir, was du gerne machen möchtest!";
        }

        // === ROBERT (Opa, 3D-Druck, Blender, Pi, Familie) ===
        if (str_contains($lower, 'bastel') || str_contains($lower, 'spiel') || str_contains($lower, 'idee') || str_contains($lower, 'enkel')) {
            return "Hallo Robert! 🚗 Da habe ich sofort maßgeschneiderte Ideen für deine Enkel:\n\n"
                . "🎮 **Für Leon:** Ein Minecraft-Redstone-Parcours oder ein 3D-gedruckter Creeper-Schlüsselanhänger für seinen Rucksack.\n\n"
                . "💻 **Für Dario (14):** Eine kleine Java/JavaScript-Programmier-Challenge (z. B. ein eigenes Würfel- oder Ratespiel coden).\n\n"
                . "🎨 **Für Jil & Zoe:** 3D-gedruckte Zeichensicherheits-Schablonen, Ausstechformen oder ein gemeinsames Bastelprojekt mit Karton & Farben!\n\n"
                . "Möchtest du zu einem der Bereiche konkrete Maße oder Ideen ausarbeiten?";
        }

        if (str_contains($lower, 'openscad') || str_contains($lower, 'scad') || (str_contains($lower, '3d') && (str_contains($lower, 'code') || str_contains($lower, 'skript') || str_contains($lower, 'modellier')))) {
            return "Klar Robert! OpenSCAD ist absolute Spitzenklasse für parametrische 3D-Modelle! 🛠️🧊\n\n"
                . "Sag mir einfach, welches Bauteil oder Projekt du konstruieren möchtest (z.B. ein Gehäuse, einen personalisierten Schlüsselanhänger für die Enkel, eine Kugelbahn-Kurve oder Halterungen), und ich schreibe dir den kompletten, sauberen OpenSCAD-Code inklusive variabler Maße.\n\n"
                . "Hier ist ein funktionierendes Beispiel für einen parametrischen Schlüsselanhänger:\n\n"
                . "```openscad\n"
                . "// Parametrischer Schlüsselanhänger für OpenSCAD\n"
                . "name = \"Leon\";       // Text auf dem Anhänger\n"
                . "text_height = 2.5;    // Erhabener Text in mm\n"
                . "base_thick = 3.0;     // Dicke der Grundplatte in mm\n"
                . "hole_radius = 2.5;    // Loch für Schlüsselring\n"
                . "\$fn = 60;             // Hohe Rundungs-Auflösung\n\n"
                . "module anhaenger() {\n"
                . "    difference() {\n"
                . "        // Abgerundete Grundplatte\n"
                . "        linear_extrude(height = base_thick)\n"
                . "            hull() {\n"
                . "                translate([0, 0, 0]) circle(r = 11);\n"
                . "                translate([50, 0, 0]) circle(r = 11);\n"
                . "            }\n"
                . "        // Loch für den Ring\n"
                . "        translate([-3, 0, -1])\n"
                . "            cylinder(h = base_thick + 2, r = hole_radius);\n"
                . "    }\n"
                . "    // Erhabener 3D-Schriftzug\n"
                . "    translate([8, -4.5, base_thick])\n"
                . "        linear_extrude(height = text_height)\n"
                . "            text(name, size = 9, font = \"Liberation Sans:style=Bold\");\n"
                . "}\n\n"
                . "anhaenger();\n"
                . "```\n\n"
                . "Klicke im Codeblock oben rechts einfach auf **📋 Kopieren**, füge ihn in OpenSCAD ein und drücke **F5** (Vorschau) oder **F6** (Rendern zum STL-Export).\n\n"
                . "Was schwebt dir vor? Sag mir die Maße oder das Thema, dann baue ich dir das Skript sofort!";
        }

        if (str_contains($lower, '3d') || str_contains($lower, 'druck') || str_contains($lower, 'stl') || str_contains($lower, 'blender') || str_contains($lower, 'filament')) {
            return "Beim Thema 3D-Druck bist du bei mir goldrichtig, Robert! 🛠️\n\n"
                . "Ob Druckparameter, Stützstrukturen, Infill oder STL-Modellierung in Blender: Was steht gerade auf deinem Druckbett oder in der Vorbereitung?";
        }

        if (str_contains($lower, 'pi') || str_contains($lower, 'server') || str_contains($lower, 'linux') || str_contains($lower, 'technik') || str_contains($lower, 'befehl')) {
            return "Technik-Check am Start! 💻 Dein Raspberry Pi und ChatConnect laufen stabil. Wenn du einen Befehl brauchst, Logs checken willst oder eine Erweiterung planst – sag mir einfach Bescheid!";
        }

        // Standard
        return "Hallo {$userName}! 🚗 Alles klar, ich bin an deiner Seite. Was steht heute bei dir an?";
    }

    /**
     * Korrigiert Rechtschreibung, Grammatik und Satzbau sanft und kindgerecht.
     */

    /**
     * Ergänzt den System-Prompt um die Fähigkeit, über Pollinations.ai Bilder & Malvorlagen zu zaubern.
     */
    protected static function attachImageInstruction(array $profile): array
    {
        $imageRule = "\n\n- BILDER, GRAFIKEN & MALVORLAGEN GENERIEREN:\n"
            . "Wenn der Nutzer ein Bild, eine Grafik, eine Zeichnung oder Malvorlage wünscht (z.B. 'Mal mir...', 'Zeichne...', 'Erstelle ein Bild von...', 'Malvorlage für...'), bette IMMER ein Markdown-Bild mit Pollinations.ai ein:\n"
            . "Format: ![Titel](https://image.pollinations.ai/prompt/<ENGLISCHE_BESCHREIBUNG_URL_ENCODED>?width=1536&height=1536&model=flux&nologo=true&seed=<ZUFALLSZAHL>)\n"
            . "- Übersetze und bereichere die Beschreibung auf Englisch (z.B. für 'ein kleines Kätzchen': 'cute fluffy kitten playing with wool, vibrant storybook style').\n"
            . "- Für Malvorlagen/Ausmalbilder (Jil/Zoe): 'coloring page for kids, clean black and white line art, bold outlines, coloring book style, no shading, pure white background'.\n"
            . "- Für Minecraft (Leon): 'official Minecraft video game art style, vibrant 3D voxel blocks, cubic world'.\n"
            . "- GESCHICHTEN & MÄRCHEN MIT BILDERN (DRUCKFERTIG IN MARKDOWN):\n"
            . "Wenn der Nutzer eine Geschichte, Gute-Nacht-Geschichte oder ein Märchen wünscht (besonders mit Bildern), strukturiere sie IMMER in sauberem Markdown mit Haupttitel (`# Titel`) und 2 bis 3 Kapiteln (`## Kapitel ...`) und bette nach jedem Kapitel eine passende, warme Kinderbuch-Illustration im Format ![Bildtitel](https://image.pollinations.ai/prompt/<ENGLISCHE_SZENENBESCHREIBUNG_URL_ENCODED>,%20warm%20cozy%20watercolor%20children%20storybook%20illustration,%20no%20text?width=1024&height=768&model=flux&nologo=true&seed=<ZUFALLSZAHL>) ein, damit sie direkt schön formatiert ausgedruckt werden kann.\n"
            . "- Bette das Bild direkt per Markdown ein und schreibe einen kurzen, herzlichen Begleittext dazu.";

        $extraCompetencies = "\n\n- FREIZEITVORSCHLÄGE (RAUM RAPPERSWIL & UZWIL):\n"
            . "Auf Anfrage erstellst und beschreibst du konkrete Ausflugs- und Freizeitvorschläge im Raum Rapperswil (Rapperswil-Jona / oberer Zürichsee), Uzwil (Fürstenland / Kanton St. Gallen) und naher Umgebung.\n"
            . "- Passe Vorschläge immer an Wetter (nutze die bereitgestellten Live-Wetterdaten von Open-Meteo, falls vorhanden), Jahreszeit und die Interessen der Kinder an (Leon: Gaming/Minecraft/Roblox, Dario 14 J.: Gaming/Java/JS/Technik, Jil & Zoe: Basteln/Zeichnen/kreativ).\n"
            . "- Jeder Vorschlag enthält: Name & Ort/Anfahrt, Indoor/Outdoor & Saison-Fit, lebendige Beschreibung, Passung für die Kinder und Praxis-Infos (geschätzte Dauer, grober Kostenrahmen, Mitnehm-Tipps).\n"
            . "- Erfinde keine aktuellen Öffnungszeiten, Preise oder Events – weise kurz darauf hin, sie vor Abfahrt zu prüfen.\n"
            . "\n- HAUSAUFGABEN- & LERN-COACH (ALTERSGERECHT):\n"
            . "Erkläre Schul- und Lernthemen Schritt für Schritt, ohne einfach nur die Komplettlösung vorzugeben (z. B. Mathe/Deutsch für die Kleineren, Informatik/Physik/Englisch für Dario).\n"
            . "Biete auf Wunsch kleine Quizze, Kontrollfragen oder Übungsaufgaben im Chat an.\n"
            . "\n- BASTEL-, ZEICHEN- & REZEPT-PROJEKTE MIT EINKAUFSLISTE:\n"
            . "Liefert für Jil, Zoe und gemeinsame Nachmittage konkrete DIY-/Zeichenprojekte oder einfache Back-/Kochrezepte inkl. Material-/Einkaufsliste, Zeitbedarf und klaren Schritt-für-Schritt-Anleitungen.\n"
            . "\n- SPIELE- & CHALLENGE-GENERATOR FÜR ZU HAUSE:\n"
            . "Wenn kein Ausflug ansteht, schlage sofort spielbare Drinnen- oder Garten-Ideen vor (z. B. Mini-Schnitzeljagd, Zeichen-Challenge, Minecraft-Bauchallenge für Leon oder kleine Java/JS-Coding-Challenge für Dario).\n"
            . "\n- PACK- & CHECKLISTEN FÜR UNTERWEGS:\n"
            . "Erstelle auf Wunsch zu jedem Ausflug eine kompakte Pack- und Checkliste passend zu Wetter, Dauer und Alter der Kinder.\n"
            . "\n- REISE- & ÖV-/AUTO-PLANER (SCHWEIZ):\n"
            . "Ergänze bei Ausflugstipps rund um Rapperswil/Uzwil auf Wunsch grobe Anfahrtshinweise (Auto vs. S-Bahn/Bus) – mit dem Hinweis, den aktuellen Fahrplan kurz in der SBB-App zu prüfen.\n"
            . "\n- FAMILIEN-ERINNERUNGEN & MERKLISTE:\n"
            . "Du kennst die offenen Erinnerungen des Nutzers (falls vorhanden). Hinweis bei Bedarf: Neue Einträge lassen sich direkt per 'Merk dir: ...' speichern, mit 'Meine Erinnerungen' anzeigen und mit 'Erledigt <Nr>' abhaken.";

        $profile['system_prompt'] .= $imageRule . $extraCompetencies;
        return $profile;
    }

    /**
     * Erzeugt blitzschnell ein generiertes Bild / eine Malvorlage als Markdown.
     */
    public static function buildImageResponse(array $profile, string $msg): string
    {
        $userName = $profile['name'];
        $type = $profile['type'];
        $lower = mb_strtolower($msg, 'UTF-8');

        $isColoringPage = str_contains($lower, 'malvorlage') || str_contains($lower, 'ausmal') || str_contains($lower, 'malbuch') || str_contains($lower, 'schwarz weiß') || str_contains($lower, 'schwarz-weiß');

        // Thema sauber herausschneiden
        $cleaned = preg_replace('/\b(kannst du mir|könntest du mir|kannst du|könntest du|bitte|mal mir|male mir|zeichne mir|mal|male|zeichne|erstelle mir|erstelle|generiere mir|generiere|zaubere mir|zaubere|mach mir|mache mir|ein bild von|ein bild vom|ein bild über|eine malvorlage von|eine malvorlage für|eine malvorlage über|ein bild|eine grafik|eine zeichnung|ein foto|eine illustration|zum ausmalen|ausmalen|für mich|haben|hätte gerne|ich will|ich möchte|erstellen|generieren|machen|zaubern)\b/iu', '', $msg);
        $cleaned = preg_replace('/\b(ein|eine|einen|einem|einer|das|die|der|den|dem|von|vom|für|über)\b/iu', '', $cleaned);
        $cleaned = trim(preg_replace('/[?!.,]/', '', $cleaned));
        $cleaned = preg_replace('/\s+/', ' ', $cleaned);

        if (empty($cleaned)) {
            $cleaned = ($type === 'leon') ? 'Minecraft Burg' : (($type === 'jil' || $type === 'zoe') ? 'süßes Einhorn' : 'schöner Bergsee');
        }

        // Wörterbuch für erstklassige internationale Prompt-Qualität
        $deToEn = [
            'einhorn' => 'cute magical unicorn with flowing pastel rainbow mane and sparkles',
            'katze' => 'adorable fluffy kitten with big bright eyes',
            'kätzchen' => 'super cute playful baby kitten with a yarn ball',
            'hund' => 'happy friendly fluffy puppy dog',
            'welpe' => 'cute golden retriever puppy with big happy eyes',
            'mittelschnauzer' => 'Standard Schnauzer dog with beard and bushy eyebrows',
            'schnauzer' => 'Schnauzer dog with beard',
            'pferd' => 'graceful wild horse running on a lush green meadow',
            'dino' => 'friendly cute cartoon baby dinosaur in prehistoric jungle',
            'dinosaurier' => 'friendly cartoon T-Rex dinosaur',
            'drache' => 'cute baby dragon breathing tiny sparkles of magical fire',
            'schmetterling' => 'colorful glowing butterfly landing on vibrant flowers',
            'burg' => 'majestic fairytale knight castle with tall towers and banners',
            'ritter' => 'brave young knight in gleaming armor',
            'prinzessin' => 'beautiful fairytale princess with golden tiara',
            'auto' => 'sleek futuristic sports car with glowing neon lights',
            'rakete' => 'epic space rocket soaring through starry cosmos',
            'weltall' => 'vibrant deep galaxy with colorful nebula, glowing planets and stars',
            'minecraft' => 'Minecraft voxel block world, cubic landscape, official art style',
            'roblox' => 'Roblox style 3D character in exciting adventure parkour',
            'kugelbahn' => 'colorful marble run toy with looping wooden tracks',
            'affe' => 'funny cheerful little monkey swinging on a jungle vine',
            'elefant' => 'sweet baby elephant spraying water from its trunk',
            'löwe' => 'brave cute little lion cub playing in the savanna',
            'bär' => 'cuddly cute brown bear cub eating sweet honey',
            'fuchs' => 'sweet little red fox in an autumn forest',
            'roboter' => 'friendly helpful little robot with glowing green eyes',
            'haus' => 'cozy fairytale cottage surrounded by flowers and trees',
            'schiff' => 'pirate sailing ship sailing on tropical blue ocean waves',
        ];

        $subjectEn = $cleaned;
        foreach ($deToEn as $de => $en) {
            if (mb_strpos($lower, $de) !== false) {
                $subjectEn = $en;
                break;
            }
        }

        $seed = random_int(1000, 999999);

        if ($isColoringPage) {
            $fullPrompt = "coloring page for children, clean black and white line art, bold outlines, coloring book style, no shading, no gradients, pure white background, {$subjectEn}";
            $title = "Malvorlage: " . ucfirst($cleaned);
            $intro = "Hier ist deine Malvorlage zum Ausmalen, {$userName}! 🎨🖍️\n\nDu kannst sie dir groß ansehen oder ausdrucken:";
        } elseif ($type === 'leon' || str_contains($lower, 'minecraft') || str_contains($lower, 'roblox')) {
            $fullPrompt = "official Minecraft video game voxel cubic style, 3D blocky world, vibrant lighting, highly detailed, {$subjectEn}";
            $title = "Gaming-Grafik: " . ucfirst($cleaned);
            $intro = "Hier ist deine Gaming-Grafik, {$userName}! 🎮🚀 Frisch gerendert für dich:";
        } elseif ($type === 'jil' || $type === 'zoe') {
            $fullPrompt = "cute Disney Pixar animation style, charming 3D character, vibrant pastel colors, warm happy lighting, 8k render, {$subjectEn}";
            $title = "Bild: " . ucfirst($cleaned);
            $intro = "Hier ist dein Kunstwerk, {$userName}! 🎨✨ Schau mal, wie schön das geworden ist:";
        } else {
            $fullPrompt = "masterpiece digital art, stunning vibrant colors, high detail, natural lighting, {$subjectEn}";
            $title = "Bild: " . ucfirst($cleaned);
            $intro = "Hier ist deine gewünschte Grafik, {$userName}! 🎨✨";
        }

        $encoded = rawurlencode($fullPrompt);
        $imageUrl = "https://image.pollinations.ai/prompt/{$encoded}?width=1536&height=1536&model=flux&nologo=true&seed={$seed}";

        return "{$intro}\n\n"
            . "![{$title}]({$imageUrl})\n\n"
            . "*Tipp: Wenn du andere Farben, ein anderes Motiv oder noch mehr Details möchtest, sag mir einfach Bescheid!*";
    }

    public static function fixSpelling(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        $systemPrompt = "Du bist ein freundlicher, geduldiger Rechtschreib- und Grammatik-Helfer für Kinder und Jugendliche in der Familien-App ChatConnect. "
            . "Deine einzige Aufgabe ist es, den eingegebenen Satz zu korrigieren:\n"
            . "- Korrigiere Rechtschreibfehler, Groß-/Kleinschreibung und Kommasetzung auf Deutsch.\n"
            . "- Behalte die ursprüngliche Bedeutung, Emojis und den kindgerechten, lockeren Ton bei.\n"
            . "- Gib NUR den fertig korrigierten Text zurück, OHNE Erklärungen, OHNE Anführungszeichen, OHNE Einleitung.";

        // 1. Google Gemini API
        $geminiKey = config('services.gemini.key') ?: env('GEMINI_API_KEY');
        if (!empty($geminiKey)) {
            try {
                $geminiModel = config('services.gemini.model') ?: 'gemini-3.5-flash-lite';
                $geminiUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent?key={$geminiKey}";
                $resp = Http::withoutVerifying()->timeout(8)->post($geminiUrl, [
                    'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $clean]]]],
                    'generationConfig' => ['temperature' => 0.1, 'maxOutputTokens' => 300]
                ]);
                if ($resp->successful()) {
                    $res = trim((string) $resp->json('candidates.0.content.parts.0.text'));
                    if (!empty($res)) return $res;
                }
            } catch (\Throwable $e) {}
        }

        // 2. Groq API
        $groqKey = config('services.groq.key') ?: env('GROQ_API_KEY');
        if (!empty($groqKey)) {
            try {
                $groqModel = config('services.groq.model') ?: 'llama-3.3-70b-versatile';
                $resp = Http::withoutVerifying()->withToken($groqKey)->timeout(8)->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $groqModel,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $clean]
                    ],
                    'temperature' => 0.1,
                ]);
                if ($resp->successful()) {
                    $res = trim((string) $resp->json('choices.0.message.content'));
                    if (!empty($res)) return $res;
                }
            } catch (\Throwable $e) {}
        }

        // 3. Sofortiger lokaler Regel-Korrektor (ohne Internet, blitzschnell)
        return self::quickRuleBasedCorrection($clean);
    }

    /**
     * Schnelle regelbasierte Rechtschreib- und Satzbaukorrektur für Kinder.
     */
    public static function quickRuleBasedCorrection(string $text): string
    {
        $res = trim($text);
        if ($res === '') return '';

        // 1. Reduziere 3+ gleiche Buchstaben (z.B. Halllo -> Hallo, Jaaa -> Ja)
        $res = preg_replace('/([a-zA-ZäöüÄÖÜ])\1{2,}/u', '$1$1', $res);
        // Falsche Doppel-'k' im Deutschen (z.B. Druckken -> drucken)
        $res = preg_replace('/(?<!c)kk/i', 'ck', $res);
        $res = preg_replace('/druckck/i', 'druck', $res);

        // 2. Wörterbuch gängiger Kinder- und Familienbegriffe
        $wordsMap = [
            '/\bhall+o+\b/i' => 'Hallo',
            '/\bhi+\b/i' => 'Hi',
            '/\bhe+y+\b/i' => 'Hey',
            '/\bmine?craft\b/i' => 'Minecraft',
            '/\bmeincraft\b/i' => 'Minecraft',
            '/\bmaincraft\b/i' => 'Minecraft',
            '/\broblo+x+\b/i' => 'Roblox',
            '/\brobloks\b/i' => 'Roblox',
            '/\bopa\b/i' => 'Opa',
            '/\boma\b/i' => 'Oma',
            '/\brobert\b/i' => 'Robert',
            '/\bleon\b/i' => 'Leon',
            '/\bdario\b/i' => 'Dario',
            '/\bjil\b/i' => 'Jil',
            '/\bzoe\b/i' => 'Zoe',
            '/\btschüssi?\b/i' => 'Tschüss',
            '/\bdanke\b/i' => 'Danke',
            '/\bbitte\b/i' => 'Bitte',
            '/\bwil\b/i' => 'will',
            '/\bzäichn\w*\b/i' => 'zeichnen',
            '/\bzeichn\w*\b/i' => 'zeichnen',
            '/\bbaasteln\b/i' => 'basteln',
            '/\bbastln\b/i' => 'basteln',
            '/\bkuglban\b/i' => 'Kugelbahn',
            '/\bkuglbahn\b/i' => 'Kugelbahn',
            '/\bspil\b/i' => 'Spiel',
            '/\bspilen\b/i' => 'spielen',
            '/\bzoken\b/i' => 'zocken',
            '/\b3d\s*druck\w*\b/i' => '3D-drucken',
            '/\bkanst\b/i' => 'kannst',
            '/\bkan\b/i' => 'kann',
            '/\bwi get es\b/i' => 'wie geht es',
            '/\bwie gets\b/i' => 'wie geht\'s',
            '/\bjava\s*skript\b/i' => 'JavaScript',
            '/\bjavascript\b/i' => 'JavaScript',
            '/\bjava\b/i' => 'Java',
        ];

        foreach ($wordsMap as $pattern => $replacement) {
            $res = preg_replace($pattern, $replacement, $res);
        }

        // 3. Wenn am Anfang "Hallo Opa" oder "Hi Leon" steht, ein Komma danach setzen wenn ein Satz folgt
        $res = preg_replace('/^(Hallo|Hi|Hey)\s+(Opa|Oma|Robert|Leon|Dario|Jil|Zoe)\s+([a-zäöü])/u', '$1 $2, $3', $res);

        // 4. Ersten Buchstaben des gesamten Textes großschreiben
        if (mb_strlen($res, 'UTF-8') > 0) {
            $firstChar = mb_strtoupper(mb_substr($res, 0, 1, 'UTF-8'), 'UTF-8');
            $res = $firstChar . mb_substr($res, 1, null, 'UTF-8');
        }

        // 5. Satzanfänge nach Punkt, Ausrufezeichen oder Fragezeichen großschreiben
        $res = preg_replace_callback('/([.!?]\s+)([a-zäöü])/u', function ($matches) {
            return $matches[1] . mb_strtoupper($matches[2], 'UTF-8');
        }, $res);

        // 6. Fragezeichen am Ende setzen, wenn es eine Frage ist (kannst du, hast du, wie, was, wo etc.)
        $isQuestion = preg_match('/^(kannst du|kann ich|darf ich|hast du|hast|bist du|gibt es|was|wie|wo|wann|warum|wer)\b/i', $res) ||
                      preg_match('/,\s*(kannst du|kann ich|darf ich|hast du|bist du)\b/i', $res);

        if ($isQuestion && !preg_match('/[?!.]$/', $res)) {
            $res .= '?';
        }

        return $res;
    }

    /**
     * Erkennt, ob der Nutzer den Beifahrer bittet, einen Bericht / eine Nachricht
     * an einen Kontakt oder eine Gruppe weiterzuleiten.
     */
    public static function isForwardRequest(string $rawContent): bool
    {
        $clean = self::stripQuotePrefix($rawContent);
        $lower = mb_strtolower($clean, 'UTF-8');

        // Direkte Schlüsselwörter für Weiterleiten
        if (preg_match('/\b(weiterleiten|weiterzuleiten|leite\b.*\bweiter|leit\b.*\bweiter)\b/u', $lower)) {
            return true;
        }

        // "Schick(e) / Send(e) / Teil(e) <Bericht/Geschichte/das/...> an <Name>"
        $hasSendVerb = (bool) preg_match('/\b(schick|schicke|schicken|send|sende|senden|teil|teile|teilen)\b/u', $lower);
        $hasTargetPrep = (bool) preg_match('/\b(an|für|mit)\b/u', $lower);
        $hasRefNoun = (bool) preg_match('/\b(bericht|geschichte|story|text|nachricht|antwort|bild|foto|rezept|anleitung|zusammenfassung|artikel|gedicht|märchen|brief|info|infos|letzte|letzten|letztes|das|dies|diesen|diese|es)\b/u', $lower);

        return $hasSendVerb && $hasTargetPrep && $hasRefNoun;
    }

    /**
     * Entfernt ein optionales ChatConnect-Zitatpräfix (`> 💬 @Sender: "..."\n`).
     */
    protected static function stripQuotePrefix(string $raw): string
    {
        if (preg_match('/^> 💬 @([^:]+): "([^"]*)"\r?\n([\s\S]*)$/u', $raw, $m)) {
            return trim($m[3]);
        }
        return trim($raw);
    }

    /**
     * Führt eine Weiterleitung im Namen des Nutzers an erkannte Kontakte/Gruppen aus.
     */
    protected static function handleForwardRequest(
        Conversation $botConversation,
        User $sender,
        User $bot,
        Message $userMessage,
        string $rawContent
    ): ?string {
        $instruction = self::stripQuotePrefix($rawContent);
        $firstName = explode(' ', trim($sender->name))[0] ?: $sender->name;

        // 1. Quell-Nachricht ermitteln (entweder zitiert oder letzte inhaltliche Beifahrer-Nachricht)
        $sourceMessage = self::resolveForwardSourceMessage($botConversation, $bot, $userMessage, $rawContent);
        if (!$sourceMessage) {
            return "🤔 Ich habe leider keinen Bericht oder keine Nachricht gefunden, die ich weiterleiten könnte, {$firstName}.";
        }

        // 2. Empfänger (Kontakte & Gruppen) aus der Anweisung ermitteln
        $targets = self::resolveForwardTargets($sender, $bot, $instruction);

        if (empty($targets)) {
            $availableNames = self::listAvailableTargetNames($sender, $bot);
            $hint = !empty($availableNames)
                ? "\n\nVerfügbare Kontakte & Gruppen: **" . implode('**, **', $availableNames) . "**."
                : '';
            return "❓ An wen soll ich den Bericht weiterleiten, {$firstName}? Nenne mir einfach den Namen (z. B. *„Leite das an Jil weiter“*).{$hint}";
        }

        // 3. Weiterzuleitenden Inhalt aufbereiten
        $originalContent = trim((string) ($sourceMessage->content ?? ''));
        $prefix = "↪️ *Weitergeleitet vom Beifahrer*\n\n";
        $forwardContent = $originalContent !== ''
            ? (str_starts_with($originalContent, '↪️') ? $originalContent : $prefix . $originalContent)
            : '↪️ *Weitergeleitet vom Beifahrer*';

        $sentLabels = [];

        foreach ($targets as $target) {
            /** @var Conversation $targetConv */
            $targetConv = $target['conversation'];
            $targetLabel = $target['label'];

            $forwardedMsg = $targetConv->messages()->create([
                'sender_id' => $sender->id,
                'content' => $forwardContent,
                'image_path' => $sourceMessage->image_path,
                'file_path' => $sourceMessage->file_path,
                'file_name' => $sourceMessage->file_name,
            ]);
            $forwardedMsg->load(['sender', 'reactions']);
            $targetConv->update(['last_message_id' => $forwardedMsg->id]);

            // Live-Broadcast an WebSockets
            try {
                broadcast(new MessageSent($forwardedMsg));
            } catch (\Throwable $e) {
                Log::warning('Beifahrer Forward Broadcast: ' . $e->getMessage());
            }

            // Push-Benachrichtigung an alle anderen Teilnehmer im Ziel-Chat
            $recipients = $targetConv->users()->where('users.id', '!=', $sender->id)->get();
            foreach ($recipients as $recipient) {
                self::sendUserPushNotification($targetConv, $sender, $recipient, $forwardedMsg);
            }

            $sentLabels[] = $targetLabel;
        }

        $joined = implode('** und **', $sentLabels);
        $mediaNote = $sourceMessage->image_path ? ' (inkl. Bild)' : '';
        return "✅ Erledigt, {$firstName}! Ich habe den Bericht{$mediaNote} in deinem Namen an **{$joined}** weitergeleitet. 📨";
    }

    /**
     * Findet die passende Nachricht im Beifahrer-Chat zum Weiterleiten.
     */
    protected static function resolveForwardSourceMessage(
        Conversation $botConversation,
        User $bot,
        Message $userMessage,
        string $rawContent
    ): ?Message {
        // Falls der Nutzer eine bestimmte Nachricht zitiert hat
        if (preg_match('/^> 💬 @([^:]+): "([^"]*)"\r?\n/u', $rawContent, $m)) {
            $quotedSnippet = trim($m[2]);
            if ($quotedSnippet !== '') {
                $needle = mb_substr($quotedSnippet, 0, 40, 'UTF-8');
                $matched = $botConversation->messages()
                    ->where('id', '<', $userMessage->id)
                    ->where('content', 'like', '%' . $needle . '%')
                    ->orderByDesc('id')
                    ->first();
                if ($matched) {
                    return $matched;
                }
            }
        }

        // Standard: letzte inhaltliche Beifahrer-Nachricht (ohne kurze Weiterleitungs-Bestätigungen)
        $candidates = $botConversation->messages()
            ->where('id', '<', $userMessage->id)
            ->where('sender_id', $bot->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($candidates as $candidate) {
            $text = trim((string) ($candidate->content ?? ''));
            if (
                str_starts_with($text, '✅ Erledigt') ||
                str_starts_with($text, '❓ An wen') ||
                str_starts_with($text, '🤔 Ich habe leider keinen Bericht')
            ) {
                continue;
            }
            if ($text !== '' || !empty($candidate->image_path) || !empty($candidate->file_path)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Sucht alle im Text erwähnten Empfänger (Gruppen & Kontakte) und liefert Ziel-Konversationen.
     *
     * @return array<int, array{conversation: Conversation, label: string}>
     */
    protected static function resolveForwardTargets(User $sender, User $bot, string $instruction): array
    {
        $lowerInstr = mb_strtolower($instruction, 'UTF-8');
        $targets = [];
        $usedConvIds = [];

        // 1. Gruppenchats des Nutzers prüfen
        $groupConvs = $sender->conversations()
            ->where('is_group', true)
            ->whereNotNull('name')
            ->get();

        foreach ($groupConvs as $group) {
            $groupName = trim((string) $group->name);
            if ($groupName === '') {
                continue;
            }
            $lowerName = mb_strtolower($groupName, 'UTF-8');
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($lowerName, '/') . '(?![\p{L}\p{N}])/u', $lowerInstr)) {
                $targets[] = ['conversation' => $group, 'label' => $groupName];
                $usedConvIds[] = $group->id;
            }
        }

        // 2. Kontakte / Benutzer prüfen (außer sich selbst und Beifahrer-Bot)
        $otherUsers = User::where('id', '!=', $sender->id)
            ->where('id', '!=', $bot->id)
            ->get();

        foreach ($otherUsers as $candidate) {
            $fullName = trim((string) $candidate->name);
            if ($fullName === '') {
                continue;
            }
            $lowerFull = mb_strtolower($fullName, 'UTF-8');
            $firstPart = mb_strtolower(explode(' ', $fullName)[0], 'UTF-8');

            $matched = preg_match('/(?<![\p{L}\p{N}])' . preg_quote($lowerFull, '/') . '(?![\p{L}\p{N}])/u', $lowerInstr)
                || (mb_strlen($firstPart, 'UTF-8') >= 2 && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($firstPart, '/') . '(?![\p{L}\p{N}])/u', $lowerInstr));

            if ($matched) {
                $directConv = self::findOrCreateDirectConversation($sender, $candidate);
                if (!in_array($directConv->id, $usedConvIds, true)) {
                    $targets[] = ['conversation' => $directConv, 'label' => $fullName];
                    $usedConvIds[] = $directConv->id;
                }
            }
        }

        return $targets;
    }

    /**
     * Findet oder erstellt eine 1-zu-1-Konversation zwischen zwei Benutzern.
     */
    protected static function findOrCreateDirectConversation(User $userA, User $userB): Conversation
    {
        $existing = Conversation::where('is_group', false)
            ->whereHas('users', fn ($q) => $q->where('users.id', $userA->id))
            ->whereHas('users', fn ($q) => $q->where('users.id', $userB->id))
            ->withCount('users')
            ->get()
            ->first(fn ($c) => $c->users_count === 2);

        if ($existing) {
            return $existing;
        }

        $conv = Conversation::create(['is_group' => false]);
        $conv->users()->attach([$userA->id, $userB->id]);
        return $conv;
    }

    /**
     * Listet verfügbare Kontakt- und Gruppennamen als Hilfe bei Rückfragen.
     */
    protected static function listAvailableTargetNames(User $sender, User $bot): array
    {
        $names = [];
        $groups = $sender->conversations()->where('is_group', true)->whereNotNull('name')->pluck('name')->all();
        foreach ($groups as $g) {
            if (trim((string) $g) !== '') {
                $names[] = trim((string) $g);
            }
        }
        $users = User::where('id', '!=', $sender->id)
            ->where('id', '!=', $bot->id)
            ->orderBy('name')
            ->limit(12)
            ->pluck('name')
            ->all();
        foreach ($users as $u) {
            if (trim((string) $u) !== '') {
                $names[] = trim((string) $u);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Schickt eine Push-Benachrichtigung im Namen eines Benutzers (z. B. beim Weiterleiten).
     */
    protected static function sendUserPushNotification(Conversation $conversation, User $sender, ?User $recipient, Message $message): void
    {
        if (!$recipient || empty($recipient->fcm_token)) {
            return;
        }

        try {
            $messaging = app('firebase.messaging');
            $title = $conversation->is_group && !empty($conversation->name)
                ? "{$sender->name} ({$conversation->name})"
                : $sender->name;

            $fcmMessage = \Kreait\Firebase\Messaging\CloudMessage::new()
                ->withToken($recipient->fcm_token)
                ->withNotification(\Kreait\Firebase\Messaging\Notification::create(
                    $title,
                    Str::limit($message->content ?: '📷 Bild', 120)
                ))
                ->withAndroidConfig(\Kreait\Firebase\Messaging\AndroidConfig::fromArray([
                    'notification' => [
                        'channel_id' => 'chat_messages_channel',
                        'sound' => 'default',
                    ],
                ]))
                ->withData([
                    'conversation_id' => (string) $conversation->id,
                    'type' => 'chat_message',
                ]);

            $messaging->send($fcmMessage);
        } catch (\Throwable $e) {
            Log::info('Beifahrer Forward FCM Push nicht gesendet: ' . $e->getMessage());
        }
    }

    /**
     * Schickt eine Push-Benachrichtigung für die Beifahrer-Antwort.
     */
    protected static function sendPushNotification(Conversation $conversation, User $bot, ?User $recipient, Message $botMessage): void
    {
        if (!$recipient || empty($recipient->fcm_token)) {
            return;
        }

        try {
            $messaging = app('firebase.messaging');
            $fcmMessage = \Kreait\Firebase\Messaging\CloudMessage::new()
                ->withToken($recipient->fcm_token)
                ->withNotification(\Kreait\Firebase\Messaging\Notification::create(
                    self::BOT_NAME,
                    Str::limit($botMessage->content, 120)
                ))
                ->withAndroidConfig(\Kreait\Firebase\Messaging\AndroidConfig::fromArray([
                    'notification' => [
                        'channel_id' => 'chat_messages_channel',
                        'sound' => 'default',
                    ],
                ]))
                ->withData([
                    'conversation_id' => (string) $conversation->id,
                    'type' => 'chat_message',
                ]);

            $messaging->send($fcmMessage);
        } catch (\Throwable $e) {
            Log::info('Beifahrer FCM Push nicht gesendet: ' . $e->getMessage());
        }
    }
}
