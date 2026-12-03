<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * High availability pairs: two or more pfSense firewalls of one company (CARP), one primary and the rest secondary.
 * The VPN uses them to keep WireGuard identical on every node: same tunnel key, settings and peers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ha_clusters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('ha_cluster_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ha_cluster_id')->constrained('ha_clusters')->cascadeOnDelete();
            $table->foreignId('firewall_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('role', 16); // primary | secondary
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('vpn_sites', function (Blueprint $table) {
            $table->foreignId('ha_cluster_id')->nullable()->after('firewall_id')->constrained('ha_clusters')->nullOnDelete();
            // Needed to build the same tunnel on another node (HA sites only). Encrypted with the app key.
            $table->text('tunnel_private_key')->nullable()->after('server_public_key');
            $table->string('lan_if', 32)->nullable()->after('allowed_ips');
            $table->string('wan_if', 32)->nullable()->after('lan_if');
            $table->unsignedInteger('listen_port')->nullable()->after('wan_if');
            $table->string('carp_vip', 64)->nullable()->after('listen_port');
        });

        // One row per secondary node of an HA site: its own tunnel name and how far it is in sync.
        Schema::create('vpn_site_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vpn_site_id')->constrained('vpn_sites')->cascadeOnDelete();
            $table->foreignId('firewall_id')->constrained()->cascadeOnDelete();
            $table->string('tunnel')->nullable();
            $table->string('status', 20)->default('pending'); // pending | ready | out_of_sync | error
            $table->text('last_error')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['vpn_site_id', 'firewall_id']);
        });

        Schema::table('vpn_devices', function (Blueprint $table) {
            // HA sites only: the preshared key, so the peer can be added to a node later. Encrypted with the app key.
            $table->text('preshared_key')->nullable()->after('public_key');
        });
    }

    public function down(): void
    {
        Schema::table('vpn_devices', fn (Blueprint $t) => $t->dropColumn('preshared_key'));
        Schema::dropIfExists('vpn_site_nodes');
        Schema::table('vpn_sites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ha_cluster_id');
            $table->dropColumn(['tunnel_private_key', 'lan_if', 'wan_if', 'listen_port', 'carp_vip']);
        });
        Schema::dropIfExists('ha_cluster_members');
        Schema::dropIfExists('ha_clusters');
    }
};
