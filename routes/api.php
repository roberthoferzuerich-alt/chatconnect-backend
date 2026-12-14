<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\StoryController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\SettingsController;
use Illuminate\Support\Facades\Broadcast;

Broadcast::routes(['middleware' => ['auth:sanctum']]);

Route::prefix('v1')->group(function () {
    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
            'message' => 'ChatConnect Server online',
            'time' => now()->toIso8601String(),
        ]);
    });

    Route::get('/version', function () {
        return response()->json([
            'status' => 'ok',
            'app_name' => 'ChatConnect',
            'latest_version' => '1.0.6',
            'latest_build' => 11,
            'release_date' => '21.11.2026',
            'apk_url' => url('/downloads/ChatConnect.apk'),
            'changelog' => [
                'Sprachnachrichten: 1-Klick-Aufnahme mit Sound & Live-Timer',
                'Datum bei allen Sprachnachrichten & Texten',
                'Verpasste Videoanrufe mit Datum & Löschfunktion',
                'Menüleiste optimiert & Bild-Überlauf behoben',
                'Gleichbleibende Lautstärke in der WebApp',
            ],
        ]);
    });

    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/profile', ['App\\Http\\Controllers\\Api\\ProfileController', 'update']);
            Route::post('/profile/wallpaper', [\App\Http\Controllers\Api\ProfileController::class, 'updateWallpaper']);
            Route::delete('/profile/wallpaper', [\App\Http\Controllers\Api\ProfileController::class, 'deleteWallpaper']);
        });
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/fcm-token', [\App\Http\Controllers\Api\FCMController::class, 'updateToken']);

        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users/sync-contacts', [UserController::class, 'syncContacts']);
        
        Route::get('/settings', [SettingsController::class, 'show']);
        Route::put('/settings', [SettingsController::class, 'update']);
        
        Route::get('/conversations', [ConversationController::class, 'index']);
        Route::post('/conversations', [ConversationController::class, 'store']);
        Route::post('/conversations/group', [ConversationController::class, 'storeGroup']);
        Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy']);
        
        Route::get('/calls', [CallController::class, 'index']);
        Route::post('/calls', [CallController::class, 'store']);
        
        // Stories
        Route::get('/stories', [StoryController::class, 'index']);
        Route::post('/stories', [StoryController::class, 'store']);
        Route::delete('/stories/{id}', [StoryController::class, 'destroy']);
        Route::post('/stories/{id}/view', [StoryController::class, 'view']);
        
        Route::get('/conversations/{conversation}/messages', [MessageController::class, 'index']);
        Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store']);
        Route::post('/conversations/{conversation}/read', [MessageController::class, 'markAsRead']);
        Route::post('/messages/mark-all-read', [MessageController::class, 'markAllAsRead']);
        Route::post('/messages/{message}/delete', [MessageController::class, 'destroy']);
        Route::post('/messages/{message}/update', [MessageController::class, 'update']);
        Route::put('/messages/{message}', [MessageController::class, 'update']);
        Route::post('/messages/{message}/react', [MessageController::class, 'react']);
        Route::post('/messages/{message}/forward', [MessageController::class, 'forward']);
        Route::post('/messages/{message}/synology', [MessageController::class, 'archiveToSynology']);
        Route::post('/chats/fix-spelling', [MessageController::class, 'fixSpelling']);
        Route::post('/assistant/generate-image', [\App\Http\Controllers\Api\AssistantController::class, 'generateImage']);
    });
});
