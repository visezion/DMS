<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Network visibility: subnets (IPAM-lite), seen addresses, switches, ports, MAC to port map, SNMP credentials, optional OUI list (docs/strategy/NETWORK.md). */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'network.view' => 'View the network: subnets, devices seen on the network, switches and ports',
        'network.manage' => 'Manage subnets, switches, SNMP credentials, the vendor list and unknown devices',
        'network.probe' => 'Start network discovery, switch polls and subnet sweeps on agents',
    ];

    public function up(): void
    {
        Schema::create('network_subnets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('cidr', 18);
            $table->unsignedBigInteger('network_int')->index();
            $table->unsignedTinyInteger('prefix');
            $table->string('name', 190)->nullable();
            $table->unsignedSmallInteger('vlan_id')->nullable();
            $table->string('gateway', 45)->nullable();
            $table->string('site', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('origin', 16)->default('manual'); // auto | manual | netbox
            $table->string('external_id', 64)->nullable();   // the NetBox prefix id
            $table->boolean('sweep_enabled')->default(false);
            $table->uuid('sweep_agent_device_id')->nullable();
            $table->unsignedSmallInteger('sweep_interval_hours')->default(24);
            $table->timestamp('last_sweep_at')->nullable();
            $table->timestamp('last_discovered_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'cidr']);
        });

        Schema::create('network_addresses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('subnet_id')->nullable()->index();
            $table->string('ip', 45);
            $table->unsignedBigInteger('ip_int')->nullable()->index();
            $table->string('mac', 17)->nullable()->index();
            $table->string('vendor', 190)->nullable();
            $table->string('hostname', 253)->nullable();
            $table->uuid('device_id')->nullable()->index();            // an enrolled DMS device
            $table->string('status', 16)->default('unknown')->index(); // unknown | enrolled | ignored | asset
            $table->uuid('asset_id')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->uuid('last_seen_by_device_id')->nullable();
            $table->string('last_seen_source', 16)->nullable();        // self | arp | sweep | snmp
            $table->unsignedInteger('seen_count')->default(0);
            $table->string('previous_mac', 17)->nullable();
            $table->timestamp('mac_changed_at')->nullable();
            $table->string('conflict_mac', 17)->nullable();            // a second MAC that claimed this address recently
            $table->timestamp('conflict_at')->nullable()->index();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'ip']);
        });

        Schema::create('network_snmp_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('version', 4); // v2c | v3
            $table->text('secrets');      // encrypted JSON (APP_KEY); never shown again
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('network_switches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 190);
            $table->string('address', 45);
            $table->unsignedInteger('port')->default(161);
            $table->uuid('snmp_credential_id')->nullable();
            $table->uuid('probe_device_id')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('poll_interval_minutes')->default(60);
            $table->string('sys_name', 253)->nullable();
            $table->text('sys_descr')->nullable();
            $table->unsignedBigInteger('sys_uptime_seconds')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_poll_status', 12)->nullable(); // ok | failed
            $table->text('last_error')->nullable();
            $table->uuid('last_job_id')->nullable();
            $table->text('warnings')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'address']);
        });

        Schema::create('network_ports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('switch_id')->index();
            $table->unsignedInteger('if_index');
            $table->string('name', 128)->nullable();
            $table->string('alias', 128)->nullable();
            $table->unsignedBigInteger('speed_mbps')->nullable();
            $table->string('admin_status', 16)->nullable();
            $table->string('oper_status', 16)->nullable();
            $table->unsignedBigInteger('in_octets')->nullable();
            $table->unsignedBigInteger('out_octets')->nullable();
            $table->unsignedBigInteger('in_bps')->nullable();
            $table->unsignedBigInteger('out_bps')->nullable();
            $table->string('neighbor_name', 253)->nullable();
            $table->string('neighbor_port', 128)->nullable();
            $table->string('neighbor_chassis', 128)->nullable();
            $table->timestamp('polled_at')->nullable();
            $table->timestamps();
            $table->unique(['switch_id', 'if_index']);
        });

        Schema::create('network_mac_ports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('switch_id')->index();
            $table->unsignedInteger('if_index');
            $table->string('mac', 17)->index();
            $table->unsignedSmallInteger('vlan_key')->default(0); // 0 = no VLAN information (BRIDGE-MIB)
            $table->timestamp('seen_at')->nullable();
            $table->unique(['switch_id', 'mac', 'vlan_key']);
        });

        Schema::create('network_oui', function (Blueprint $table) {
            $table->string('prefix', 6)->primary();
            $table->string('vendor', 190);
        });

        $now = now();
        foreach (self::PERMISSIONS as $slug => $description) {
            if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert(['id' => (string) Str::uuid(), 'name' => $slug, 'slug' => $slug, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        foreach (DB::table('roles')->where('slug', 'super-admin')->pluck('id')->all() as $roleId) {
            foreach ($permissionIds as $permissionId) {
                if (! DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
                    DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId, 'created_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        foreach (['network_oui', 'network_mac_ports', 'network_ports', 'network_switches', 'network_snmp_credentials', 'network_addresses', 'network_subnets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
