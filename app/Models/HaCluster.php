<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A high availability pair (or group) of a company's pfSense firewalls: one primary, one or more secondaries. */
class HaCluster extends Model
{
    protected $table = 'ha_clusters';
    protected $fillable = ['company_id', 'name'];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function members()
    {
        return $this->hasMany(HaClusterMember::class)->orderByRaw("CASE WHEN role = 'primary' THEN 0 ELSE 1 END")->orderBy('position');
    }

    public function primaryFirewall(): ?Firewall
    {
        return $this->members->firstWhere('role', HaClusterMember::PRIMARY)?->firewall;
    }

    /** @return \Illuminate\Support\Collection<int, Firewall> */
    public function secondaryFirewalls()
    {
        return $this->members->where('role', HaClusterMember::SECONDARY)->map->firewall->filter()->values();
    }

    /** "HQ-A (primary) + HQ-B" */
    public function describe(): string
    {
        return $this->members->map(fn ($m) => ($m->firewall?->name ?? '?') . ($m->role === HaClusterMember::PRIMARY ? ' (primary)' : ''))->join(' + ');
    }
}
