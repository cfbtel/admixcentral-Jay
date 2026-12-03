<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Firewall;
use App\Models\HaCluster;
use App\Models\HaClusterMember;
use App\Models\Vpn\VpnAuditLog;
use App\Models\Vpn\VpnSite;
use App\Models\Vpn\VpnSiteNode;
use App\Services\Vpn\VpnHa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * High availability pairs of a company's pfSense firewalls (CARP): one primary and one or more secondaries.
 * Features that must be the same on every node, like the WireGuard VPN, use them.
 */
class HaClusterController extends Controller
{
    private function canManage(Request $request, Company $company): bool
    {
        $u = $request->user();
        return $u->isGlobalAdmin() || ($u->isCompanyAdmin() && (int) $u->company_id === (int) $company->id);
    }

    private function authorizeManage(Request $request, Company $company): void
    {
        abort_unless($this->canManage($request, $company), 403, 'Only global admins and this company\'s admins can change its HA pairs.');
    }

    private function clusterOf(Company $company, HaCluster $cluster): HaCluster
    {
        abort_unless((int) $cluster->company_id === (int) $company->id, 404);
        return $cluster->load('members.firewall');
    }

    public function index(Request $request, Company $company)
    {
        $clusters = HaCluster::with('members.firewall')->where('company_id', $company->id)->orderBy('name')->get();
        $checked = null;
        if ($id = (int) $request->query('check')) {
            $c = $clusters->firstWhere('id', $id);
            if ($c) {
                $checked = ['cluster' => $c, 'result' => VpnHa::inspect($c)];
            }
        }
        // Pairs that already exist on the firewalls (shared CARP VIPs), among firewalls in no pair yet.
        // Read once and kept for 10 minutes; "Look again" reads the firewalls again.
        $free = Firewall::where('company_id', $company->id)->whereNotIn('id', HaClusterMember::pluck('firewall_id'))->orderBy('name')->get()->filter->isPfSense()->values();
        $key = "ha_detect2:{$company->id}:" . md5($free->pluck('id')->join(','));
        if ($request->query('detect') === 'again') {
            Cache::forget($key);
        }
        $found = $free->count() < 2 ? ['pairs' => [], 'errors' => []] : Cache::remember($key, 600, function () use ($free) {
            $r = VpnHa::detect($free);
            return ['pairs' => array_map(fn ($p) => ['name' => $p['name'], 'primary' => $p['primary']->id, 'secondaries' => array_map(fn ($f) => $f->id, $p['secondaries']), 'vips' => $p['vips']], $r['pairs']), 'errors' => $r['errors']];
        });
        $byId = $free->keyBy('id');
        $detected = collect($found['pairs'])->filter(fn ($p) => isset($byId[$p['primary']]) && collect($p['secondaries'])->every(fn ($id) => isset($byId[$id])))
            ->map(fn ($p) => $p + ['primaryFw' => $byId[$p['primary']], 'secondaryFws' => collect($p['secondaries'])->map(fn ($id) => $byId[$id])])->values();

        return view('ha.index', [
            'detected' => $detected,
            'detectErrors' => $found['errors'],
            'company' => $company,
            'clusters' => $clusters,
            'firewalls' => Firewall::where('company_id', $company->id)->orderBy('name')->get(),
            'taken' => HaClusterMember::whereIn('firewall_id', Firewall::where('company_id', $company->id)->pluck('id'))->pluck('ha_cluster_id', 'firewall_id'),
            'vpnSites' => VpnSite::whereIn('ha_cluster_id', $clusters->pluck('id'))->get()->keyBy('ha_cluster_id'),
            'checked' => $checked,
            'canManage' => $this->canManage($request, $company),
        ]);
    }

    /** @return array{name: string, primary: Firewall, secondaries: \Illuminate\Support\Collection<int, Firewall>} */
    private function validated(Request $request, Company $company, ?HaCluster $cluster): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'primary' => ['required', 'integer'],
            'secondaries' => ['required', 'array', 'min:1', 'max:4'],
            'secondaries.*' => ['integer', 'distinct'],
        ], ['secondaries.required' => 'Pick at least one secondary firewall.']);
        $ids = array_map('intval', array_merge([$v['primary']], $v['secondaries']));
        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['secondaries' => 'The primary can\'t also be a secondary.']);
        }
        $fws = Firewall::where('company_id', $company->id)->whereIn('id', $ids)->get()->keyBy('id');
        if ($fws->count() !== count($ids)) {
            throw ValidationException::withMessages(['primary' => 'Pick firewalls of this company.']);
        }
        if ($fws->contains(fn ($f) => !$f->isPfSense())) {
            throw ValidationException::withMessages(['primary' => 'HA pairs are for pfSense firewalls.']);
        }
        $elsewhere = HaClusterMember::with('firewall', 'cluster')->whereIn('firewall_id', $ids)
            ->when($cluster, fn ($q) => $q->where('ha_cluster_id', '!=', $cluster->id))->get();
        if ($elsewhere->isNotEmpty()) {
            throw ValidationException::withMessages(['primary' => $elsewhere->map(fn ($m) => "{$m->firewall->name} is already in {$m->cluster->name}")->join('; ') . '.']);
        }
        // A secondary that runs its own VPN site with devices would lose them: they must be removed first.
        $own = VpnSite::withCount(['devices' => fn ($q) => $q->whereNull('revoked_at')])->whereIn('firewall_id', $v['secondaries'])
            ->when($cluster, fn ($q) => $q->where(fn ($q) => $q->whereNull('ha_cluster_id')->orWhere('ha_cluster_id', '!=', $cluster->id)))->get();
        foreach ($own as $s) {
            if ($s->devices_count > 0) {
                throw ValidationException::withMessages(['secondaries' => "{$fws[$s->firewall_id]->name} has its own VPN with {$s->devices_count} device(s). Remove them (VPN → Devices) or pick it as the primary, then try again."]);
            }
        }
        return ['name' => trim($v['name']), 'primary' => $fws[(int) $v['primary']], 'secondaries' => collect($v['secondaries'])->map(fn ($id) => $fws[(int) $id])];
    }

    private function saveMembers(HaCluster $cluster, Firewall $primary, $secondaries): void
    {
        HaClusterMember::where('ha_cluster_id', $cluster->id)->delete();
        HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $primary->id, 'role' => HaClusterMember::PRIMARY, 'position' => 0]);
        foreach ($secondaries->values() as $i => $fw) {
            HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $fw->id, 'role' => HaClusterMember::SECONDARY, 'position' => $i + 1]);
        }
        // A secondary's own VPN site (no devices, checked above) gives way to the pair's site.
        VpnSite::whereIn('firewall_id', $secondaries->pluck('id'))->whereNull('ha_cluster_id')->get()->each->delete();
    }

    /**
     * The pair's primary already runs the VPN on its own: copy it to the other nodes now (same key and devices).
     *
     * @return array{0: string, 1: string}|null [flash level, message]
     */
    private function matchKeys(HaCluster $cluster, string $actor): ?array
    {
        $cluster->load('members.firewall');
        $primary = $cluster->primaryFirewall();
        $site = $primary ? VpnSite::with('firewall')->where('firewall_id', $primary->id)->first() : null;
        if (!$site || !$site->isReady() || $site->tunnel_private_key) {
            return null;
        }
        @set_time_limit(600);
        ignore_user_abort(true);
        try {
            $r = Cache::lock("vpn_site:{$site->id}", 600)->block(60, fn () => VpnHa::autoConvert($site, $actor));
        } catch (\Throwable $e) {
            return ['warning', 'The VPN on ' . $primary->name . ' couldn\'t be copied to the other nodes yet: ' . $e->getMessage() . ' PFCentral tries again at every sync (every 15 minutes).'];
        }
        if (!$r) {
            return null;
        }
        $site->refresh();
        $host = explode(':', (string) $site->endpoint)[0];
        $note = $host === $site->carp_vip ? '' : " Devices connect to {$site->endpoint}: point {$host} to the CARP VIP {$site->carp_vip} (or change the endpoint on the VPN page), or they won't follow a failover.";
        return $r['errors']
            ? ['warning', 'The VPN keys were copied to some nodes only: ' . implode(' ', $r['errors']) . ' PFCentral tries again at every sync.' . $note]
            : ['success', "The VPN now has the same key and devices on every node of {$cluster->name}." . $note];
    }

    /** "Make the keys the same now" on the Check results. */
    public function matchKeysNow(Request $request, Company $company, HaCluster $cluster)
    {
        $this->authorizeManage($request, $company);
        $cluster = $this->clusterOf($company, $cluster);
        $r = $this->matchKeys($cluster, $request->user()->email)
            ?? ['warning', 'Nothing to copy: the VPN isn\'t set up on the primary in PFCentral, or it already runs on the pair. If the keys still differ, open the pair in VPN and click "Sync now".'];
        return redirect()->route('ha.index', [$company, 'check' => $cluster->id])->with($r[0], $r[1]);
    }

    public function store(Request $request, Company $company)
    {
        $this->authorizeManage($request, $company);
        $v = $this->validated($request, $company, null);
        $cluster = DB::transaction(function () use ($company, $v) {
            $cluster = HaCluster::create(['company_id' => $company->id, 'name' => $v['name']]);
            $this->saveMembers($cluster, $v['primary'], $v['secondaries']);
            return $cluster;
        });
        VpnAuditLog::record($company->id, $request->user()->email, "ha_pair_created {$cluster->name}: " . $cluster->fresh('members.firewall')->describe());
        $r = $this->matchKeys($cluster, $request->user()->email);
        return redirect()->route('ha.index', [$company, 'check' => $cluster->id])
            ->with($r[0] ?? 'success', "HA pair {$cluster->name} saved. " . ($r[1] ?? 'Check the results below.'));
    }

    public function update(Request $request, Company $company, HaCluster $cluster)
    {
        $this->authorizeManage($request, $company);
        $cluster = $this->clusterOf($company, $cluster);
        $v = $this->validated($request, $company, $cluster);
        $site = VpnSite::where('ha_cluster_id', $cluster->id)->first();
        if ($site && (int) $site->firewall_id !== (int) $v['primary']->id && $site->isReady()) {
            // The new primary must already run the shared tunnel, or devices would lose the VPN.
            $ready = VpnSiteNode::where('vpn_site_id', $site->id)->where('firewall_id', $v['primary']->id)->where('status', 'ready')->whereNotNull('tunnel')->exists();
            if (!$ready) {
                throw ValidationException::withMessages(['primary' => "{$v['primary']->name} doesn't run this pair's VPN yet. Add it as a secondary first and let it sync (VPN → Sync now), then make it the primary."]);
            }
        }
        DB::transaction(function () use ($cluster, $v, $site) {
            $cluster->update(['name' => $v['name']]);
            $this->saveMembers($cluster, $v['primary'], $v['secondaries']);
            // The VPN site lives on the primary: when the primary changes, swap it with that node's row.
            if ($site && (int) $site->firewall_id !== (int) $v['primary']->id) {
                $node = VpnSiteNode::where('vpn_site_id', $site->id)->where('firewall_id', $v['primary']->id)->first();
                $oldFw = $site->firewall_id;
                $oldTunnel = $site->tunnel;
                $node?->delete();
                $site->update(['firewall_id' => $v['primary']->id] + ($node ? ['tunnel' => $node->tunnel] : []));
                VpnSiteNode::updateOrCreate(['vpn_site_id' => $site->id, 'firewall_id' => $oldFw], ['tunnel' => $oldTunnel, 'status' => $oldTunnel ? 'out_of_sync' : 'pending']);
            }
        });
        VpnAuditLog::record($company->id, $request->user()->email, "ha_pair_updated {$cluster->name}: " . $cluster->fresh('members.firewall')->describe());
        $msg = "HA pair {$cluster->name} saved.";
        if ($r = $this->matchKeys($cluster, $request->user()->email)) {
            return redirect()->route('ha.index', [$company, 'check' => $cluster->id])->with($r[0], "{$msg} {$r[1]}");
        }
        if ($site) {
            $msg .= ' Its VPN catches up at the next sync (within 15 minutes), or use "Sync now" on the VPN page.';
        }
        return redirect()->route('ha.index', [$company, 'check' => $cluster->id])->with('success', $msg);
    }

    public function destroy(Request $request, Company $company, HaCluster $cluster)
    {
        $this->authorizeManage($request, $company);
        $cluster = $this->clusterOf($company, $cluster);
        if (VpnSite::where('ha_cluster_id', $cluster->id)->exists()) {
            return back()->with('error', "The VPN uses {$cluster->name}. Turn off its VPN first (VPN → the pair → Turn off).");
        }
        $name = $cluster->name;
        $cluster->delete();
        VpnAuditLog::record($company->id, $request->user()->email, "ha_pair_deleted {$name}");
        return redirect()->route('ha.index', $company)->with('success', "HA pair {$name} deleted. Nothing was changed on the firewalls.");
    }
}
