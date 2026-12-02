<?php

namespace Tests\Feature;

use App\Ledger\Invariants;
use App\Ledger\Ledger;
use App\Models\RailRequest;
use App\Models\ReferralReward;
use App\Models\RampOrder;
use App\Models\User;
use App\Ramp\RampOrders;
use App\Referrals\Referrals;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The inviter earns 50% of what Sharet kept on each payment their invited friend makes, paid once a day from Sharet's money. */
class ReferralCashbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([LedgerAccountSeeder::class]);
    }

    private function person(string $phone, string $name, string $kyc = 'basic', ?int $by = null): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name]);
        $u->forceFill(['kyc_level' => $kyc, 'referred_by' => $by, 'referred_at' => $by ? now() : null])->save();

        return $u->fresh();
    }

    /** A finished Cloud9 payout from $u: fee 30.00, Cloud9 kept 10.00 → Sharet kept 20.00. */
    private function payout(User $u): RampOrder
    {
        $req = RailRequest::create(['rail' => 'cloud9', 'kind' => 'payout', 'reference' => 'r-'.Str::random(6), 'provider_reference' => Str::random(8), 'receipt' => 'NL'.Str::random(8),
            'amount' => 100000, 'currency' => 'KES', 'party' => '254722000000', 'status' => 'succeeded', 'meta' => ['charge' => 1000]]);

        return RampOrder::create(['uuid' => (string) Str::uuid(), 'user_id' => $u->id, 'rail' => 'cloud9', 'destination_type' => 'phone', 'destination' => ['phone' => '254722000000'],
            'payer_phone' => $u->phone, 'funding' => 'wallet', 'amount' => 100000, 'fee' => 3000, 'excise' => 0, 'rounding' => 0, 'total' => 103000, 'currency' => 'KES',
            'status' => 'paid', 'quote_expires_at' => now(), 'payout_request_id' => $req->id, 'timeline' => []]);
    }

    public function test_the_inviter_earns_half_of_sharets_markup_and_is_paid_once_a_day(): void
    {
        $dennis = $this->person('0717492048', 'Dennis Kibet');
        $jane = $this->person('0712345678', 'Jane Wanjiru', by: $dennis->id);

        $o = $this->payout($jane);   // the saved hook earns it
        $r = ReferralReward::sole();
        $this->assertSame([$dennis->id, $jane->id, 2000, 1000, 'cloud9', 'earned'], [$r->referrer_id, $r->referee_id, $r->sharet_kept, $r->cashback, $r->rail, $r->status]);
        Referrals::earn($o->fresh());   // once per payment
        $this->assertSame(1, ReferralReward::count());

        $this->payout($jane);
        $this->assertSame(1, Referrals::pay());
        $this->assertSame(2000, app(RampOrders::class)->walletBalance($dennis));                // 2 × KES 10
        $this->assertSame(2000, app(Ledger::class)->account('5200')->fresh()->natural());      // Sharet's marketing cost
        $this->assertSame(0, ReferralReward::where('status', 'earned')->count());
        $credit = RampOrder::where('user_id', $dennis->id)->sole();
        $this->assertSame('referral_cashback', $credit->destination['via']);
        $this->assertSame(0, Referrals::pay());   // nothing left
    }

    public function test_no_cashback_without_id_checks_for_the_same_person_or_beyond_twenty_friends_a_month(): void
    {
        $dennis = $this->person('0717492048', 'Dennis Kibet');
        $unverified = $this->person('0711000001', 'Amina Otieno', kyc: 'none', by: $dennis->id);
        $this->payout($unverified);
        $this->assertSame(0, ReferralReward::count());

        for ($i = 0; $i < 21; $i++) {
            $this->payout($this->person('07'.(20000000 + $i), 'Friend Number', by: $dennis->id));
        }
        $this->assertSame(20, ReferralReward::count());   // the 21st friend this month earns nothing
    }

    public function test_the_revenue_page_and_the_cashback_use_the_same_figures(): void
    {
        $dennis = $this->person('0717492048', 'Dennis Kibet');
        $o = $this->payout($this->person('0712345678', 'Jane Wanjiru', by: $dennis->id));
        $this->assertSame(2000, \App\Ramp\Revenue::split($o)['sharet']);
        $this->assertSame(intdiv(\App\Ramp\Revenue::split($o)['sharet'], 2), ReferralReward::sole()->cashback);
    }
}
