<?php

namespace App\Services\Vpn;

use App\Models\Firewall;
use App\Models\HaCluster;
use App\Models\Vpn\VpnAuditLog;
use App\Models\Vpn\VpnDevice;
use App\Models\Vpn\VpnSite;
use App\Models\Vpn\VpnSiteNode;
use App\Services\PfSenseApiService;
use Illuminate\Support\Facades\Log;

/**
 * WireGuard on a pfSense high availability pair.
 *
 * pfSense's XMLRPC config sync doesn't include WireGuard, so PFCentral writes the same tunnel to every node itself:
 * the same private key, port, tunnel address and peers, plus the same rules, alias, DNS access and outbound NAT.
 * Devices connect to the WAN CARP VIP, which only the MASTER node holds, so they always reach the active node.
 * After a failover each device makes a new WireGuard handshake on its own (about 15–25 seconds).
 *
 * The primary is the firewall of the VPN site (site->firewall, site->tunnel). Secondaries are VpnSiteNode rows.
 * A secondary that can't be reached is marked out of sync; sync() catches it up from what PFCentral knows
 * (the tunnel key and each device's preshared key, kept encrypted for HA sites only).
 */
class VpnHa
{
    /** @var (\Closure(Firewall): array)|null tests replace how CARP VIPs are read */
    public static ?\Closure $vipReader = null;

    /**
     * The CARP VIPs of a firewall.
     *
     * @return array<int, array{interface: string, address: string, vhid: ?int, status: string, descr: string}>
     */
    public static function carpVips(Firewall $firewall): array
    {
        if (self::$vipReader) {
            return (self::$vipReader)($firewall);
        }
        $res = (new PfSenseApiService($firewall))->setApiTimeout(20)->get('/firewall/virtual_ips', ['limit' => 0]);
        $out = [];
        foreach (is_array($res['data'] ?? null) ? $res['data'] : [] as $v) {
            if (($v['mode'] ?? '') !== 'carp' || !filter_var($v['subnet'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            $out[] = [
                'interface' => (string) ($v['interface'] ?? ''),
                'address' => (string) $v['subnet'],
                'vhid' => is_numeric($v['vhid'] ?? null) ? (int) $v['vhid'] : null,
                'status' => strtolower((string) ($v['carp_status'] ?? '')),
                'descr' => (string) ($v['descr'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Find HA pairs that already exist on the firewalls: pfSense firewalls that share a CARP VIP (same address and
     * VHID) are nodes of one pair. The node that is MASTER for most VIPs is suggested as the primary.
     *
     * @param \Illuminate\Support\Collection<int, Firewall> $firewalls
     * @return array{pairs: array<int, array{name: string, primary: Firewall, secondaries: Firewall[], vips: string[]}>, errors: array<int, array{firewall_id: int, name: string, reason: string, fix: string, detail: string}>}
     */
    public static function detect($firewalls): array
    {
        $vips = [];
        $errors = [];
        foreach ($firewalls as $fw) {
            if (!$fw->isPfSense()) {
                continue;
            }
            try {
                $vips[$fw->id] = self::carpVips($fw);
            } catch (\Throwable $e) {
                $errors[] = ['firewall_id' => $fw->id, 'name' => $fw->name] + self::explain($e);
            }
        }
        // Group firewalls that share a CARP VIP (union-find on "address/vhid").
        $parent = [];
        $find = function ($x) use (&$parent, &$find) {
            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $owner = [];
        foreach ($vips as $id => $list) {
            $parent[$id] ??= $id;
            foreach ($list as $v) {
                $key = $v['address'] . '/' . ($v['vhid'] ?? '');
                if (isset($owner[$key])) {
                    $parent[$find($id)] = $find($owner[$key]);
                } else {
                    $owner[$key] = $id;
                }
            }
        }
        $groups = [];
        foreach (array_keys($vips) as $id) {
            $groups[$find($id)][] = $id;
        }
        $byId = $firewalls->keyBy('id');
        $pairs = [];
        foreach ($groups as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            $masters = collect($ids)->mapWithKeys(fn ($id) => [$id => collect($vips[$id])->where('status', 'master')->count()]);
            $primaryId = $masters->sortDesc()->keys()->first();
            $names = collect($ids)->map(fn ($id) => $byId[$id]->name);
            $prefix = (string) $names->reduce(function ($carry, $n) {
                if ($carry === null) {
                    return $n;
                }
                $i = 0;
                while ($i < min(strlen($carry), strlen($n)) && strcasecmp($carry[$i], $n[$i]) === 0) {
                    $i++;
                }
                return substr($carry, 0, $i);
            });
            $prefix = trim($prefix, " -_.");
            $shared = collect($vips[$primaryId])->filter(fn ($v) => collect($ids)->every(fn ($id) => collect($vips[$id])->contains(fn ($o) => $o['address'] === $v['address'] && $o['vhid'] === $v['vhid'])));
            $pairs[] = [
                'name' => strlen($prefix) >= 2 ? "{$prefix} HA" : $byId[$primaryId]->name . ' HA',
                'primary' => $byId[$primaryId],
                'secondaries' => collect($ids)->reject(fn ($id) => $id === $primaryId)->map(fn ($id) => $byId[$id])->values()->all(),
                'vips' => $shared->map(fn ($v) => "{$v['address']} (" . strtoupper($v['interface']) . ')')->values()->all(),
            ];
        }
        return ['pairs' => $pairs, 'errors' => $errors];
    }

    /**
     * A short reason and what to do, for a firewall PFCentral couldn't read.
     *
     * @return array{reason: string, fix: string, detail: string}
     */
    public static function explain(\Throwable $e): array
    {
        $m = $e->getMessage();
        $detail = mb_substr(preg_replace('/\s*\(see https?:\/\/\S+\)/', '', $m), 0, 300);
        if (str_contains($m, 'public key does not match pinned public key')) {
            return ['reason' => 'Its HTTPS certificate changed since it was added to PFCentral.', 'fix' => 'If the firewall\'s web certificate was renewed or replaced, edit the firewall in PFCentral: under "Trust a native or self-signed HTTPS certificate" clear the fingerprint (or upload the new certificate), enter the API password or token again, and save. If nobody changed the certificate, check the firewall before doing that.', 'detail' => $detail];
        }
        if ($e->getCode() === 404 || str_contains($m, 'HTTP 404')) {
            return ['reason' => 'The REST API package (pfREST v2) isn\'t installed on it, or its API isn\'t at /api/v2.', 'fix' => 'Install or update pfSense-pkg-RESTAPI on the firewall (System → Package Manager or the pfREST install command), then click "Look again".', 'detail' => $detail];
        }
        if (str_contains($m, 'cURL error 28') || str_contains($m, 'cURL error 7') || str_contains($m, 'Timeout') || str_contains($m, 'Could not resolve')) {
            return ['reason' => 'It didn\'t answer.', 'fix' => 'Check that it\'s online and that its web interface port allows PFCentral\'s address, then click "Look again".', 'detail' => $detail];
        }
        if ($e->getCode() === 401 || $e->getCode() === 403) {
            return ['reason' => 'It refused PFCentral\'s API user.', 'fix' => 'Check the API key or user in the firewall\'s PFCentral settings, and that the user may read Firewall → Virtual IPs.', 'detail' => $detail];
        }
        return ['reason' => 'PFCentral couldn\'t read its virtual IPs.', 'fix' => 'Open the firewall in PFCentral to check its connection.', 'detail' => $detail];
    }

    /**
     * What each node of a pair looks like: CARP VIPs and their state, the CFBTEL VPN tunnel, and warnings.
     *
     * @return array{nodes: array<int, array>, wan_vips: string[], warnings: string[]}
     */
    public static function inspect(HaCluster $cluster): array
    {
        $cluster->loadMissing('members.firewall');
        $nodes = [];
        $warnings = [];
        foreach ($cluster->members as $m) {
            $fw = $m->firewall;
            $n = ['firewall' => $fw, 'role' => $m->role, 'vips' => [], 'tunnel' => null, 'error' => null];
            try {
                $n['vips'] = self::carpVips($fw);
                $n['tunnel'] = collect(VpnManager::driverFor($fw)->tunnels())->firstWhere('name', 'CFBTEL VPN');
            } catch (\Throwable $e) {
                $n['error'] = $e->getMessage();
                $warnings[] = "Couldn't read {$fw->name}: " . $e->getMessage();
            }
            $nodes[] = $n;
        }
        $read = array_filter($nodes, fn ($n) => !$n['error']);
        $wan = fn ($n) => collect($n['vips'])->where('interface', 'wan')->pluck('address')->sort()->values()->all();
        $wanVips = $read ? $wan(reset($read)) : [];
        foreach ($read as $n) {
            if (!$n['vips']) {
                $warnings[] = "{$n['firewall']->name} has no CARP virtual IPs. Set up CARP (Firewall → Virtual IPs) before using this pair for the VPN.";
            } elseif ($wan($n) !== $wanVips) {
                $warnings[] = "The WAN CARP VIPs differ between the nodes. They must be the same on every node.";
            }
        }
        if ($read && !$wanVips) {
            $warnings[] = 'No CARP VIP on the WAN interface: devices need a WAN CARP VIP to reach whichever node is active.';
        }
        $masters = collect($read)->filter(fn ($n) => collect($n['vips'])->contains('status', 'master'))->count();
        if (count($read) === count($nodes) && count($nodes) > 1 && $masters > 1) {
            $warnings[] = 'More than one node is MASTER for some CARP VIPs: check that the nodes can see each other.';
        }
        $keys = collect($read)->pluck('tunnel')->filter()->pluck('public_key')->unique();
        if ($keys->count() > 1) {
            $warnings[] = 'The "CFBTEL VPN" tunnels on these nodes have different keys, so devices stop working after a failover. PFCentral makes them the same automatically (the primary\'s key is kept) when the pair is saved and at every 15-minute sync, or click "Make the keys the same now".';
        }
        return ['nodes' => $nodes, 'wan_vips' => array_values(array_unique(array_merge(...array_map($wan, $read ?: [['vips' => []]])))), 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * The secondary node rows of an HA site, kept in line with the pair's members (new secondaries appear as pending;
     * rows of firewalls that left the pair go away; their tunnel stays on that firewall).
     *
     * @return \Illuminate\Support\Collection<int, VpnSiteNode>
     */
    public static function nodes(VpnSite $site)
    {
        if (!$site->isHa()) {
            return collect();
        }
        $cluster = HaCluster::with('members.firewall')->find($site->ha_cluster_id);
        $want = $cluster ? $cluster->members->pluck('firewall_id')->reject(fn ($id) => (int) $id === (int) $site->firewall_id)->values() : collect();
        VpnSiteNode::where('vpn_site_id', $site->id)->whereNotIn('firewall_id', $want)->delete();
        foreach ($want as $fid) {
            VpnSiteNode::firstOrCreate(['vpn_site_id' => $site->id, 'firewall_id' => $fid], ['status' => 'pending']);
        }
        return VpnSiteNode::with('firewall')->where('vpn_site_id', $site->id)->orderBy('id')->get();
    }

    /** What every node needs to build the tunnel. */
    private static function input(VpnSite $site): array
    {
        return [
            'listen_port' => (int) $site->listen_port, 'subnet' => $site->subnet, 'lan' => $site->lan_if, 'wan' => $site->wan_if,
            'private_key' => $site->tunnel_private_key, 'vip' => $site->carp_vip,
        ];
    }

    private static function fail(VpnSiteNode $node, string $status, \Throwable $e): void
    {
        $node->update(['status' => $status, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
        Log::warning('VPN HA: a node is out of sync', ['site' => $node->vpn_site_id, 'firewall' => $node->firewall_id, 'error' => $e->getMessage()]);
    }

    /** Add a new device's peer to every secondary. A node that fails is marked out of sync (sync() retries). */
    public static function addPeer(VpnSite $site, array $peer): void
    {
        foreach (self::nodes($site) as $node) {
            if (!$node->isReady()) {
                continue; // a pending node gets every peer when it's built
            }
            try {
                VpnManager::driverFor($node->firewall)->addPeer($node->tunnel, $peer);
            } catch (\Throwable $e) {
                self::fail($node, 'out_of_sync', $e);
            }
        }
    }

    /** Remove peers from every secondary. A node that fails is marked out of sync (sync() removes them later). */
    public static function removePeers(VpnSite $site, array $publicKeys): void
    {
        if (!$publicKeys) {
            return;
        }
        foreach (self::nodes($site) as $node) {
            if (!$node->tunnel) {
                continue;
            }
            try {
                VpnManager::driverFor($node->firewall)->removePeers($node->tunnel, $publicKeys);
            } catch (\Throwable $e) {
                self::fail($node, 'out_of_sync', $e);
            }
        }
    }

    /**
     * Bring one secondary in line: build the tunnel if it's missing, put back the shared key if it changed, add the
     * devices it lacks and remove the cfbvpn- peers PFCentral no longer knows.
     *
     * @return string[] what was done
     */
    public static function syncNode(VpnSite $site, VpnSiteNode $node): array
    {
        $log = [];
        try {
            if (!$site->tunnel_private_key || !$site->wan_if || !$site->listen_port) {
                throw new VpnException('PFCentral doesn\'t have this site\'s HA settings yet. Use "Make this VPN highly available" on the VPN site page.');
            }
            $fw = $node->firewall;
            if (!$fw->isPfSense()) {
                throw new VpnException('High availability for the VPN is available for pfSense firewalls only.');
            }
            $driver = VpnManager::driverFor($fw);
            $tunnel = $node->tunnel ? collect($driver->tunnels())->firstWhere('ref', $node->tunnel) : null;
            if (!$tunnel) {
                $r = $driver->setup(self::input($site));
                $node->update(['tunnel' => $r['ref']]);
                $log[] = "{$fw->name}: WireGuard built with the shared key (" . implode('; ', $r['log']) . ')';
                $tunnel = collect($driver->tunnels())->firstWhere('ref', $r['ref']);
            }
            if ($tunnel && ($tunnel['public_key'] ?? '') !== $site->server_public_key) {
                $driver->setTunnelKey($node->tunnel, $site->tunnel_private_key);
                $log[] = "{$fw->name}: the tunnel's key had changed; the shared key was put back";
            }

            $devices = VpnDevice::where('vpn_site_id', $site->id)->whereNull('revoked_at')->get();
            $want = $devices->keyBy('public_key');
            $have = collect($driver->peers($node->tunnel));
            $haveKeys = $have->pluck('public_key')->flip();
            $doomed = $have->filter(fn ($p) => str_starts_with($p['name'], WireGuard::PEER_PREFIX) && !isset($want[$p['public_key']]))->pluck('public_key')->all();
            if ($doomed) {
                $n = $driver->removePeers($node->tunnel, $doomed);
                $log[] = "{$fw->name}: {$n} old device(s) removed";
            }
            $added = 0;
            $missingKey = [];
            foreach ($devices as $d) {
                if (isset($haveKeys[$d->public_key])) {
                    continue;
                }
                if (!$d->preshared_key) {
                    $missingKey[] = $d->name;
                    continue;
                }
                $driver->addPeer($node->tunnel, [
                    'name' => $d->peerName(), 'public_key' => $d->public_key, 'preshared_key' => $d->preshared_key,
                    'address' => $d->address, 'label' => trim(($d->user?->upn ?? '') . ' ' . $d->name),
                ]);
                $added++;
            }
            if ($added) {
                $log[] = "{$fw->name}: {$added} device(s) added";
            }
            if ($missingKey) {
                throw new VpnException('PFCentral has no preshared key for ' . implode(', ', $missingKey) . ', so they can\'t be copied to ' . $fw->name . '. Use "Make this VPN highly available" again to read the keys from the primary.');
            }
            $node->update(['status' => 'ready', 'last_error' => null, 'synced_at' => now()]);
        } catch (\Throwable $e) {
            self::fail($node, $node->tunnel ? 'out_of_sync' : 'error', $e);
            throw $e;
        }
        return $log;
    }

    /**
     * Check every secondary of an HA site (and that the primary still has the shared key). Errors are recorded on the
     * node rows, not thrown.
     *
     * @return string[] what was done
     */
    public static function syncSite(VpnSite $site): array
    {
        $site->loadMissing('firewall');
        $log = [];
        try {
            $t = collect(VpnManager::driverFor($site->firewall)->tunnels())->firstWhere('ref', $site->tunnel);
            $problem = !$t ? "The tunnel {$site->tunnel} is gone from the primary ({$site->firewall->name})."
                : (($t['public_key'] ?? '') !== $site->server_public_key ? "The tunnel's key on the primary ({$site->firewall->name}) was changed outside PFCentral, so devices can't connect to it. Use \"Sync now\" to put the shared key back." : null);
            $site->update(['last_error' => $problem]);
        } catch (\Throwable $e) {
            Log::warning('VPN HA: the primary could not be checked', ['site' => $site->id, 'error' => $e->getMessage()]);
        }
        foreach (self::nodes($site) as $node) {
            try {
                $log = array_merge($log, self::syncNode($site, $node));
            } catch (\Throwable) {
                // recorded on the node
            }
        }
        return $log;
    }

    /** "Sync now" also puts the shared key back on the primary if someone changed it. */
    public static function repairPrimary(VpnSite $site): ?string
    {
        $driver = VpnManager::driverFor($site->firewall);
        $t = collect($driver->tunnels())->firstWhere('ref', $site->tunnel);
        if ($t && ($t['public_key'] ?? '') !== $site->server_public_key && $site->tunnel_private_key) {
            $driver->setTunnelKey($site->tunnel, $site->tunnel_private_key);
            $site->update(['last_error' => null]);
            return "{$site->firewall->name}: the tunnel's key had changed; the shared key was put back";
        }
        return null;
    }

    /** @var (\Closure(Firewall): array)|null tests replace how the primary's firewall rules are read */
    public static ?\Closure $ruleReader = null;

    /** The LAN interface the VPN was set up for, from the primary's "CFBTEL VPN: allow <if> network" rule. */
    public static function guessLan(Firewall $fw): string
    {
        try {
            $rules = self::$ruleReader ? (self::$ruleReader)($fw)
                : ((new PfSenseApiService($fw))->setApiTimeout(20)->get('/firewall/rules', ['limit' => 0])['data'] ?? []);
            foreach (is_array($rules) ? $rules : [] as $r) {
                if (preg_match('/^CFBTEL VPN: allow ([a-z0-9_]{1,20}) network$/i', (string) ($r['descr'] ?? ''), $m)) {
                    return $m[1];
                }
            }
        } catch (\Throwable) {
            // fall back to LAN
        }
        return 'lan';
    }

    /** The HA pair whose primary runs this single-firewall VPN site, if any. */
    public static function pairOf(VpnSite $site): ?HaCluster
    {
        $m = \App\Models\HaClusterMember::where('firewall_id', $site->firewall_id)->where('role', \App\Models\HaClusterMember::PRIMARY)->first();
        $cluster = $m ? HaCluster::with('members.firewall')->find($m->ha_cluster_id) : null;
        return $cluster && $cluster->secondaryFirewalls()->isNotEmpty() ? $cluster : null;
    }

    /**
     * Make the keys the same without asking: a working VPN on the primary of an HA pair is copied to the other nodes,
     * with the pair's WAN CARP VIP and the LAN the VPN was set up for. Null when there's nothing to do.
     *
     * @return array{log: string[], errors: string[]}|null
     */
    public static function autoConvert(VpnSite $site, string $actor = 'system'): ?array
    {
        $site->loadMissing('firewall');
        if (!$site->isReady() || $site->tunnel_private_key || !$site->firewall?->isPfSense()) {
            return null;
        }
        $cluster = $site->ha_cluster_id ? HaCluster::with('members.firewall')->find($site->ha_cluster_id) : self::pairOf($site);
        if (!$cluster) {
            return null;
        }
        $wan = collect(self::carpVips($site->firewall))->where('interface', 'wan')->values();
        if ($wan->count() !== 1) {
            throw new VpnException($wan->isEmpty()
                ? "{$site->firewall->name} has no CARP VIP on the WAN interface, so devices couldn't follow a failover. Add one (Firewall → Virtual IPs)."
                : "{$site->firewall->name} has several WAN CARP VIPs: pick the one devices connect to with \"Make this VPN highly available\" on the VPN page.");
        }
        return self::convert($site, $cluster, ['lan' => self::guessLan($site->firewall), 'wan' => 'wan', 'vip' => $wan[0]['address']], $actor);
    }

    /**
     * Turn a working single-firewall VPN site into an HA site: keep the primary's key (devices keep working), read the
     * tunnel key and the devices' preshared keys from it once, allow WireGuard on the WAN CARP VIP there, then build
     * the same tunnel with the same devices on every other node.
     *
     * @param array{lan: string, wan: string, vip: string} $input
     * @return array{log: string[], errors: string[]}
     */
    public static function convert(VpnSite $site, HaCluster $cluster, array $input, string $actor): array
    {
        $site->loadMissing('firewall');
        $driver = VpnManager::driverFor($site->firewall);
        $tunnel = collect($driver->tunnels())->firstWhere('ref', $site->tunnel);
        if (!$tunnel) {
            throw new VpnException("The tunnel {$site->tunnel} wasn't found on {$site->firewall->name}.");
        }
        $secrets = $driver->tunnelSecrets($site->tunnel);
        if (WireGuard::publicKey($secrets['private_key']) !== $site->server_public_key) {
            throw new VpnException('The key read from the firewall doesn\'t match this site\'s tunnel. Nothing was changed.');
        }
        $log = [];
        $missing = [];
        foreach (VpnDevice::where('vpn_site_id', $site->id)->whereNull('revoked_at')->get() as $d) {
            if (isset($secrets['preshared'][$d->public_key])) {
                $d->update(['preshared_key' => $secrets['preshared'][$d->public_key]]);
            } else {
                $missing[] = $d->name;
            }
        }
        if ($missing) {
            throw new VpnException('These devices have no preshared key on the firewall, so they can\'t be copied: ' . implode(', ', $missing) . '. Remove them (their owners add them again), then try again. Nothing was changed.');
        }
        $site->update([
            'ha_cluster_id' => $cluster->id, 'tunnel_private_key' => $secrets['private_key'],
            'lan_if' => $input['lan'], 'wan_if' => $input['wan'], 'listen_port' => (int) $tunnel['listen_port'], 'carp_vip' => $input['vip'],
        ]);
        $log[] = 'The primary\'s tunnel key and ' . count($secrets['preshared']) . ' preshared key(s) are kept (encrypted) in PFCentral';
        foreach ($driver->haRules(['wan' => $input['wan'], 'listen_port' => (int) $tunnel['listen_port'], 'subnet' => $site->subnet, 'vip' => $input['vip']]) as $l) {
            $log[] = "{$site->firewall->name}: {$l}";
        }
        $errors = [];
        foreach (self::nodes($site) as $node) {
            try {
                $log = array_merge($log, self::syncNode($site, $node));
            } catch (\Throwable $e) {
                $errors[] = "{$node->firewall->name}: {$e->getMessage()}";
            }
        }
        VpnAuditLog::record($site->company_id, $actor, "vpn_made_ha {$site->firewall->name} ({$cluster->name}, VIP {$input['vip']})");
        return ['log' => $log, 'errors' => $errors];
    }
}
