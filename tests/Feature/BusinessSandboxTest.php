<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\LedgerJournal;
use App\Models\RampOrder;
use App\Models\User;
use App\Sandbox\Sandbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessSandboxTest extends TestCase
{
    use RefreshDatabase;

    private function business(bool $open = true): array
    {
        $owner = User::factory()->create(['onboarding_status' => 'active', 'kyc_level' => 'basic', 'phone' => '+254711000111']);
        $company = Company::create(['name' => 'Scharge', 'country' => 'KE', 'status' => true]);
        $owner->update(['company_id' => $company->id]);
        $company->walletUser();
        if ($open) {
            $company->forceFill(['settings' => ['sandbox' => ['status' => 'approved']]])->save();
        }

        return [$owner, $company->fresh()];
    }

    public function test_play_money_and_payments_run_through_the_real_engine_in_the_sandbox_only(): void
    {
        [$owner, $company] = $this->business();
        $liveJournals = LedgerJournal::count();

        $this->actingAs($owner)->postJson('/business/sandbox/money', ['amount' => 50000])->assertOk()->assertJsonPath('message', 'Play money added: KES 50,000.00.');
        $this->actingAs($owner)->postJson('/business/sandbox/pay', ['type' => 'phone', 'phone' => '0712345678', 'amount' => 1000])->assertOk()
            ->assertJson(fn ($j) => $j->where('message', fn ($m) => str_starts_with($m, 'Paid KES 1,000.00'))->etc());
        $this->actingAs($owner)->postJson('/business/sandbox/pay', ['type' => 'paybill', 'paybill' => '247247', 'account' => 'INV1', 'amount' => 2000])->assertOk();
        $this->actingAs($owner)->postJson('/business/sandbox/pay', ['type' => 'sharet', 'handle' => 'test.supplier', 'amount' => 500])->assertOk();
        // a number ending 0000 fails like a real one, and the money comes back
        $this->actingAs($owner)->postJson('/business/sandbox/pay', ['type' => 'phone', 'phone' => '0712340000', 'amount' => 1000])->assertOk()
            ->assertJson(fn ($j) => $j->where('message', fn ($m) => str_starts_with($m, 'It failed'))->etc());

        // nothing touched live
        $this->assertSame($liveJournals, LedgerJournal::count());
        $this->assertSame(0, RampOrder::count());

        // all of it is in the sandbox, balanced, with fees taken
        $sandbox = DB::connection('sandbox');
        $this->assertSame(5, $sandbox->table('ramp_orders')->count());
        $this->assertSame(0, (int) $sandbox->table('ledger_postings')->sum('amount'));
        $this->assertSame(500 * 100, (int) -$sandbox->table('ledger_accounts')->where('code', '2100')->where('owner_key', 'like', '%:900000003')->value('balance'));

        $this->actingAs($owner)->get('/business/sandbox')->assertOk()->assertSee('Sandbox balance')->assertSee('Play money in')->assertSee('247247');
    }

    public function test_the_sandbox_never_texts_or_emails_anyone_and_calls_nothing_outside(): void
    {
        \Illuminate\Support\Facades\Event::fake([\Illuminate\Mail\Events\MessageSent::class]);
        [$owner, $company] = $this->business();
        $this->actingAs($owner)->postJson('/business/sandbox/money', ['amount' => 5000])->assertOk();
        $this->actingAs($owner)->postJson('/business/sandbox/pay', ['type' => 'phone', 'phone' => '0712345678', 'amount' => 1000])->assertOk();
        \Illuminate\Support\Facades\Event::assertNotDispatched(\Illuminate\Mail\Events\MessageSent::class);
        $this->assertSame(0, \App\Models\MessageLog::count());
        $this->assertFalse(Sandbox::active());
        $this->assertSame(config('database.default'), DB::getDefaultConnection());
        $this->assertNotSame('sandbox', DB::getDefaultConnection());
    }

    public function test_no_sandbox_until_staff_approve_and_staff_only_approve_a_ready_business(): void
    {
        [$owner, $company] = $this->business(open: false);
        $staff = User::factory()->create(['onboarding_status' => 'active']);
        $staff->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($owner)->postJson('/business/sandbox/money', ['amount' => 5000])->assertForbidden();
        $this->actingAs($owner)->get('/business/sandbox')->assertOk()->assertSee('Business verification complete');
        $this->actingAs($owner)->postJson('/business/sandbox/ask')->assertStatus(422);

        // KYB not complete: staff cannot open it
        $this->actingAs($staff)->postJson("/admin/businesses/{$company->id}/sandbox", ['decision' => 'approve'])->assertStatus(422);
        $this->assertSame('none', Sandbox::status($company->fresh()));

        // the owner cannot approve their own, and closing needs a reason
        $this->actingAs($owner)->postJson("/admin/businesses/{$company->id}/sandbox", ['decision' => 'approve'])->assertForbidden();
        $company->forceFill(['settings' => ['sandbox' => ['status' => 'approved']]])->save();
        $this->actingAs($staff)->postJson("/admin/businesses/{$company->id}/sandbox", ['decision' => 'revoke'])->assertStatus(422);
        $this->actingAs($staff)->postJson("/admin/businesses/{$company->id}/sandbox", ['decision' => 'revoke', 'reason' => 'Testing done.'])->assertOk();
        $this->assertSame('revoked', Sandbox::status($company->fresh()));
        $this->actingAs($staff)->get('/admin/businesses')->assertOk()->assertSee('Sandbox:');
    }
}
