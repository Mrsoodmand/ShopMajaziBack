<?php

namespace GoftinoBridge\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeChat extends Model
{
    protected $table = 'goftino_bridge_chats';
    protected $guarded = [];
    protected $casts = ['profile_synced_at' => 'datetime'];
}
