<?php

namespace GoftinoBridge\Models;

use Illuminate\Database\Eloquent\Model;

/** One row, read and written by GoftinoBridge\Settings. */
class BridgeSetting extends Model
{
    protected $table = 'goftino_bridge_settings';
    protected $guarded = [];
}
