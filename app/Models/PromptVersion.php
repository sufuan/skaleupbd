<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PromptVersion extends Model
{
    use HasFactory;

    protected $table = 'prompt_versions';

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
