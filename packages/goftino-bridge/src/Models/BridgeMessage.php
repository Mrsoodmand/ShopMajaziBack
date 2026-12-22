<?php

namespace GoftinoBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BridgeMessage extends Model
{
    protected $table = 'goftino_bridge_messages';
    protected $guarded = [];
    protected $casts = ['payload' => 'array', 'next_attempt_at' => 'datetime'];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(BridgeChat::class, 'chat_id');
    }
}
