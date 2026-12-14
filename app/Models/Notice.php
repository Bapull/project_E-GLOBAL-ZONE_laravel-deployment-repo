<?php

namespace App\Models;

use App\Models\Concerns\SerializesDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

class Notice extends Model
{
    use Notifiable, SerializesDates;

    /* 기본키 설정 */
    protected $primaryKey = 'noti_id';

    protected $guarded = [];
}
