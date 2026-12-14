<?php

namespace Tests\Feature\Api;

use App\Ledger\Ledger;
use App\Models\ApiConnection;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Business\BusinessTestHelpers;
use Tests\TestCase;

/**
 * Connecting a business wallet (docs/v2/INTEGRATION.md §6): an owner chooses the business on the consent page; a payout
 * connection waits for a second owner or checker; the platform then acts for the business with its Sharet ID.
 */
class BusinessWalletConnectTest extends TestCase
{
    use BusinessTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBusiness();
        config(['aml.enabled' => false]);
        Http::fake(['https://hooks.example.com/*' => Http::response('ok', 200)]);
    }

    /** Breve, the platform: a verified company with a live key that may connect and pay out. */
    private function platform(): array
    {
        $c = Company::create(['name' => 'Breve', 'verified_at' => now()]);
        $owner = User::factory()->create(['name' => 'Dan Breve', 'phone' => '0711000111', 'company_id' => $c->id]);
        $k = new ApiKey(['user_id' => $owner->id, 'company_id' => $c->id, 'name' => 'Breve', 'environment' => 'live', 'scopes' => ['read', 'collect', 'payout', 'connect'], 'allowed_ips' => ['127.0.0.1'], 'enabled' => true]);
        $plain = $k->issue();
        $k->save();
        $h = ['Authorization' => "Bearer $plain"];
        $this->postJson('/api/v1/webhooks', ['url' => 'https://hooks.example.com/c', 'events' => ['account.connected', 'account.disconnected']], $h)->assertCreated();

        return [$c, $h];
    }

    private function link(array $h, array $scopes = ['collect', 'payout']): array
    {
        $link = $this->postJson('/api/v1/connect/links', ['scopes' => $scopes, 'reference' => 'tenant-42'], $h)->assertCreated()->json();

        return [$link, basename(parse_url($link['url'], PHP_URL_PATH))];
    }

    /** Mwangi Hardware: owned by Peter, with Grace as checker; its wallet holds $balance. */
    private function hardware(string $balance = '0', bool $verified = true): array
    {
        $peter = $this->person('Peter Kamau', '0', 'standard');
        $grace = $this->person('Grace Wanjiru', '0', 'standard');
        $c = $this->business($peter, 'Mwangi Hardware', $balance, $verified);
        $this->member($c, $grace, 'checker');

        return [$c, $peter, $grace];
    }

    private function balance(User $u): int
    {
        return app(Ledger::class)->account('2100', $u)->available();
    }

    /** Owner then checker approve: the business wallet is connected with collect and payout. */
    private function connectBusiness(array $h, Company $c, User $owner, User $checker, array $scopes = ['collect', 'payout']): ApiConnection
    {
        [$link, $token] = $this->link($h, $scopes);
        $this->actingAs($owner)->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id])->assertSessionHasNoErrors();
        $this->actingAs($checker)->post("/connect/$token/approve", ['pin' => '4826'])->assertSessionHasNoErrors();

        return ApiConnection::where('public_id', $link['id'])->first();
    }

    public function test_a_business_owner_connects_the_business_wallet_with_payout_scope(): void
    {
        [, $h] = $this->platform();
        [$c, $peter, $grace] = $this->hardware();
        [$link, $token] = $this->link($h);

        $this->actingAs($peter)->get("/connect/$token")->assertOk()
            ->assertSee('Which account should Breve act for?')->assertSee('My personal account')->assertSee('Mwangi Hardware')->assertSee($c->sharet_id)
            ->assertSee('Send money from')->assertSee('needs 2 people');

        $this->actingAs($peter)->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id])->assertRedirect("/connect/$token");
        $con = ApiConnection::where('public_id', $link['id'])->first();
        $this->assertSame('awaiting_approval', $con->status, 'payout needs a second person, like a payout batch');
        $this->assertSame($c->walletUser()->id, $con->account_user_id);
        $this->assertSame($c->id, $con->company_id);
        Http::assertNotSent(fn (HttpRequest $r) => ($r['type'] ?? null) === 'account.connected');
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $c->sharet_id])->assertForbidden()->assertJsonPath('type', 'https://sharet.africa/docs/errors#not_connected');
        $this->getJson('/api/v1/connect/accounts', $h)->assertJsonPath('data.0.status', 'awaiting_approval')->assertJsonPath('data.0.approvals.needed', 2);

        $this->actingAs($peter)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '4826'])->assertSessionHasErrors('connect');   // not twice by the same person
        $this->actingAs($grace)->get("/connect/$token")->assertOk()->assertSee('Approved by Peter Kamau')->assertSee('Allow Breve');
        $this->actingAs($grace)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '0000'])->assertSessionHasErrors('pin');
        $this->actingAs($grace)->post("/connect/$token/approve", ['pin' => '4826'])->assertRedirect("/connect/$token");

        $this->assertSame('active', $con->fresh()->status);
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $c->sharet_id])->assertOk()->assertJsonPath('sharet_id', $c->sharet_id);
        Http::assertSent(fn (HttpRequest $r) => ($r['type'] ?? null) === 'account.connected'
            && $r['data']['account']['sharet_id'] === $c->sharet_id && $r['data']['account']['type'] === 'business'
            && $r['data']['account']['business_name'] === 'Mwangi Hardware' && $r['data']['scopes'] === ['collect', 'payout']
            && $r['data']['status'] === 'active' && $r['data']['reference'] === 'tenant-42');
        $this->assertNull(ApiConnection::where('account_user_id', $peter->id)->first(), 'Peter\'s personal account is not connected');
    }

    public function test_a_platform_payout_as_the_business_is_paid_from_the_business_wallet_fee_included(): void
    {
        [$platform, $h] = $this->platform();
        [$c, $peter, $grace] = $this->hardware('20000');
        $this->connectBusiness($h, $c, $peter, $grace);
        $wallet = $c->walletUser();
        $supplier = $this->person('Kevin Mutua');
        $before = $this->balance($wallet);
        $as = $h + ['Sharet-Account' => $c->sharet_id];

        $p = $this->postJson('/api/v1/payments', ['amount' => '5000', 'to' => ['type' => 'mpesa', 'phone' => '0722000904'], 'reference' => 'Supplier inv 77'], $as + ['Idempotency-Key' => 'hw-pay-1'])
            ->assertCreated()->json();
        $this->assertGreaterThan(0, (float) $p['fee'], 'paying out to M-PESA is charged');
        $this->assertSame($before - (int) round((float) $p['total'] * 100), $this->balance($wallet), 'amount and fee come from the business wallet');

        $this->postJson('/api/v1/payments', ['amount' => '1000', 'to' => ['sharet_id' => $supplier->sharet_id]], $as + ['Idempotency-Key' => 'hw-pay-2'])
            ->assertCreated()->assertJsonPath('status', 'paid')->assertJsonPath('fee', '0.00');
        $this->assertSame(100_000, $this->balance($supplier));
        $this->assertSame(0, $this->balance($peter), 'the owner\'s personal wallet is untouched');
        $this->assertSame(0, $this->balance($platform->fresh()->walletUser()), 'the platform never holds the money');
    }

    public function test_live_payouts_need_the_business_own_verification(): void
    {
        [, $h] = $this->platform();
        [$c, $peter, $grace] = $this->hardware('0', verified: false);
        $this->connectBusiness($h, $c, $peter, $grace);

        $this->postJson('/api/v1/payments', ['amount' => '100', 'to' => ['type' => 'mpesa', 'phone' => '0722000904']], $h + ['Sharet-Account' => $c->sharet_id, 'Idempotency-Key' => 'unverified-1'])
            ->assertForbidden()->assertJsonPath('type', 'https://sharet.africa/docs/errors#business_not_verified');
        $this->postJson('/api/v1/payment-requests', ['amount' => '100'], $h + ['Sharet-Account' => $c->sharet_id, 'Idempotency-Key' => 'unverified-2'])
            ->assertForbidden()->assertJsonPath('type', 'https://sharet.africa/docs/errors#business_not_verified');
    }

    public function test_collections_as_the_business_land_in_the_business_wallet(): void
    {
        [, $h] = $this->platform();
        $peter = $this->person('Peter Kamau', '0', 'standard');
        $c = $this->business($peter, 'Mwangi Hardware');   // Peter alone: collect-only needs one approval
        [$link, $token] = $this->link($h, ['collect']);
        $this->actingAs($peter)->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id]);
        $this->assertSame('active', ApiConnection::where('public_id', $link['id'])->value('status'));
        $as = $h + ['Sharet-Account' => $c->sharet_id];

        $r = $this->postJson('/api/v1/payment-requests', ['amount' => '1500', 'reference' => 'Invoice 1001'], $as + ['Idempotency-Key' => 'hw-req-1'])
            ->assertCreated()->assertJsonPath('payee.sharet_id', $c->sharet_id)->json();
        $akinyi = $this->person('Akinyi Odhiambo', '3000');
        $this->actingAs($akinyi)->post('/r/'.basename(parse_url($r['pay_url'], PHP_URL_PATH)).'/sharet', ['pin' => '4826'])->assertSessionHasNoErrors();

        $this->getJson("/api/v1/payment-requests/{$r['id']}", $as)->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(150_000, $this->balance($c->walletUser()));
        $this->assertSame(0, $this->balance($peter));

        $this->postJson('/api/v1/payments', ['amount' => '100', 'to' => ['sharet_id' => $akinyi->sharet_id]], $as + ['Idempotency-Key' => 'hw-pay-x'])
            ->assertForbidden()->assertJsonPath('type', 'https://sharet.africa/docs/errors#not_allowed_by_account');
    }

    public function test_a_sole_owner_cannot_give_payout_rights_alone(): void
    {
        [, $h] = $this->platform();
        $peter = $this->person('Peter Kamau', '0', 'standard');
        $c = $this->business($peter, 'Mwangi Hardware');
        [$link, $token] = $this->link($h);

        $this->actingAs($peter)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id])
            ->assertSessionHasErrors('account');
        $this->assertSame('pending', ApiConnection::where('public_id', $link['id'])->value('status'));
    }

    public function test_a_non_member_cannot_connect_a_business(): void
    {
        [, $h] = $this->platform();
        [$c] = $this->hardware();
        $stranger = $this->person('Otieno Ouma', '0', 'standard');
        [$link, $token] = $this->link($h);

        $this->actingAs($stranger)->get("/connect/$token")->assertOk()->assertDontSee('Mwangi Hardware')->assertDontSee('Which account should');
        $this->actingAs($stranger)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id])
            ->assertSessionHasErrors('account');
        $this->assertSame('pending', ApiConnection::where('public_id', $link['id'])->value('status'));
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $c->sharet_id])->assertForbidden();
    }

    public function test_a_member_without_the_right_role_cannot_connect(): void
    {
        [, $h] = $this->platform();
        [$c, $peter, $grace] = $this->hardware();
        $maker = $this->person('Mary Maker', '0', 'standard');
        $this->member($c, $maker, 'maker');
        [$link, $token] = $this->link($h);

        foreach ([$maker, $grace] as $who) {
            $this->actingAs($who)->get("/connect/$token")->assertOk()->assertDontSee('Which account should');
            $this->actingAs($who)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id])
                ->assertSessionHasErrors(['account' => 'Only an owner of the business can connect it. Ask the owner, or connect your personal account.']);
        }
        $this->assertSame('pending', ApiConnection::where('public_id', $link['id'])->value('status'));

        // A maker can't be the second approver either
        $this->actingAs($peter)->post("/connect/$token/approve", ['pin' => '4826', 'account' => $c->sharet_id]);
        $this->actingAs($maker)->from("/connect/$token")->post("/connect/$token/approve", ['pin' => '4826'])->assertSessionHasErrors('connect');
        $this->assertSame('awaiting_approval', ApiConnection::where('public_id', $link['id'])->value('status'));
    }

    public function test_an_owner_sees_and_revokes_the_connection_in_business_settings(): void
    {
        [, $h] = $this->platform();
        [$c, $peter, $grace] = $this->hardware();
        $con = $this->connectBusiness($h, $c, $peter, $grace);

        $this->actingAs($peter)->getJson('/settings/business/connections')->assertOk()
            ->assertJsonPath('data.0.platform', 'Breve')->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.scopes', 'collect payments for the business and send money from the business wallet');
        $this->actingAs($grace)->getJson('/settings/business/connections')->assertForbidden();
        $this->actingAs($grace)->postJson("/settings/business/connections/{$con->id}/disconnect")->assertForbidden();

        $otherOwner = $this->person('Wanjiku Njeri', '0', 'standard');
        $this->business($otherOwner, 'Njeri Supplies');
        $this->actingAs($otherOwner)->postJson("/settings/business/connections/{$con->id}/disconnect")->assertNotFound();
        $this->actingAs($peter)->post("/connected-apps/{$con->id}/disconnect")->assertNotFound();   // not on the personal page

        $this->actingAs($peter)->postJson("/settings/business/connections/{$con->id}/disconnect")->assertOk();
        $this->assertSame('revoked', $con->fresh()->status);
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $c->sharet_id])->assertForbidden()->assertJsonPath('type', 'https://sharet.africa/docs/errors#not_connected');
        Http::assertSent(fn (HttpRequest $r) => ($r['type'] ?? null) === 'account.disconnected' && $r['data']['account']['sharet_id'] === $c->sharet_id && $r['data']['account']['type'] === 'business');
    }

    public function test_an_owner_can_still_connect_their_personal_account(): void
    {
        [, $h] = $this->platform();
        [$c, $peter] = $this->hardware();
        [$link, $token] = $this->link($h);

        $this->actingAs($peter)->post("/connect/$token/approve", ['pin' => '4826', 'account' => 'personal']);
        $con = ApiConnection::where('public_id', $link['id'])->first();
        $this->assertSame('active', $con->status, 'personal connections need one approval, as before');
        $this->assertSame($peter->id, $con->account_user_id);
        $this->assertNull($con->company_id);
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $peter->sharet_id])->assertOk()->assertJsonPath('sharet_id', $peter->sharet_id);
        $this->getJson('/api/v1/accounts/me', $h + ['Sharet-Account' => $c->sharet_id])->assertForbidden();
        Http::assertSent(fn (HttpRequest $r) => ($r['type'] ?? null) === 'account.connected' && $r['data']['account']['type'] === 'personal' && $r['data']['account']['business_name'] === null);
    }
}
