<?php

namespace Tests\Feature;

use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Handle;
use Database\Seeders\LedgerAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The admin person page reads the ledger: someone paid by @name shows their balance and the transfer. */
class AdminPersonWalletTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_paid_by_name_shows_the_balance_and_the_transfer(): void
    {
        $this->seed([LedgerAccountSeeder::class, RolePermissionSeeder::class]);
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0]);
        $orders = app(RampOrders::class);
        $dennis = User::factory()->create(['phone' => '0711000111', 'name' => 'Dennis Kibet']);
        $dennis->forceFill(['kyc_level' => 'standard'])->save();
        $o = $orders->confirm($orders->topUp($dennis, '2000'));
        while (! $o->final()) {
            $o = $orders->refresh($o);
        }
        $peter = User::factory()->create(['phone' => '0701000222', 'name' => 'Peter Tanui']);
        $peter->forceFill(['kyc_level' => 'basic'])->save();
        $orders->transfer($dennis->fresh(), Handle::for($peter), '500');

        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->getJson(route('users.show', $peter))->assertOk()
            ->assertJsonPath('stats.balance', 500)->assertJsonPath('stats.transactions', 1);
        $rows = $this->getJson(route('users.activity', $peter))->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(500, (int) $rows[0]['amount']);
        $this->assertStringContainsString('From @', $rows[0]['type']['label'] ?? json_encode($rows[0]['type']));
    }
}
