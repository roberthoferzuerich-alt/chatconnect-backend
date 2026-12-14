<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CallController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }
    return view('welcome');
});

Route::get('/version', function () {
    return response()->json([
        'status' => 'ok',
        'app_name' => 'ChatConnect',
        'web_version' => '1.0.6',
        'android_version' => '1.0.6',
        'android_build' => 11,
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

Route::view('/dashboard', 'dashboard')->middleware(['auth'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile/about', [ProfileController::class, 'about'])->name('profile.about');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/profile/wallpaper', [ProfileController::class, 'updateWallpaper'])->name('profile.wallpaper.update');
    Route::delete('/profile/wallpaper', [ProfileController::class, 'deleteWallpaper'])->name('profile.wallpaper.delete');
    Route::post('/profile/status', [ProfileController::class, 'updateStatus'])->name('profile.status.update');
    Route::post('/heartbeat', [ProfileController::class, 'heartbeat'])->name('heartbeat');
    Route::post('/heartbeat/offline', [ProfileController::class, 'setOffline'])->name('heartbeat.offline');

    // Chats
    Route::get('/chats', [ChatController::class, 'index'])->name('chats.index');
    Route::match(['get', 'post'], '/chats/start/{user?}', [ChatController::class, 'start'])->name('chats.start');
    Route::get('/chats/{conversation}', [ChatController::class, 'show'])->name('chats.show');
    Route::post('/chats/{conversation}/messages', [ChatController::class, 'store'])->name('chats.store');
    Route::get('/chats/{conversation}/new-messages', [ChatController::class, 'newMessages'])->name('chats.newMessages');
    Route::delete('/messages/{message}', [ChatController::class, 'destroy'])->name('messages.destroy');
    Route::put('/messages/{message}', [ChatController::class, 'update'])->name('messages.update');
    Route::post('/messages/{message}/react', [ChatController::class, 'react'])->name('messages.react');
    Route::post('/messages/{message}/forward', [ChatController::class, 'forward'])->name('messages.forward');
    Route::post('/messages/{message}/synology', [ChatController::class, 'archiveToSynology'])->name('messages.synology');
    Route::post('/chats/mark-all-read', [ChatController::class, 'markAllAsRead'])->name('chats.markAllRead');
    Route::post('/chats/fix-spelling', [ChatController::class, 'fixSpelling'])->name('chats.fixSpelling');
    Route::post('/ai-image/generate', [ChatController::class, 'generateAiImage'])->name('chats.aiImage');
    Route::post('/chats/compile-scad', [ChatController::class, 'compileScad'])->name('chats.compileScad');

    // Calls
    Route::get('/calls', [CallController::class, 'index'])->name('calls.index');
    Route::post('/calls', [CallController::class, 'store'])->name('calls.store');
    Route::get('/calls/incoming-check', [CallController::class, 'incoming'])->name('calls.incoming');
    Route::get('/calls/{call}/status', [CallController::class, 'status'])->name('calls.status');
    Route::post('/calls/{call}/status', [CallController::class, 'updateStatus'])->name('calls.updateStatus');
    Route::get('/calls/{call}', [CallController::class, 'show'])->name('calls.show');

    // Status
    Route::get('/status', [\App\Http\Controllers\StatusController::class, 'index'])->name('status.index');
    Route::post('/status', [\App\Http\Controllers\StatusController::class, 'store'])->name('status.store');

    // Communities
    Route::get('/communities', [\App\Http\Controllers\CommunityController::class, 'index'])->name('communities.index');
    Route::post('/communities', [\App\Http\Controllers\CommunityController::class, 'store'])->name('communities.store');
    Route::post('/communities/{community}/join', [\App\Http\Controllers\CommunityController::class, 'join'])->name('communities.join');
});

require __DIR__.'/auth.php';

// Öffentlicher Anruflink-Raum (funktioniert auch für Gäste ohne Login)
Route::get('/calls/room/{room}', [CallController::class, 'room'])->name('calls.room');

Route::redirect('/web', '/chats');
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/download', 'download')->name('download');
Route::get('/guide', function () {
    return view('guide', ['view' => request('view', 'compact')]);
})->name('guide');

Route::get('/guide/full', function () {
    return view('guide', ['view' => 'full']);
})->name('guide.full');

