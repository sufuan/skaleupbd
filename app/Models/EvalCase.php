<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EvalCase extends Model
{
    use HasFactory;

    protected $table = 'eval_cases';

    protected $guarded = [];

    protected $casts = [
        'turns_json' => 'array',
        'summary_json' => 'array',
        'expected_json' => 'array',
        'is_golden' => 'boolean',
        'last_run_at' => 'datetime',
        'last_passed' => 'boolean',
    ];
}
