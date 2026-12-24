<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

class Submission extends Model
{
    protected $fillable = [
        'code',
        'user_id',
        'title',
        'status',
        'payment_proof',
    ];
}
