<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SocialNotification extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['recipient_id', 'actor_id', 'kind', 'report_id', 'movie_night_id', 'movie_night_invitation_id', 'movie_night_event_sequence'];
}
