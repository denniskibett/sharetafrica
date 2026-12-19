<?php

namespace Tests\Feature\Business;

use App\Business\Businesses;
use App\Business\Team;
use App\Ledger\Invariants;
use App\Models\BusinessMember;
use App\Models\Company;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Support\Kyc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** v2.29 My businesses: personal first, add a business, switch between them, fund them. */
class MyBusinessesTest extends TestCase
{
    use BusinessTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBusiness();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
    }

    private function key(array $h, ?string $key = null): array
    {
        return $h + ['Idempotency-Key' => $key ?? (string) Str::uuid()];
    }

    /** A person with one verified business they own; returns [person, company]. */
    private function owner(string $name = 'Wanjiku Mwangi', string $personal = '0'): array
    {
        $u = $this->person($name, $personal);
        $u->forceFill(['onboarding_status' => 'active'])->save();
        $c = app(Businesses::class)->add($u, ['name' => $name.' Crafts', 'type' => 'sole_proprietor']);
        $c->verify();

        return [$u->fresh(), $c->fresh()];
    }

    private function balance(User $u): int
    {
        return app(RampOrders::class)->walletBalance($u);
    }

    private function assertLedgerSound(): void
    {
        $this->assertTrue(Invariants::passed(app(Invariants::class)->run()));
    }

    // ------------------------------------------------------------------ personal first

    public function test_sign_up_lands_in_the_personal_flow_with_no_lane_step(): void
    {
        config(['onboarding.open' => true]);
        $this->post('/register', ['name' => 'Joseph Kerekezi', 'email' => 'joseph@mail.co', 'phone' => '+254700000001',
            'password' => 'password', 'password_confirmation' => 'password']);
        $u = User::where('email', 'joseph@mail.co')->firstOrFail();
        $this->get('/dashboard')->assertRedirect(route('onboarding.welcome'));
        $this->get('/onboarding')->assertRedirect(route('onboarding.individual'));
        $this->assertSame('individual', $u->fresh()->intent);
        $this->get('/onboarding/individual')->assertOk()->assertDontSee('name="lane"', false);
    }

    public function test_someone_who_already_picked_another_lane_keeps_it(): void
    {
        $u = User::factory()->create(['onboarding_status' => 'invited', 'intent' => 'merchant']);
        $this->actingAs($u)->get('/onboarding')->assertRedirect(route('onboarding.choose_lane'));
        $this->assertSame('merchant', $u->fresh()->intent);
    }

    // ------------------------------------------------------------------ add a business

    public function test_a_verified_person_adds_a_business_and_becomes_its_owner(): void
    {
        $u = $this->person('Wanjiku Mwangi');
        $h = $this->phone($u);
        $res = $this->postJson('/api/mobile/v1/businesses', ['name' => 'Wanjiku Crafts', 'type' => 'limited_company'], $h)->assertCreated()
            ->assertJsonPath('business.name', 'Wanjiku Crafts')->assertJsonPath('business.role', 'owner')->assertJsonPath('next', 'verify_business');
        $c = Company::findOrFail($res->json('business.id'));
        $wallet = $c->walletUser();
        $this->assertTrue($wallet->is_business_wallet);
        $this->assertNotSame($u->id, $wallet->id);
        $m = BusinessMember::where('company_id', $c->id)->where('user_id', $u->id)->firstOrFail();
        $this->assertSame(['owner', $u->id], [$m->role, $m->added_by]);
        $this->assertSame($c->id, $u->fresh()->company_id);   // switched in, ready for Business settings
        $this->assertSame('business', $c->type);
        $this->assertSame('limited_company', decrypt($c->settings['kyb'])['type']);
        $this->assertTrue($u->fresh()->hasRole('merchant'));
    }

    public function test_a_shop_is_a_merchant_company_and_a_person_can_add_several(): void
    {
        $u = $this->person('Wanjiku Mwangi');
        $h = $this->phone($u);
        $a = $this->postJson('/api/mobile/v1/businesses', ['name' => 'Duka Moja', 'type' => 'merchant'], $h)->assertCreated()->json('business.id');
        $b = $this->postJson('/api/mobile/v1/businesses', ['name' => 'Duka Mbili', 'type' => 'partnership'], $h)->assertCreated()->json('business.id');
        $this->assertNotSame($a, $b);
        $this->assertSame('merchant', Company::find($a)->type);
        $this->assertSame($b, $u->fresh()->company_id);
        $this->getJson('/api/mobile/v1/businesses', $h)->assertOk()->assertJsonCount(2, 'businesses')->assertJsonPath('current.id', $b)
            ->assertJsonPath('personal.current', false)->assertJsonPath('can_add', true);
        $this->postJson('/api/mobile/v1/businesses', ['name' => 'Bad', 'type' => 'nonsense'], $h)->assertStatus(422)->assertJsonValidationErrors('type');
    }

    public function test_adding_a_business_needs_the_person_verified_first(): void
    {
        $u = $this->person('Juma Otieno', '0', 'none');
        $h = $this->phone($u);
        $this->postJson('/api/mobile/v1/businesses', ['name' => 'Juma Ltd', 'type' => 'sole_proprietor'], $h)->assertStatus(422)
            ->assertJsonPath('errors.owner.0', fn ($m) => str_contains($m, 'Verify your personal account first'));
        $this->assertSame(0, Company::count());
        $this->getJson('/api/mobile/v1/businesses', $h)->assertJsonPath('can_add', false);
    }

    public function test_the_web_form_adds_a_business_and_leads_into_business_settings(): void
    {
        $u = $this->person('Wanjiku Mwangi');
        $this->actingAs($u)->get('/businesses/new')->assertOk()->assertSee('Add a business');
        $this->post('/businesses', ['name' => 'Kiosk', 'type' => 'sole_proprietor'])->assertRedirect(route('settings.company'));
        $this->assertSame('Kiosk', $u->fresh()->company->name);
        $this->assertSame('owner', Team::membership($u->fresh())->role);
        $this->actingAs($this->person('Peter Unverified', '0', 'none'))->get('/businesses/new')->assertOk()->assertSee('Verify your personal account first');
    }

    // ------------------------------------------------------------------ switcher

    public function test_the_switcher_only_goes_into_businesses_the_person_belongs_to(): void
    {
        [$wanjiku, $mine] = $this->owner('Wanjiku Mwangi');
        [, $theirs] = $this->owner('Otieno Kamau');
        $h = $this->phone($wanjiku);

        $this->postJson("/api/mobile/v1/businesses/{$theirs->id}/switch", [], $h)->assertForbidden()->assertJsonPath('error', 'not_a_member');
        $this->assertSame($mine->id, $wanjiku->fresh()->company_id);

        $this->postJson('/api/mobile/v1/businesses/0/switch', [], $h)->assertOk()->assertJsonPath('current', null)->assertJsonPath('personal.current', true);
        $this->assertNull($wanjiku->fresh()->company_id);
        $this->postJson('/api/mobile/v1/businesses/personal/switch', [], $h)->assertOk();
        $this->postJson("/api/mobile/v1/businesses/{$mine->id}/switch", [], $h)->assertOk()->assertJsonPath('current.id', $mine->id)->assertJsonPath('current.role', 'owner');
        $this->assertSame($mine->id, $wanjiku->fresh()->company_id);
    }

    public function test_any_role_can_switch_in_and_the_switch_is_logged(): void
    {
        [, $c] = $this->owner('Wanjiku Mwangi');
        $viewer = $this->person('Peter Njoroge');
        $this->member($c, $viewer, 'viewer');
        $this->actingAs($viewer)->post('/businesses/switch', ['business' => (string) $c->id])->assertRedirect(route('dashboard'));
        $this->assertSame($c->id, $viewer->fresh()->company_id);
        $this->assertSame('viewer', Team::membership($viewer->fresh())->role);
        $audit = Kyc::data($viewer->fresh())['audit'];
        $this->assertSame('business_switched:'.$c->id, end($audit)['step']);

        $this->post('/businesses/switch', ['business' => 'personal'])->assertRedirect(route('dashboard'));
        $this->assertNull($viewer->fresh()->company_id);
        $other = $this->owner('Otieno Kamau')[1];
        $this->post('/businesses/switch', ['business' => (string) $other->id])->assertRedirect()->assertSessionHasErrors('business');
        $this->assertNull($viewer->fresh()->company_id);
    }

    public function test_team_membership_follows_the_switch(): void
    {
        $u = $this->person('Wanjiku Mwangi');
        $one = app(Businesses::class)->add($u, ['name' => 'Alpha', 'type' => 'sole_proprietor']);
        $two = app(Businesses::class)->add($u->fresh(), ['name' => 'Beta', 'type' => 'partnership']);
        $this->assertSame($two->id, Team::membership($u->fresh())->company_id);   // the oldest is Alpha; the current one is Beta
        app(Businesses::class)->switch($u->fresh(), $one->id);
        $this->assertSame($one->id, Team::membership($u->fresh())->company_id);
        // a business team role elsewhere: still a maker in Beta while owner of Alpha
        $this->member($two, $x = $this->person('Peter Njoroge'), 'maker');
        $this->assertSame($two->id, Team::membership($x->fresh())->company_id);   // no current business yet: their oldest membership
    }

    public function test_the_header_names_the_current_account_with_a_business_badge(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi');
        $this->actingAs($u)->get('/dashboard')->assertOk()->assertSee($c->name)->assertSee('Business')->assertSee(route('businesses.switch'), false);
        $u->forceFill(['company_id' => null])->save();
        $this->get('/dashboard')->assertOk()->assertSee('Personal')->assertSee(route('businesses.create'), false);
    }

    public function test_the_new_home_renders_its_pieces_for_personal_and_business(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '1500');
        $this->actingAs($u);
        // inside the business: its name and badge, its own wallet, no personal figures or personal actions
        $this->get('/dashboard')->assertOk()->assertSee('Habari, Wanjiku')->assertSee('Available balance')->assertSee($c->name)->assertSee('Business')
            ->assertSee('Fund this business')->assertSee('Back to Personal')->assertDontSee('Pay again')->assertDontSee('Fees and charges');
        // personal: balance card with its four actions, this month, pay again, the payments table with both references
        $u->forceFill(['company_id' => null])->save();
        $this->get('/dashboard')->assertOk()->assertSee('Habari, Wanjiku')->assertSee('Available balance')->assertSee('Add money')->assertSee('Send or pay')
            ->assertSee('Request')->assertSee('Withdraw')->assertSee('This month')->assertSee('Money in')->assertSee('Fees and charges')->assertSee('Statement')
            ->assertSee('Pay again')->assertSee('Recent payments')->assertSee('Sharet ref')->assertSee('M-PESA / bank ref')->assertSee('All activity');
        $this->getJson(route('pay.index'))->assertOk();
    }

    // ------------------------------------------------------------------ fund: M-PESA

    public function test_add_money_to_the_business_collects_from_the_owners_phone_into_the_business_wallet(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi');
        $h = $this->phone($u);
        $res = $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/mpesa", ['amount' => '5000'], $this->key($h))->assertCreated();
        $o = RampOrder::where('uuid', $res->json('order.uuid'))->firstOrFail();
        $wallet = $c->walletUser();
        $this->assertSame([$wallet->id, 'wallet'], [$o->user_id, $o->destination_type]);
        $this->assertStringContainsString(substr(preg_replace('/\D/', '', $u->phone), -9), $o->payer_phone);   // the owner's phone pays
        $this->assertTrue(RampOrders::topUpCharged($o));   // businesses pay the money-in charges
        $this->settle($o);
        $this->assertSame(500000, $this->balance($wallet));
        $this->assertSame(0, $this->balance($u));
        $this->assertLedgerSound();
    }

    public function test_only_members_who_may_fund_can_and_an_unverified_business_cannot(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi');
        $viewer = $this->person('Peter Njoroge', '1000');
        $this->member($c, $viewer, 'viewer');
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/mpesa", ['amount' => '500'], $this->key($this->phone($viewer)))->assertForbidden();
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '500', 'pin' => '4826'], $this->key($this->phone($viewer)))->assertForbidden();
        $outsider = $this->person('Otieno Kamau');
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/mpesa", ['amount' => '500'], $this->key($this->phone($outsider)))->assertForbidden()->assertJsonPath('error', 'not_a_member');

        $new = app(Businesses::class)->add($u->fresh(), ['name' => 'Not Yet', 'type' => 'sole_proprietor']);
        $this->postJson("/api/mobile/v1/businesses/{$new->id}/fund/mpesa", ['amount' => '500'], $this->key($this->phone($u)))->assertForbidden()->assertJsonPath('error', 'business_not_verified');
    }

    public function test_the_fund_screen_shows_balances_and_what_the_person_may_do(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '2000');
        $this->getJson("/api/mobile/v1/businesses/{$c->id}/fund", $this->phone($u))->assertOk()
            ->assertJsonPath('business.role', 'owner')->assertJsonPath('personal_balance', '2,000.00')->assertJsonPath('business.balance', '0.00')
            ->assertJsonPath('can', ['mpesa' => true, 'move_in' => true, 'move_out' => true]);
        $this->actingAs($u)->get('/businesses/fund')->assertOk()->assertSee('Move from my personal wallet')->assertSee('Move to my personal wallet');
        $outsider = $this->person('Otieno Kamau');
        $this->getJson("/api/mobile/v1/businesses/{$c->id}/fund", $this->phone($outsider))->assertForbidden();
    }

    // ------------------------------------------------------------------ fund: personal to business

    public function test_moving_from_personal_to_business_is_free_needs_the_pin_and_books_once(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '3000');
        $h = $this->phone($u);
        $wallet = $c->walletUser();
        $key = (string) Str::uuid();

        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '1000', 'pin' => '0000'], $this->key($h))->assertStatus(422);
        $this->assertSame(300000, $this->balance($u));

        $first = $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '1000', 'pin' => '4826'], $this->key($h, $key))->assertCreated();
        $replay = $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '1000', 'pin' => '4826'], $this->key($h, $key))->assertCreated();
        $this->assertSame($first->json('order.uuid'), $replay->json('order.uuid'));
        $this->assertSame($key, $first->json('order.uuid'));
        $this->assertSame([200000, 100000], [$this->balance($u), $this->balance($wallet)]);   // no fee
        $this->assertSame(0, (int) RampOrder::where('uuid', $key)->value('fee'));

        // even past the app's key cache, the same payment id is one payment
        app(Businesses::class)->moveIn($u->fresh(), $c->id, '1000', '4826', $key);
        $this->assertSame([200000, 100000], [$this->balance($u), $this->balance($wallet)]);
        $this->assertLedgerSound();
    }

    public function test_a_move_cannot_exceed_the_wallet_or_skip_the_freeze(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '500');
        $h = $this->phone($u);
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '900', 'pin' => '4826'], $this->key($h))->assertStatus(422)->assertJsonValidationErrors('amount');
        $u->forceFill(['frozen_at' => now()])->save();
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-in", ['amount' => '100', 'pin' => '4826'], $this->key($h))->assertStatus(422);
        $this->assertSame(0, $this->balance($c->walletUser()));
    }

    // ------------------------------------------------------------------ business to personal

    public function test_only_the_owner_moves_business_money_to_a_personal_wallet(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '4000');
        app(Businesses::class)->moveIn($u->fresh(), $c->id, '4000', '4826');
        $maker = $this->person('Peter Njoroge');
        $checker = $this->person('Amina Said');
        $this->member($c, $maker, 'maker');
        $this->member($c, $checker, 'checker');
        foreach ([$maker, $checker] as $p) {
            $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '500', 'pin' => '4826'], $this->key($this->phone($p)))
                ->assertForbidden()->assertJsonPath('error', 'not_allowed');
        }
        $this->assertSame(400000, $this->balance($c->walletUser()));

        $key = (string) Str::uuid();
        $h = $this->phone($u);
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '1500', 'pin' => '1111'], $this->key($h))->assertStatus(422);
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '1500', 'pin' => '4826'], $this->key($h, $key))->assertCreated();
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '1500', 'pin' => '4826'], $this->key($h, $key))->assertCreated();   // replay
        $this->assertSame([250000, 150000], [$this->balance($c->walletUser()), $this->balance($u)]);
        $this->assertLedgerSound();
    }

    public function test_moving_out_respects_the_owners_approval_limit_and_the_two_approver_rule(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '9000');
        config(['pricing.limits.business.per_order' => 100_000_000_000, 'pricing.limits.business.per_day' => 100_000_000_000]);
        app(Businesses::class)->moveIn($u->fresh(), $c->id, '9000', '4826');
        $h = $this->phone($u);
        BusinessMember::where('company_id', $c->id)->where('user_id', $u->id)->update(['approval_limit' => 100_000]);   // KES 1,000
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '2000', 'pin' => '4826'], $this->key($h))->assertForbidden()->assertJsonPath('error', 'over_approval_limit');
        BusinessMember::where('company_id', $c->id)->where('user_id', $u->id)->update(['approval_limit' => null]);
        config(['business.two_checkers_above' => 500_000]);   // KES 5,000
        $this->postJson("/api/mobile/v1/businesses/{$c->id}/fund/move-out", ['amount' => '6000', 'pin' => '4826'], $this->key($h))->assertForbidden()->assertJsonPath('error', 'needs_two_approvers');
        $this->assertSame(900000, $this->balance($c->walletUser()));
    }

    public function test_the_web_move_forms_work_and_show_the_rule_when_refused(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '2000');
        $this->actingAs($u)->post(route('pay.businesses.move-in', $c->id), ['amount' => '1200', 'pin' => '4826', 'ref' => (string) Str::uuid()])
            ->assertRedirect(route('businesses.fund', ['business' => $c->id]));
        $this->assertSame(120000, $this->balance($c->walletUser()));
        $maker = $this->person('Peter Njoroge');
        $this->member($c, $maker, 'maker');
        $this->actingAs($maker)->from('/businesses/fund')->post(route('pay.businesses.move-out', $c->id), ['amount' => '100', 'pin' => '4826'])
            ->assertRedirect('/businesses/fund')->assertSessionHasErrors('amount');
        $this->assertSame(120000, $this->balance($c->walletUser()));
        $this->actingAs($u)->post(route('pay.businesses.mpesa', $c->id), ['amount' => '1000'])->assertSessionHas('success');
    }

    public function test_the_ledger_check_command_passes_after_all_the_moves(): void
    {
        [$u, $c] = $this->owner('Wanjiku Mwangi', '2000');
        app(Businesses::class)->moveIn($u->fresh(), $c->id, '800', '4826');
        app(Businesses::class)->moveOut($u->fresh(), $c->id, '300', '4826');
        $this->artisan('ledger:check')->assertSuccessful();
        $this->assertSame([150000, 50000], [$this->balance($u), $this->balance($c->walletUser())]);
    }
}
