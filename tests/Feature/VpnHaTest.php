<?php

namespace Tests\Feature;

require_once __DIR__ . '/VpnModuleTest.php'; // FakeWireGuard

use App\Models\Company;
use App\Models\Firewall;
use App\Models\HaCluster;
use App\Models\User;
use App\Models\Vpn\VpnDevice;
use App\Models\Vpn\VpnSite;
use App\Models\Vpn\VpnSiteNode;
use App\Models\Vpn\VpnUser;
use App\Services\Vpn\VpnHa;
use App\Services\Vpn\VpnLive;
use App\Services\Vpn\VpnManager;
use App\Services\Vpn\WireGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** WireGuard on a pfSense HA pair: the same tunnel, key and devices on every node. */
class VpnHaTest extends TestCase
{
    use RefreshDatabase;

    private const VIP = '203.0.113.10';

    /** @var array<int, FakeWireGuard> firewall id => fake firewall */
    private array $fw = [];
    private Company $acme;
    private User $admin;
    private Firewall $a;
    private Firewall $b;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('x', 32))]);
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->acme = Company::create(['name' => 'Acme']);
        $this->admin = User::create(['name' => 'Global', 'email' => 'global@example.test', 'password' => 'password', 'role' => 'admin', 'company_id' => null]);
        $this->admin->forceFill(['email_verified_at' => now()])->save();
        $this->a = $this->firewall('HQ-A');
        $this->b = $this->firewall('HQ-B');
        VpnManager::resolveDriversWith(fn (Firewall $f) => $this->fw[$f->id]);
        VpnHa::$vipReader = fn (Firewall $f) => [
            ['interface' => 'wan', 'address' => self::VIP, 'vhid' => 1, 'status' => $f->id === $this->a->id ? 'master' : 'backup', 'descr' => 'WAN VIP'],
            ['interface' => 'lan', 'address' => '192.168.1.1', 'vhid' => 2, 'status' => $f->id === $this->a->id ? 'master' : 'backup', 'descr' => 'LAN VIP'],
        ];
    }

    protected function tearDown(): void
    {
        VpnManager::resolveDriversWith(null);
        VpnHa::$vipReader = null;
        VpnHa::$ruleReader = null;
        parent::tearDown();
    }

    private function firewall(string $name, string $os = 'pfsense'): Firewall
    {
        $f = Firewall::create(['name' => $name, 'company_id' => $this->acme->id, 'url' => 'https://' . strtolower($name) . '.example.test', 'os_type' => $os, 'auth_method' => 'basic', 'api_key' => 'u', 'api_secret' => 'p', 'netgate_id' => strtolower($name)]);
        $this->fw[$f->id] = new FakeWireGuard();
        return $f;
    }

    private function pair(): HaCluster
    {
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'HQ pair', 'primary' => $this->a->id, 'secondaries' => [$this->b->id]])
            ->assertRedirect()->assertSessionHas('success');
        return HaCluster::firstOrFail();
    }

    private function setupHa(): VpnSite
    {
        $cluster = $this->pair();
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/ha/{$cluster->id}/enable")->assertRedirect();
        $site = VpnSite::firstOrFail();
        $this->assertSame($cluster->id, $site->ha_cluster_id);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/vpn/sites/{$site->id}")->assertOk()
            ->assertSee('Create WireGuard on every node')->assertSee(self::VIP);
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/sites/{$site->id}/setup", [
            'lan' => 'lan', 'wan' => 'wan', 'port' => 51820, 'subnet' => '10.0.70.0/24', 'endpoint_host' => self::VIP, 'vip' => self::VIP,
        ])->assertRedirect()->assertSessionHas('success');
        return $site->fresh();
    }

    private function person(string $name): VpnUser
    {
        return VpnUser::create(['company_id' => $this->acme->id, 'auth_type' => 'local', 'source' => 'manual', 'upn' => strtolower($name) . '@example.test', 'name' => $name]);
    }

    private function nodeOf(VpnSite $site): VpnSiteNode
    {
        return VpnSiteNode::where('vpn_site_id', $site->id)->firstOrFail();
    }

    public function test_setup_builds_the_same_tunnel_and_key_on_every_node(): void
    {
        $site = $this->setupHa();
        [$ta] = $this->fw[$this->a->id]->tunnels;
        [$tb] = $this->fw[$this->b->id]->tunnels;
        $this->assertSame($ta['public_key'], $tb['public_key']);
        $this->assertSame($site->server_public_key, $tb['public_key']);
        $this->assertSame(WireGuard::publicKey($site->tunnel_private_key), $site->server_public_key);
        $this->assertSame([self::VIP], $this->fw[$this->a->id]->haRules);
        $this->assertSame([self::VIP], $this->fw[$this->b->id]->haRules);
        $this->assertSame('ready', $this->nodeOf($site)->status);
        $this->assertSame('wan', $site->wan_if);
        // The key is stored encrypted, never in clear.
        $raw = \DB::table('vpn_sites')->where('id', $site->id)->value('tunnel_private_key');
        $this->assertStringNotContainsString($site->tunnel_private_key, $raw);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/vpn")->assertOk()->assertSee('HQ pair')->assertSee('HQ-A (primary) + HQ-B');
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/vpn/sites/{$site->id}")->assertOk()->assertSee('Nodes')->assertSee('in sync')->assertSee('Sync now');
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha")->assertOk()->assertSee('HQ pair')->assertSee('New HA pair');
    }

    public function test_devices_go_to_every_node_and_an_offline_node_catches_up(): void
    {
        $site = $this->setupHa();
        $vpn = app(VpnManager::class);
        $ann = $this->person('Ann');
        $first = $vpn->addDevice($ann, $site, 'Laptop', WireGuard::keyPair()['public'])['device'];
        $this->assertCount(1, $this->fw[$this->a->id]->peers);
        $this->assertCount(1, $this->fw[$this->b->id]->peers);
        $this->assertNotNull($first->fresh()->preshared_key);
        $this->assertSame($this->fw[$this->a->id]->peers[0]['preshared_key'], $this->fw[$this->b->id]->peers[0]['preshared_key']);

        // The secondary is down: the device still works on the primary; the node is marked out of sync.
        $this->fw[$this->b->id]->down = true;
        $second = $vpn->addDevice($ann, $site, 'Phone', WireGuard::keyPair()['public'])['device'];
        $vpn->removeDevice($first->fresh(), 'test');
        $this->assertCount(1, $this->fw[$this->a->id]->peers);
        $this->assertSame('out_of_sync', $this->nodeOf($site)->status);

        // Back up: the sync adds the missing device and removes the old one.
        $this->fw[$this->b->id]->down = false;
        $vpn->sync($this->acme);
        $this->assertSame('ready', $this->nodeOf($site)->status);
        $this->assertSame([$second->public_key], array_column($this->fw[$this->b->id]->peers, 'public_key'));
    }

    public function test_a_changed_key_on_a_node_is_put_back(): void
    {
        $site = $this->setupHa();
        $node = $this->nodeOf($site);
        $this->fw[$this->b->id]->setTunnelKey($node->tunnel, WireGuard::keyPair()['private']);
        app(VpnManager::class)->sync($this->acme);
        $this->assertSame($site->server_public_key, $this->fw[$this->b->id]->tunnels[0]['public_key']);

        // On the primary it's flagged, and "Sync now" puts it back.
        $this->fw[$this->a->id]->setTunnelKey($site->tunnel, WireGuard::keyPair()['private']);
        app(VpnManager::class)->sync($this->acme);
        $this->assertStringContainsString('changed outside PFCentral', $site->fresh()->last_error);
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/sites/{$site->id}/ha-sync")->assertRedirect()->assertSessionHas('success');
        $this->assertSame($site->server_public_key, $this->fw[$this->a->id]->tunnels[0]['public_key']);
        $this->assertNull($site->fresh()->last_error);
    }

    public function test_an_existing_vpn_is_made_highly_available_without_new_device_setup(): void
    {
        // Today: VPN on HQ-A alone with a device, and HQ-B with its own empty tunnel and a different key.
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/firewalls/{$this->a->id}/enable")->assertRedirect();
        $site = VpnSite::firstOrFail();
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/sites/{$site->id}/setup", [
            'lan' => 'lan', 'wan' => 'wan', 'port' => 51820, 'subnet' => '10.0.70.0/24', 'endpoint_host' => 'vpn.example.test',
        ])->assertRedirect();
        $site->refresh();
        $device = app(VpnManager::class)->addDevice($this->person('Ann'), $site, 'Laptop', WireGuard::keyPair()['public'])['device'];
        $this->assertNull($device->fresh()->preshared_key); // single sites don't keep it
        $this->fw[$this->b->id]->setup(['listen_port' => 51820, 'subnet' => '10.0.70.0/24', 'lan' => 'lan', 'wan' => 'wan']);
        $this->assertNotSame($site->server_public_key, $this->fw[$this->b->id]->tunnels[0]['public_key']);

        // A pair saved by an older version (saving one now copies the VPN at once): the manual way.
        $cluster = HaCluster::create(['company_id' => $this->acme->id, 'name' => 'HQ pair']);
        \App\Models\HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $this->a->id, 'role' => 'primary']);
        \App\Models\HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $this->b->id, 'role' => 'secondary', 'position' => 1]);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha?check={$cluster->id}")->assertOk()->assertSee('Make the keys the same now</button>', false);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/vpn/sites/{$site->id}")->assertOk()->assertSee('Make this VPN highly available');
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/sites/{$site->id}/make-ha", ['lan' => 'lan', 'wan' => 'wan', 'vip' => self::VIP])
            ->assertRedirect()->assertSessionHas('success');

        $site->refresh();
        $this->assertSame($cluster->id, $site->ha_cluster_id);
        $this->assertSame($site->server_public_key, $this->fw[$this->b->id]->tunnels[0]['public_key']); // the primary's key kept
        $this->assertSame([$device->public_key], array_column($this->fw[$this->b->id]->peers, 'public_key'));
        $this->assertSame($this->fw[$this->a->id]->peers[0]['preshared_key'], $this->fw[$this->b->id]->peers[0]['preshared_key']);
        $this->assertNotNull($device->fresh()->preshared_key);
        $this->assertSame([self::VIP], $this->fw[$this->a->id]->haRules);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha?check={$cluster->id}")->assertOk()->assertSee("Looks good")->assertDontSee('Make the keys the same now</button>', false);
    }

    /** VPN on HQ-A alone with one device; HQ-B has its own CFBTEL VPN tunnel with another key (and a stale peer). */
    private function singleSiteAndMismatchedSecondary(): array
    {
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/firewalls/{$this->a->id}/enable")->assertRedirect();
        $site = VpnSite::firstOrFail();
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/vpn/sites/{$site->id}/setup", [
            'lan' => 'opt1', 'wan' => 'wan', 'port' => 51820, 'subnet' => '10.0.70.0/24', 'endpoint_host' => self::VIP,
        ])->assertRedirect();
        $site->refresh();
        $device = app(VpnManager::class)->addDevice($this->person('Ann'), $site, 'Laptop', WireGuard::keyPair()['public'])['device'];
        $r = $this->fw[$this->b->id]->setup(['listen_port' => 51820, 'subnet' => '10.0.70.0/24', 'lan' => 'opt1', 'wan' => 'wan']);
        $this->fw[$this->b->id]->addPeer($r['ref'], ['name' => 'cfbvpn-999', 'public_key' => WireGuard::keyPair()['public'], 'preshared_key' => WireGuard::presharedKey(), 'address' => '10.0.70.9', 'label' => 'old']);
        VpnHa::$ruleReader = fn (Firewall $f) => [['descr' => 'CFBTEL VPN: DNS to firewall'], ['descr' => 'CFBTEL VPN: allow opt1 network']];
        return [$site, $device];
    }

    private function assertSameKeyEverywhere(VpnSite $site, VpnDevice $device): void
    {
        $site->refresh();
        $this->assertNotNull($site->tunnel_private_key);
        $this->assertSame($site->server_public_key, $this->fw[$this->b->id]->tunnels[0]['public_key']);
        $this->assertSame([$device->public_key], array_column($this->fw[$this->b->id]->peers, 'public_key')); // stale peer gone
        $this->assertSame('opt1', $site->lan_if);
        $this->assertSame(self::VIP, $site->carp_vip);
        $this->assertSame('opt1', $this->fw[$this->b->id]->setups[1]['lan']);
    }

    public function test_saving_a_pair_makes_the_keys_the_same_automatically(): void
    {
        [$site, $device] = $this->singleSiteAndMismatchedSecondary();
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'HQ pair', 'primary' => $this->a->id, 'secondaries' => [$this->b->id]])
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, 'same key and devices on every node'));
        $this->assertSameKeyEverywhere($site, $device);
    }

    public function test_the_sync_makes_the_keys_the_same_when_the_secondary_was_down(): void
    {
        [$site, $device] = $this->singleSiteAndMismatchedSecondary();
        $this->fw[$this->b->id]->down = true;
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'HQ pair', 'primary' => $this->a->id, 'secondaries' => [$this->b->id]])
            ->assertRedirect()->assertSessionHas('warning');
        $this->assertNotSame($site->fresh()->server_public_key, $this->fw[$this->b->id]->tunnels[0]['public_key']);

        $this->fw[$this->b->id]->down = false;
        app(VpnManager::class)->sync($this->acme);
        $this->assertSameKeyEverywhere($site, $device);
        $this->assertSame('ready', $this->nodeOf($site)->status);
    }

    public function test_the_check_button_makes_the_keys_the_same(): void
    {
        [$site, $device] = $this->singleSiteAndMismatchedSecondary();
        // A pair saved by an older version: nothing copied yet.
        $cluster = HaCluster::create(['company_id' => $this->acme->id, 'name' => 'HQ pair']);
        \App\Models\HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $this->a->id, 'role' => 'primary']);
        \App\Models\HaClusterMember::create(['ha_cluster_id' => $cluster->id, 'firewall_id' => $this->b->id, 'role' => 'secondary', 'position' => 1]);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha?check={$cluster->id}")->assertOk()->assertSee('Make the keys the same now</button>', false);
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha/{$cluster->id}/match-keys")->assertRedirect()->assertSessionHas('success');
        $this->assertSameKeyEverywhere($site, $device);
    }

    public function test_live_status_shows_the_node_a_device_is_connected_through(): void
    {
        $site = $this->setupHa();
        $d = app(VpnManager::class)->addDevice($this->person('Ann'), $site, 'Laptop', WireGuard::keyPair()['public'])['device'];
        $this->fw[$this->a->id]->live[$d->public_key] = ['handshake' => time() - 600, 'endpoint' => '198.51.100.7:4000', 'rx' => 1, 'tx' => 2];
        $this->fw[$this->b->id]->live[$d->public_key] = ['handshake' => time() - 5, 'endpoint' => '198.51.100.7:4000', 'rx' => 3, 'tx' => 4];
        Cache::flush();
        $live = (new VpnLive())->site($site->fresh('firewall'));
        $this->assertTrue($live['ok']);
        $this->assertSame('HQ-B', $live['peers'][$d->id]['node']);
        $this->assertSame(3, $live['peers'][$d->id]['rx']);

        // The primary is down: the secondary still answers.
        $this->fw[$this->a->id]->down = true;
        Cache::flush();
        $this->assertTrue((new VpnLive())->site($site->fresh('firewall'))['ok']);
    }

    public function test_changing_the_primary_moves_the_vpn_site(): void
    {
        $site = $this->setupHa();
        $cluster = HaCluster::firstOrFail();
        $tunnelB = $this->nodeOf($site)->tunnel;
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha/{$cluster->id}", ['name' => 'HQ pair', 'primary' => $this->b->id, 'secondaries' => [$this->a->id]])
            ->assertRedirect()->assertSessionHas('success');
        $site->refresh();
        $this->assertSame($this->b->id, $site->firewall_id);
        $this->assertSame($tunnelB, $site->tunnel);
        $this->assertSame($this->a->id, $this->nodeOf($site)->firewall_id);
        app(VpnManager::class)->sync($this->acme);
        $this->assertSame('ready', $this->nodeOf($site)->status);
    }

    public function test_pairs_that_already_exist_on_the_firewalls_are_found(): void
    {
        $branch = $this->firewall('Branch');
        $reader = VpnHa::$vipReader;
        VpnHa::$vipReader = fn (Firewall $f) => $f->id === $branch->id
            ? [['interface' => 'wan', 'address' => '198.51.100.20', 'vhid' => 1, 'status' => 'master', 'descr' => '']]
            : ($f->id === $this->b->id
                // HQ-B is MASTER here (the primary failed over), so it's suggested as the primary.
                ? array_map(fn ($v) => ['status' => 'master'] + $v, $reader($f))
                : array_map(fn ($v) => ['status' => 'backup'] + $v, $reader($f)));

        $page = $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha")->assertOk()
            ->assertSee('Save this pair</button>', false)->assertSee('HQ-B</strong> (primary, MASTER) + HQ-A', false)->assertSee('value="HQ HA"', false)
            ->assertSee(self::VIP . ' (WAN)');
        $this->assertStringNotContainsString('Branch</strong>', $page->getContent());

        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'HQ HA', 'primary' => $this->b->id, 'secondaries' => [$this->a->id]])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame($this->b->id, HaCluster::firstOrFail()->primaryFirewall()->id);
        $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha")->assertOk()->assertDontSee('Save this pair</button>', false);
    }

    public function test_firewalls_that_cant_be_read_are_explained(): void
    {
        $this->firewall('Lab');
        VpnHa::$vipReader = function (Firewall $f) {
            throw match ($f->name) {
                'HQ-A' => new \Exception('pfSense REST API is not installed or unreachable (HTTP 404). Please ensure pfSense-pkg-RESTAPI (pfRest) is installed on the firewall.', 404),
                'HQ-B' => new \Exception('cURL error 90: SSL: public key does not match pinned public key (see https://curl.se/libcurl/c/libcurl-errors.html) for https://198.51.100.5:1111/api/v2/firewall/virtual_ips'),
                default => new \Exception('cURL error 28: Failed to connect to 198.51.100.6 port 1111 after 10002 ms: Timeout was reached'),
            };
        };
        $html = $this->actingAs($this->admin)->get("/companies/{$this->acme->id}/ha")->assertOk()
            ->assertSee("PFCentral couldn't read 3 firewalls", false)
            ->assertSee('pfREST v2')->assertSee('HTTPS certificate changed')->assertSee('didn&#039;t answer', false)
            ->assertSee('No pairs found')->getContent();
        $this->assertStringNotContainsString('curl.se/libcurl', $html);
    }

    public function test_pairs_are_checked(): void
    {
        $opn = $this->firewall('Branch', 'opnsense');
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'Mixed', 'primary' => $this->a->id, 'secondaries' => [$opn->id]])
            ->assertSessionHasErrors('primary');
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'Self', 'primary' => $this->a->id, 'secondaries' => [$this->a->id]])
            ->assertSessionHasErrors('secondaries');

        // A secondary with its own VPN devices would lose them.
        $site = VpnSite::create(['company_id' => $this->acme->id, 'firewall_id' => $this->b->id, 'status' => 'ready', 'tunnel' => 'tun_wg0', 'server_public_key' => WireGuard::keyPair()['public'], 'subnet' => '10.0.71.0/24', 'endpoint' => 'b.example.test:51820', 'dns' => '10.0.71.1']);
        VpnDevice::create(['vpn_user_id' => $this->person('Bob')->id, 'vpn_site_id' => $site->id, 'name' => 'PC', 'public_key' => WireGuard::keyPair()['public'], 'address' => '10.0.71.2']);
        $this->actingAs($this->admin)->post("/companies/{$this->acme->id}/ha", ['name' => 'HQ', 'primary' => $this->a->id, 'secondaries' => [$this->b->id]])
            ->assertSessionHasErrors('secondaries');

        // Other companies' admins can't see or change them.
        $other = Company::create(['name' => 'Other']);
        $theirs = User::create(['name' => 'Other IT', 'email' => 'it@other.example.test', 'password' => 'password', 'role' => 'admin', 'company_id' => $other->id]);
        $theirs->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($theirs)->post("/companies/{$this->acme->id}/ha", ['name' => 'X', 'primary' => $this->a->id, 'secondaries' => [$this->b->id]])->assertStatus(403);
    }

    public function test_pfsense_driver_points_the_wan_rule_and_nat_at_the_carp_vip_and_reads_the_keys(): void
    {
        $k = WireGuard::keyPair();
        $peer = WireGuard::keyPair()['public'];
        $psk = WireGuard::presharedKey();
        $base = 'https://hq-a.example.test/api/v2';
        Http::fake([
            "{$base}/firewall/rules*" => Http::response(['data' => [['descr' => 'CFBTEL VPN: WireGuard']]]),
            "{$base}/firewall/rule" => Http::response(['data' => []]),
            "{$base}/firewall/nat/outbound/mode*" => Http::response(['data' => ['mode' => 'hybrid']]),
            "{$base}/firewall/nat/outbound/mappings*" => Http::response(['data' => [['id' => 3, 'descr' => 'CFBTEL VPN: outbound NAT', 'target' => 'wan:ip']]]),
            "{$base}/firewall/nat/outbound/mapping" => Http::response(['data' => []]),
            "{$base}/firewall/apply" => Http::response(['data' => []]),
            "{$base}/diagnostics/command_prompt" => Http::response(['data' => ['output' => "{$k['private']}\n---\n{$peer}\t{$psk}\n"]]),
        ]);
        $driver = new \App\Services\Vpn\PfSenseWireGuardDriver(new \App\Services\PfSenseApiService($this->a));
        $log = $driver->haRules(['wan' => 'wan', 'listen_port' => 51820, 'subnet' => '10.0.70.0/24', 'vip' => self::VIP]);
        $this->assertStringContainsString('CARP VIP', implode(' ', $log));
        $sent = collect(Http::recorded())->map(fn ($r) => $r[0]);
        $rule = $sent->first(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/firewall/rule'));
        $this->assertSame(self::VIP, $rule['destination']);
        $this->assertSame('CFBTEL VPN: WireGuard (CARP VIP)', $rule['descr']);
        $nat = $sent->first(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/firewall/nat/outbound/mapping'));
        $this->assertSame(['id' => 3, 'target' => self::VIP, 'target_subnet' => 32], $nat->data());

        $secrets = $driver->tunnelSecrets('tun_wg0');
        $this->assertSame($k['private'], $secrets['private_key']);
        $this->assertSame([$peer => $psk], $secrets['preshared']);
        $cmd = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn ($r) => str_ends_with($r->url(), '/diagnostics/command_prompt'));
        $this->assertSame('env PATH=/usr/local/bin:/usr/bin:/bin wg show tun_wg0 private-key; echo ---; env PATH=/usr/local/bin:/usr/bin:/bin wg show tun_wg0 preshared-keys', $cmd['command']);
    }

    public function test_secrets_are_parsed_from_wg_show(): void
    {
        $k = WireGuard::keyPair();
        $peer = WireGuard::keyPair()['public'];
        $psk = WireGuard::presharedKey();
        $out = WireGuard::parseSecrets("{$k['private']}\n---\n{$peer}\t{$psk}\n" . WireGuard::keyPair()['public'] . "\t(none)\n");
        $this->assertSame($k['private'], $out['private_key']);
        $this->assertSame([$peer => $psk], $out['preshared']);
        $this->expectException(\App\Services\Vpn\VpnException::class);
        WireGuard::parseSecrets("error: no such device\n---\n");
    }
}
