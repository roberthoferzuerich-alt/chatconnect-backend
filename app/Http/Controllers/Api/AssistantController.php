<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CopilotService;
use Illuminate\Http\Request;

class AssistantController extends Controller
{
    /**
     * Generiert oder bearbeitet ein Bild über Google Gemini Nano Banana.
     */
    public function generateImage(Request $request)
    {
        $validated = $request->validate([
            'prompt' => 'required|string|max:1500',
            'aspect_ratio' => 'nullable|string|in:1:1,16:9,9:16,4:3,3:4',
            'seed_image_base64' => 'nullable|string',
            'seed_mime_type' => 'nullable|string|max:50',
        ]);

        $prompt = trim($validated['prompt']);
        $aspectRatio = $validated['aspect_ratio'] ?? '1:1';
        $seedBase64 = $validated['seed_image_base64'] ?? null;
        $seedMime = $validated['seed_mime_type'] ?? 'image/jpeg';

        $result = CopilotService::generateImageWithNanoBanana(
            $prompt,
            $aspectRatio,
            $seedBase64,
            $seedMime
        );

        if ($result === null) {
            return response()->json([
                'message' => 'Nano Banana Bildgenerierung ist momentan nicht verfügbar.',
            ], 503);
        }

        return response()->json([
            'image_base64' => $result['base64'],
            'mime_type' => $result['mime_type'],
            'model' => $result['model'],
        ]);
    }
}
