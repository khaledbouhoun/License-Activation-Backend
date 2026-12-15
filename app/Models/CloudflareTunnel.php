<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CloudflareTunnel extends Model
{
    use HasFactory;

    protected $fillable = ['client_id', 'application_id', 'cf_tunnel_id', 'name', 'status', 'status_checked_at'];

    protected $casts = [
        'client_id' => 'integer',
        'application_id' => 'integer',
        'status_checked_at' => 'datetime',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function routes()
    {
        return $this->hasMany(CloudflareTunnelRoute::class)->orderBy('id');
    }
}
