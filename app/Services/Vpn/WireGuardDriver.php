<?php

namespace App\Services\Vpn;

/**
 * What the VPN module needs from a firewall. One implementation per platform.
 *
 * Peers created here are named "cfbvpn-<device id>". Nothing else on the firewall is
 * removed or changed by these drivers apart from what setup() creates.
 */
interface WireGuardDriver
{
    /** @return array<int, array{id: string, descr: string, ipaddr: ?string, subnet: ?int}> */
    public function interfaces(): array;

    /** @return array<int, array{ref: string, name: string, listen_port: int, public_key: string}> */
    public function tunnels(): array;

    /**
     * Build the full remote-access setup and apply it.
     * HA: 'private_key' makes the tunnel use that key (the same on every node) and 'vip' (the WAN CARP VIP) is what the
     * WAN rule allows and what VPN users' internet traffic leaves from, so both keep working after a failover.
     *
     * @param array{listen_port: int, subnet: string, lan: string, wan: string, private_key?: ?string, vip?: ?string} $input
     * @return array{ref: string, name: string, public_key: string, gateway: string, log: string[]}
     */
    public function setup(array $input): array;

    /**
     * Every peer on the tunnel, managed or not (so addresses never collide).
     *
     * @return array<int, array{public_key: string, name: string, addresses: string[]}>
     */
    public function peers(string $tunnelRef): array;

    /** @param array{name: string, public_key: string, preshared_key: string, address: string, label: string} $peer */
    public function addPeer(string $tunnelRef, array $peer): void;

    /**
     * Live state of the tunnel's peers, from the running WireGuard (no keys other than public keys).
     * handshake: unix time of the latest handshake (0 = never); rx/tx: bytes received from / sent to the peer.
     *
     * @return array<int, array{public_key: string, endpoint: ?string, handshake: int, rx: int, tx: int}>
     */
    public function status(string $tunnelRef): array;

    /**
     * HA: the tunnel's private key and its peers' preshared keys, read once from the running WireGuard so the same tunnel
     * can be built on the other nodes. Peers without a preshared key are left out.
     *
     * @return array{private_key: string, preshared: array<string, string>} preshared by public key
     */
    public function tunnelSecrets(string $tunnelRef): array;

    /** HA: make the tunnel use this private key (and apply). */
    public function setTunnelKey(string $tunnelRef, string $privateKey): void;

    /**
     * HA, for a tunnel that already exists: allow WireGuard on the WAN CARP VIP and send VPN users' internet traffic out
     * from the VIP. Rules already there are kept.
     *
     * @param array{wan: string, listen_port: int, subnet: string, vip: string} $input
     * @return string[] what was done
     */
    public function haRules(array $input): array;

    /** Remove portal-managed peers (name starts with cfbvpn-) by public key and apply. Returns how many were removed. */
    public function removePeers(string $tunnelRef, array $publicKeys): int;
}
