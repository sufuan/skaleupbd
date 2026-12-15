<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AdCampaign extends Model {
    protected $guarded = [];
    protected $casts = ['spend'=>'decimal:2','daily_budget'=>'decimal:2','last_synced_at'=>'datetime'];
}
