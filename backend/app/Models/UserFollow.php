<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserFollow extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['follower_id', 'followed_id'];
}
