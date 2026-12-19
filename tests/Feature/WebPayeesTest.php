<?php

namespace Tests\Feature;

use App\Models\User;
use App\Ramp\RampOrders;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** v2.28 on the web: payees in the send panel, saved after a payment, names in Recent. */
class WebPayeesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_saves_lists_and_removes_payees_and_recent_shows_the_name(): void
    {
        $this->seed(LedgerAccountSeeder::class);
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'rails.collect_only_for' => []]);
        $juma = User::factory()->create(['phone' => '0712345678', 'name' => 'Juma Otieno', 'onboarding_status' => 'active']);
        $juma->forceFill(['kyc_level' => 'basic'])->save();
        $orders = app(RampOrders::class);
        foreach ([fn () => $orders->topUp($juma, '3000'), fn () => $orders->quote($juma->fresh(), 'phone', ['phone' => '0722000123'], '500', null, 'wallet')] as $make) {
            $o = $orders->confirm($make());
            while (! $o->final()) {
                $o = $orders->refresh($o);
            }
        }

        $this->actingAs($juma)->get('/dashboard')->assertOk()->assertSee('Your payees')->assertSee('Save as…', false);
        $p = $this->postJson('/payees', ['type' => 'phone', 'destination' => ['phone' => '0722000123'], 'name' => 'Mama', 'category' => 'Family'])
            ->assertCreated()->assertJsonPath('times_paid', 1)->assertJsonPath('subtitle', '0722 000 123')->json();
        $this->assertSame(['Mama'], array_column($this->getJson('/payees')->json('data'), 'name'));
        $this->assertSame('Mama', collect($this->getJson(route('pay.index'))->json('stats.recent'))->first()['label'] ?? null);

        $this->patchJson('/payees/'.$p['id'], ['pinned' => true])->assertOk()->assertJsonPath('pinned', true);
        $this->deleteJson('/payees/'.$p['id'])->assertOk();
        $this->assertSame([], $this->getJson('/payees')->json('data'));
    }
}
