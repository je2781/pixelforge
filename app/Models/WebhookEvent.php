<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Every Pixelforge event we have processed, so a redelivery is never applied twice. */
class WebhookEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
