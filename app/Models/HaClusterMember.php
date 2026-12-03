<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HaClusterMember extends Model
{
    public const PRIMARY = 'primary';
    public const SECONDARY = 'secondary';

    protected $table = 'ha_cluster_members';
    protected $fillable = ['ha_cluster_id', 'firewall_id', 'role', 'position'];

    public function cluster()
    {
        return $this->belongsTo(HaCluster::class, 'ha_cluster_id');
    }

    public function firewall()
    {
        return $this->belongsTo(Firewall::class);
    }
}
