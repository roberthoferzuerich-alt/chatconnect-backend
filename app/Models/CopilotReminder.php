<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CopilotReminder extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'content',
        'for_person',
        'remind_at',
        'is_done',
    ];

    protected $casts = [
        'remind_at' => 'datetime',
        'is_done' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
