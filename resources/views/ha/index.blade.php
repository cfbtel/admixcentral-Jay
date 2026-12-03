@php
    $btn = 'inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700';
    $btn2 = 'inline-flex items-center px-3 py-1.5 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-500 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest hover:bg-gray-50 dark:hover:bg-gray-600';
    $btnRed = 'inline-flex items-center px-3 py-1.5 bg-red-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-red-500';
    $card = 'bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg p-6 text-gray-900 dark:text-gray-100';
    $input = 'mt-1 block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm';
    $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
    $pfsense = $firewalls->filter->isPfSense();
    // Firewalls a pair form may offer: this pair's own members and firewalls in no pair.
    $choices = fn ($cluster) => $pfsense->filter(fn ($f) => !isset($taken[$f->id]) || ($cluster && (int) $taken[$f->id] === (int) $cluster->id));
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ $company->name }} – High availability pairs</h2>
        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            <a href="{{ route('companies.show', $company) }}" class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400">{{ $company->name }}</a>
            <span class="mx-2 text-gray-300 dark:text-gray-600">/</span> HA pairs
            <span class="mx-2 text-gray-300 dark:text-gray-600">·</span>
            <a href="{{ route('vpn.company', $company) }}" class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400">VPN</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('vpn.admin._notices')

            <div class="{{ $card }}">
                <p class="text-sm text-gray-600 dark:text-gray-300">Tell PFCentral which pfSense firewalls of {{ $company->name }} run as a high availability pair (CARP): one <strong>primary</strong> and one or more <strong>secondaries</strong>. The VPN then builds the same WireGuard tunnel, with the same key and devices, on every node, so devices keep working when the other node takes over. pfSense's own config sync doesn't include WireGuard, so PFCentral writes it to each node itself. Nothing on the firewalls changes when you save a pair here.</p>
            </div>

            @if($detected->isNotEmpty() || $detectErrors)
                <div class="{{ $card }} border-2 border-indigo-200 dark:border-indigo-800">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold">Found on the firewalls</h3>
                            <p class="text-sm text-gray-500">These firewalls already run as HA pairs: they share CARP virtual IPs. The node that is MASTER is suggested as the primary.</p>
                        </div>
                        <a href="{{ route('ha.index', [$company, 'detect' => 'again']) }}" class="{{ $btn2 }}">Look again</a>
                    </div>
                    @foreach($detected as $d)
                        <div class="mt-4 p-4 rounded border border-gray-200 dark:border-gray-700">
                            <p class="text-sm"><strong>{{ $d['primaryFw']->name }}</strong> (primary, MASTER) + {{ $d['secondaryFws']->pluck('name')->join(', ') }}</p>
                            <p class="text-xs text-gray-500 mt-1">Shared CARP VIPs: {{ implode(', ', $d['vips']) }}</p>
                            @if($canManage)
                                <form method="POST" action="{{ route('ha.store', $company) }}" class="mt-3 flex flex-wrap items-end gap-2">@csrf
                                    <input type="hidden" name="primary" value="{{ $d['primary'] }}">
                                    @foreach($d['secondaries'] as $sid)<input type="hidden" name="secondaries[]" value="{{ $sid }}">@endforeach
                                    <label class="{{ $label }}">Name<input name="name" value="{{ $d['name'] }}" maxlength="80" class="{{ $input }}" required></label>
                                    <button class="{{ $btn }}">Save this pair</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                    @if($detected->isEmpty())
                        <p class="mt-3 text-sm">No pairs found among the firewalls PFCentral could read.@if($detectErrors) A pair whose nodes are listed below can't be found until PFCentral can read them.@endif</p>
                    @endif
                    @if($detectErrors)
                        <details class="mt-4" @if($detected->isEmpty()) open @endif>
                            <summary class="cursor-pointer text-sm font-semibold text-yellow-700 dark:text-yellow-400">PFCentral couldn't read {{ count($detectErrors) }} firewall{{ count($detectErrors) === 1 ? '' : 's' }}</summary>
                            <ul class="mt-2 space-y-3 text-sm">
                                @foreach($detectErrors as $err)
                                    <li>
                                        <a href="{{ route('firewalls.edit', $err['firewall_id']) }}" class="font-semibold text-indigo-600 dark:text-indigo-400 underline">{{ $err['name'] }}</a>: {{ $err['reason'] }}
                                        <div class="text-gray-600 dark:text-gray-300">{{ $err['fix'] }}</div>
                                        <div class="text-xs text-gray-400 break-all">{{ $err['detail'] }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endif

            @if($checked)
                @php $res = $checked['result']; @endphp
                <div class="{{ $card }}">
                    <h3 class="text-lg font-bold mb-3">Check: {{ $checked['cluster']->name }}</h3>
                    @if($res['warnings'])
                        <ul class="mb-4 space-y-1 text-sm text-yellow-800 dark:text-yellow-200">@foreach($res['warnings'] as $w)<li>⚠ {{ $w }}</li>@endforeach</ul>
                        @if($canManage && collect($res['warnings'])->contains(fn ($w) => str_contains($w, 'different keys')))
                            <form method="POST" action="{{ route('ha.match-keys', [$company, $checked['cluster']]) }}" class="mb-4" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Copying the primary\'s tunnel… (can take a few minutes)'">@csrf<button class="{{ $btn }}">Make the keys the same now</button></form>
                        @endif
                    @else
                        <p class="mb-4 text-sm text-green-700 dark:text-green-400 font-semibold">✓ Looks good: every node answered and has the same WAN CARP VIPs.</p>
                    @endif
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead><tr class="text-left text-xs text-gray-500 uppercase"><th class="py-1 pr-4">Firewall</th><th class="py-1 pr-4">Role</th><th class="py-1 pr-4">CARP VIPs</th><th class="py-1">CFBTEL VPN tunnel</th></tr></thead>
                            <tbody>
                            @foreach($res['nodes'] as $n)
                                <tr class="border-t border-gray-200 dark:border-gray-700 align-top">
                                    <td class="py-2 pr-4 font-medium">{{ $n['firewall']->name }}</td>
                                    <td class="py-2 pr-4">{{ $n['role'] }}</td>
                                    <td class="py-2 pr-4">
                                        @if($n['error'])<span class="text-red-600 dark:text-red-400">{{ $n['error'] }}</span>
                                        @elseif(!$n['vips'])<span class="text-gray-500">none</span>
                                        @else
                                            @foreach($n['vips'] as $v)
                                                <div>{{ $v['address'] }} <span class="text-gray-500">{{ strtoupper($v['interface']) }}{{ $v['vhid'] ? ' · VHID ' . $v['vhid'] : '' }}</span>
                                                    @if($v['status'])<span class="ml-1 text-xs font-semibold {{ $v['status'] === 'master' ? 'text-green-600 dark:text-green-400' : 'text-gray-500' }}">{{ strtoupper($v['status']) }}</span>@endif</div>
                                            @endforeach
                                        @endif
                                    </td>
                                    <td class="py-2">
                                        @if($n['tunnel']){{ $n['tunnel']['ref'] }} · UDP {{ $n['tunnel']['listen_port'] }} · key <code class="text-xs">{{ substr($n['tunnel']['public_key'], 0, 10) }}…</code>@else<span class="text-gray-500">{{ $n['error'] ? '—' : 'none' }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            @forelse($clusters as $c)
                @php $vpn = $vpnSites[$c->id] ?? null; $primary = $c->primaryFirewall(); @endphp
                <div class="{{ $card }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold">{{ $c->name }}</h3>
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $c->describe() }}</p>
                            <p class="text-xs text-gray-500 mt-1">VPN: @if($vpn)<a class="text-indigo-600 dark:text-indigo-400 underline" href="{{ route('vpn.site', [$company, $vpn]) }}">{{ $vpn->isReady() ? 'on' : $vpn->status }}</a>@else off @endif</p>
                        </div>
                        <div class="flex gap-2">
                            <a href="{{ route('ha.index', [$company, 'check' => $c->id]) }}" class="{{ $btn2 }}">Check</a>
                            @if($canManage && !$vpn)
                                <form method="POST" action="{{ route('ha.delete', [$company, $c]) }}" onsubmit="return confirm('Delete the HA pair {{ addslashes($c->name) }}? Nothing is changed on the firewalls.')">@csrf<button class="{{ $btnRed }}">Delete</button></form>
                            @endif
                        </div>
                    </div>
                    @if($canManage)
                        <details class="mt-4">
                            <summary class="cursor-pointer text-sm font-semibold">Edit</summary>
                            <form method="POST" action="{{ route('ha.update', [$company, $c]) }}" class="mt-3 space-y-3 max-w-lg">@csrf
                                @include('ha._form', ['cluster' => $c, 'options' => $choices($c), 'primaryId' => $primary?->id, 'secondaryIds' => $c->secondaryFirewalls()->pluck('id')->all()])
                                @if($vpn)<p class="text-xs text-gray-500">The VPN follows the change: a new primary takes over the VPN, and a new secondary gets the tunnel, key and devices at the next sync (or use "Sync now" on the VPN page). A firewall taken out of the pair keeps its tunnel.</p>@endif
                                <button class="{{ $btn2 }}">Save</button>
                            </form>
                        </details>
                    @endif
                </div>
            @empty
                <div class="{{ $card }}"><p class="text-sm text-gray-500">No HA pairs yet.</p></div>
            @endforelse

            @if($canManage)
                <div class="{{ $card }}">
                    <h3 class="text-lg font-bold mb-3">New HA pair</h3>
                    @if($choices(null)->count() < 2)
                        <p class="text-sm text-gray-500">A pair needs two pfSense firewalls of this company that aren't in a pair yet. Add the second node as a firewall in PFCentral first.</p>
                    @else
                        <form method="POST" action="{{ route('ha.store', $company) }}" class="space-y-3 max-w-lg">@csrf
                            @include('ha._form', ['cluster' => null, 'options' => $choices(null), 'primaryId' => old('primary'), 'secondaryIds' => array_map('intval', (array) old('secondaries', []))])
                            <button class="{{ $btn }}">Save pair</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
