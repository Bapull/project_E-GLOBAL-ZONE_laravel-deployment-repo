<?php

namespace App\Models;

use App\Models\Concerns\SerializesDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

/**
 * @method select()
 */
class Section extends Model
{
    use Notifiable, SerializesDates;

    /* 기본키 설정 */
    protected $primaryKey = 'sect_id';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'sect_name',
        'sect_start_date',
        'sect_end_date',
    ];

    public $timestamps = false;
}
