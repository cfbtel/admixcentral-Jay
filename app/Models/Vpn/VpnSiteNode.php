<?php

namespace App\Models\Vpn;

use App\Models\Firewall;
use Illuminate\Database\Eloquent\Model;

/** A secondary node of an HA VPN site: the same tunnel, key and peers as the primary. */
class VpnSiteNode extends Model
{
    protected $table = 'vpn_site_nodes';
    protected $fillable = ['vpn_site_id', 'firewall_id', 'tunnel', 'status', 'last_error', 'synced_at'];
    protected $casts = ['synced_at' => 'datetime'];

    public function site()
    {
        return $this->belongsTo(VpnSite::class, 'vpn_site_id');
    }

    public function firewall()
    {
        return $this->belongsTo(Firewall::class);
    }

    public function isReady(): bool
    {
        return $this->status === 'ready' && $this->tunnel;
    }
}
