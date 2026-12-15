<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CloudflareTunnelRoute extends Model
{
    use HasFactory;

    protected $fillable = ['cloudflare_tunnel_id', 'zone_id', 'zone_name', 'hostname', 'service_url', 'dns_record_id'];

    protected $hidden = ['dns_record_id'];

    protected $casts = ['cloudflare_tunnel_id' => 'integer'];

    protected $appends = ['public_url'];

    public function tunnel()
    {
        return $this->belongsTo(CloudflareTunnel::class, 'cloudflare_tunnel_id');
    }

    public function getPublicUrlAttribute(): string
    {
        return 'https://'.$this->hostname;
    }
}
