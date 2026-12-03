@php
    $btn = 'inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700';
    $btn2 = 'inline-flex items-center px-4 py-2 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest hover:bg-gray-50 dark:hover:bg-gray-600';
    $btnRed = 'inline-flex items-center px-3 py-1.5 bg-red-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-red-500';
    $card = 'bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg p-6 text-gray-900 dark:text-gray-100';
    $input = 'mt-1 block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm';
    $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
    $fw = $site->firewall;
    $ifOpts = function ($sel) use ($interfaces) {
        return collect($interfaces ?? [])->map(fn ($i) => '<option value="' . e($i['id']) . '"' . ($i['id'] === $sel ? ' selected' : '') . '>' . e($i['descr']) . ' (' . e($i['id']) . ($i['ipaddr'] ? ' ' . e($i['ipaddr']) . ($i['subnet'] ? '/' . e($i['subnet']) : '') : '') . ')</option>')->implode('');
    };
    $lanDefault = collect($interfaces ?? [])->firstWhere('id', 'lan')['id'] ?? (collect($interfaces ?? [])->first(fn ($i) => $i['id'] !== 'wan')['id'] ?? 'lan');
    $cluster = $cluster ?? null;
    $nodes = $nodes ?? collect();
    $carpVips = collect($carpVips ?? [])->sortBy(fn ($v) => $v['interface'] === 'wan' ? 0 : 1)->values();
    $vipOpts = function ($sel) use ($carpVips) {
        return $carpVips->map(fn ($v) => '<option value="' . e($v['address']) . '"' . ($v['address'] === $sel ? ' selected' : '') . '>' . e($v['address']) . ' – ' . e(strtoupper($v['interface'])) . ($v['vhid'] ? ' VHID ' . e($v['vhid']) : '') . ($v['descr'] ? ' (' . e($v['descr']) . ')' : '') . ($v['status'] ? ' · ' . e(strtoupper($v['status'])) : '') . '</option>')->implode('');
    };
    $vipDefault = $carpVips->firstWhere('interface', 'wan')['address'] ?? null;
    $nodeBadge = fn ($st) => match ($st) {
        'ready' => '<span class="text-green-600 dark:text-green-400 font-semibold">in sync</span>',
        'pending' => '<span class="text-gray-500">not built yet</span>',
        'out_of_sync' => '<span class="text-yellow-600 dark:text-yellow-400 font-semibold">out of sync</span>',
        default => '<span class="text-red-600 dark:text-red-400 font-semibold">error</span>',
    };
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ $site->isHa() && $cluster ? $cluster->name . ' (HA pair)' : $fw->name }} – VPN</h2>
        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            <a href="{{ route('vpn.company', $company) }}" class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400">← {{ $company->name }} VPN</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('vpn.admin._notices')
            @if($log)
                <div class="{{ $card }}"><ul class="text-sm space-y-1">@foreach($log as $l)<li>✓ {{ $l }}</li>@endforeach</ul></div>
            @endif

            <div class="{{ $card }}">
                <p class="text-sm">{{ $fw->os_display_name }} · {{ $fw->url }} · status: <strong>{{ $site->status }}</strong></p>
                @if($site->isHa() && $cluster)
                    <p class="mt-1 text-sm">High availability: <strong>{{ $cluster->describe() }}</strong>@if($site->carp_vip) · devices connect to the WAN CARP VIP <strong>{{ $site->carp_vip }}</strong>@endif</p>
                @elseif($cluster)
                    <p class="mt-1 text-sm">This firewall is the primary of the HA pair <strong>{{ $cluster->name }}</strong> ({{ $cluster->describe() }}).</p>
                @endif
                @if($site->last_error)<p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $site->last_error }}</p>@endif
                @if($readError)<p class="mt-2 text-sm text-red-600 dark:text-red-400">Couldn't read the firewall: {{ $readError }}</p>@endif
            </div>

            @if($site->isReady())
                <div class="{{ $card }}">
                    <h3 class="text-lg font-bold mb-3">WireGuard on this firewall</h3>
                    <dl class="grid grid-cols-3 gap-2 text-sm mb-4">
                        <dt class="text-gray-500">Tunnel</dt><dd class="col-span-2">{{ $site->tunnel_name }} ({{ $site->tunnel }})</dd>
                        <dt class="text-gray-500">VPN network</dt><dd class="col-span-2">{{ $site->subnet }}</dd>
                        <dt class="text-gray-500">Routed through the VPN</dt><dd class="col-span-2">{{ $site->allowed_ips }} (full tunnel)</dd>
                        <dt class="text-gray-500">Devices</dt><dd class="col-span-2">{{ $site->devices()->whereNull('revoked_at')->count() }}</dd>
                    </dl>
                    @if($canManage)
                        <form method="POST" action="{{ route('vpn.site.settings', [$company, $site]) }}" class="space-y-3 max-w-lg">@csrf
                            <label class="{{ $label }}">Endpoint (host:port devices connect to)<input name="endpoint" value="{{ old('endpoint', $site->endpoint) }}" class="{{ $input }}"></label>
                            <label class="{{ $label }}">DNS servers for devices<input name="dns" value="{{ old('dns', $site->dns) }}" class="{{ $input }}"></label>
                            <button class="{{ $btn2 }}">Save</button>
                        </form>
                    @endif
                </div>
                @if($site->isHa() && $site->tunnel_private_key)
                    <div class="{{ $card }}">
                        <h3 class="text-lg font-bold mb-1">Nodes</h3>
                        <p class="text-sm text-gray-500 mb-3">Every node runs the same tunnel with the same key and devices. Whichever node holds the CARP VIP answers the devices; after a failover they reconnect on their own in about 15–25 seconds. pfSense doesn't sync WireGuard between nodes, so PFCentral writes every change to each node and checks them every 15 minutes.</p>
                        <table class="min-w-full text-sm mb-3">
                            <thead><tr class="text-left text-xs text-gray-500 uppercase"><th class="py-1 pr-3">Firewall</th><th class="py-1 pr-3">Role</th><th class="py-1 pr-3">Tunnel</th><th class="py-1 pr-3">State</th><th class="py-1">Checked</th></tr></thead>
                            <tbody>
                                <tr class="border-t border-gray-200 dark:border-gray-700">
                                    <td class="py-1 pr-3 font-medium">{{ $fw->name }}</td><td class="py-1 pr-3">primary</td><td class="py-1 pr-3">{{ $site->tunnel }}</td>
                                    <td class="py-1 pr-3">{!! $site->last_error ? '<span class="text-red-600 dark:text-red-400 font-semibold">needs attention</span>' : '<span class="text-green-600 dark:text-green-400 font-semibold">ok</span>' !!}</td><td class="py-1">—</td>
                                </tr>
                                @foreach($nodes as $n)
                                    <tr class="border-t border-gray-200 dark:border-gray-700">
                                        <td class="py-1 pr-3 font-medium">{{ $n->firewall->name }}</td><td class="py-1 pr-3">secondary</td><td class="py-1 pr-3">{{ $n->tunnel ?? '—' }}</td>
                                        <td class="py-1 pr-3">{!! $nodeBadge($n->status) !!}</td><td class="py-1">{{ $n->synced_at?->diffForHumans() ?? '—' }}</td>
                                    </tr>
                                    @if($n->last_error)<tr><td colspan="5" class="pb-2 text-xs text-red-600 dark:text-red-400">{{ $n->last_error }}</td></tr>@endif
                                @endforeach
                            </tbody>
                        </table>
                        @if($canManage)
                            <form method="POST" action="{{ route('vpn.site.ha-sync', [$company, $site]) }}" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Checking every node…'">@csrf<button class="{{ $btn2 }}">Sync now</button></form>
                        @endif
                    </div>
                @endif

                @if(!empty($needsHaCopy) && $canManage)
                    <div class="{{ $card }}">
                        <h3 class="text-lg font-bold mb-1">Make this VPN highly available</h3>
                        <p class="text-sm text-gray-500 mb-3">Copies this firewall's tunnel to the other nodes of <strong>{{ $cluster->name }}</strong> ({{ $cluster->describe() }}): the <strong>same key</strong>, port, VPN network and every device, so nobody has to set up their device again. It reads the tunnel key and the devices' preshared keys from {{ $fw->name }} once and keeps them encrypted in PFCentral, so it can rebuild a node later. On every node WireGuard is then allowed on the WAN CARP VIP, and VPN users' internet traffic leaves from the VIP so it keeps working after a failover. A WireGuard tunnel the other nodes already have with a different key on the same port is given the shared key.</p>
                        @if($carpVips->isEmpty())
                            <p class="text-sm p-3 rounded bg-yellow-50 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200">No CARP virtual IPs were found on {{ $fw->name }}. Set up CARP first (Firewall → Virtual IPs).</p>
                        @elseif($interfaces !== null)
                            <form method="POST" action="{{ route('vpn.site.make-ha', [$company, $site]) }}" class="space-y-3 max-w-lg" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Copying to every node… (can take a few minutes)'">@csrf
                                <label class="{{ $label }}">WAN CARP VIP devices connect to<select name="vip" class="{{ $input }}">{!! $vipOpts($vipDefault) !!}</select></label>
                                <label class="{{ $label }}">VPN users may reach<select name="lan" class="{{ $input }}">{!! $ifOpts($site->lan_if ?: $lanDefault) !!}</select></label>
                                <label class="{{ $label }}">Internet connection (WAN)<select name="wan" class="{{ $input }}">{!! $ifOpts($site->wan_if ?: 'wan') !!}</select></label>
                                <button class="{{ $btn }}">Make highly available</button>
                            </form>
                        @endif
                    </div>
                @endif
            @elseif($canManage && $interfaces !== null)
                <div class="{{ $card }}">
                    <h3 class="text-lg font-bold mb-1">Create WireGuard automatically</h3>
                    <p class="text-sm text-gray-500 mb-4">Creates the tunnel, its firewall rules (DNS to the firewall, block the firewall's admin pages, allow the chosen LAN, block other private networks, internet), the WAN rule and outbound NAT{{ $fw->isPfSense() ? ' (Automatic is switched to Hybrid, which keeps the automatic rules), and lets the VPN network use the DNS Resolver. Installs the WireGuard package if needed' : '' }}. Full tunnel: devices browse through this office.</p>
                    @if(!empty($needsPackage))
                        <p class="text-sm mb-4 p-3 rounded bg-yellow-50 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200">The WireGuard package isn't installed on this firewall yet. <strong>Create WireGuard installs it first</strong> (pfSense downloads it; this can take 1–3 minutes, keep the page open). The PFCentral API user needs the <code>api-v2-system-package-post</code> privilege for that.</p>
                    @endif
                    @if($site->isHa())
                        <p class="text-sm mb-4 p-3 rounded bg-indigo-50 dark:bg-indigo-950/40">HA pair: the same tunnel, key, rules and NAT are built on <strong>every node</strong> ({{ $cluster?->describe() }}). Devices connect to the WAN CARP VIP, so they always reach the node that's active. Use the VIP (or a DNS name pointing to it) as the public name.</p>
                        @if($carpVips->isEmpty())
                            <p class="text-sm mb-4 p-3 rounded bg-yellow-50 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200">No CARP virtual IPs were found on {{ $fw->name }}. Set up CARP first (Firewall → Virtual IPs).</p>
                        @endif
                    @endif
                    <form method="POST" action="{{ route('vpn.site.setup', [$company, $site]) }}" class="space-y-3 max-w-lg" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Working… (installing WireGuard can take a few minutes)'">@csrf
                        @if($site->isHa())
                            <label class="{{ $label }}">WAN CARP VIP devices connect to<select name="vip" class="{{ $input }}">{!! $vipOpts(old('vip', $vipDefault)) !!}</select></label>
                        @endif
                        <label class="{{ $label }}">VPN users may reach<select name="lan" class="{{ $input }}">{!! $ifOpts($lanDefault) !!}</select></label>
                        <label class="{{ $label }}">Internet connection (WAN)<select name="wan" class="{{ $input }}">{!! $ifOpts('wan') !!}</select></label>
                        <label class="{{ $label }}">WireGuard port (UDP)<input name="port" value="{{ old('port', 51820) }}" inputmode="numeric" class="{{ $input }}"></label>
                        <label class="{{ $label }}">VPN network<input name="subnet" value="{{ old('subnet', $suggestedSubnet) }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Public name or IP devices connect to<input name="endpoint_host" value="{{ old('endpoint_host', $suggestedHost) }}" class="{{ $input }}"></label>
                        <button class="{{ $btn }}">{{ $site->isHa() ? 'Create WireGuard on every node' : 'Create WireGuard' }}</button>
                    </form>
                </div>
                @if(!empty($tunnels))
                    <div class="{{ $card }}">
                        <h3 class="text-lg font-bold mb-1">…or adopt an existing tunnel</h3>
                        <p class="text-sm text-gray-500 mb-4">For a firewall where WireGuard was already set up by hand. Its rules and NAT are left as they are.</p>
                        <form method="POST" action="{{ route('vpn.site.adopt', [$company, $site]) }}" class="space-y-3 max-w-lg">@csrf
                            <label class="{{ $label }}">Tunnel<select name="tunnel" class="{{ $input }}">@foreach($tunnels as $t)<option value="{{ $t['ref'] }}">{{ $t['name'] }} – {{ $t['ref'] }} (UDP {{ $t['listen_port'] }})</option>@endforeach</select></label>
                            <label class="{{ $label }}">VPN network the tunnel uses<input name="subnet" placeholder="10.0.70.0/24" value="{{ old('subnet') }}" class="{{ $input }}"></label>
                            <label class="{{ $label }}">Endpoint (host:port)<input name="endpoint" placeholder="{{ $suggestedHost }}:51820" value="{{ old('endpoint') }}" class="{{ $input }}"></label>
                            <label class="{{ $label }}">DNS servers for devices<input name="dns" placeholder="192.168.1.1" value="{{ old('dns') }}" class="{{ $input }}"></label>
                            <button class="{{ $btn2 }}">Adopt tunnel</button>
                        </form>
                    </div>
                @endif
            @endif

            @if($canManage)
                <div class="{{ $card }}">
                    <h3 class="font-semibold mb-2">Turn off VPN for this {{ $site->isHa() ? 'HA pair' : 'firewall' }}</h3>
                    <p class="text-sm text-gray-500 mb-3">Stops managing it in PFCentral. The WireGuard {{ $site->isHa() ? 'tunnels on the nodes are' : 'tunnel on the firewall is' }} left as it is. Remove its devices first (devices already being removed don't count).</p>
                    <form method="POST" action="{{ route('vpn.site.delete', [$company, $site]) }}" onsubmit="return confirm('Turn off VPN management for this firewall?')">@csrf<button class="{{ $btnRed }}">Turn off</button></form>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
