<?php

namespace Tests\Feature;

use App\Models\Credential;
use Database\Seeders\DeviceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reads_the_device_secrets_from_config(): void
    {
        config(['mymate.seed' => [
            'device_user' => 'seed-user',
            'device_pass' => 'seed-pass',
            'snmp_community' => 'seed-community',
        ]]);

        $this->seed(DeviceSeeder::class);

        $this->assertSame('seed-community', Credential::where('type', 'snmp')->sole()->snmp_community);
        $routeros = Credential::where('type', 'routeros')->sole();
        $this->assertSame('seed-user', $routeros->username);
        $this->assertSame('seed-pass', $routeros->password);
    }
}
