<?php

namespace Tests\Feature\Mobile;

use App\Models\User;
use App\Ramp\RampOrders;
use App\Security\Lockdown;
use App\Support\TransactionPin;
use Database\Seeders\LedgerAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** v2.28: saved payees and in-app verification over the mobile API. */
class PayeesAndKycApiTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = 'android-test-0002';

    protected function setUp(): void
    {
        parent::setUp();
        config(['rails.default' => 'simulator', 'rails.simulator.delay' => 0, 'security.lockdown_file' => sys_get_temp_dir().'/payees-lock-'.uniqid().'.json']);
        Lockdown::forget();
        $this->seed(LedgerAccountSeeder::class);
    }

    private function signIn(User $u): array
    {
        $token = $this->postJson('/api/mobile/v1/auth/login', ['identifier' => $u->phone, 'password' => 'Secret-pass-1', 'device_id' => self::DEVICE, 'platform' => 'android'])
            ->assertCreated()->json('token');

        return ['Authorization' => "Bearer $token", 'X-Device-Id' => self::DEVICE];
    }

    private function person(string $phone, string $name, string $kyc = 'basic'): User
    {
        $u = User::factory()->create(['phone' => $phone, 'name' => $name, 'password' => bcrypt('Secret-pass-1')]);
        $u->forceFill(['kyc_level' => $kyc])->save();
        TransactionPin::set($u, '4826');

        return $u;
    }

    public function test_payees_are_saved_once_listed_pinned_first_and_count_paid_payments(): void
    {
        $juma = $this->person('0712345678', 'Juma Otieno');
        $orders = app(RampOrders::class);
        $o = $orders->confirm($orders->topUp($juma, '5000'));
        while (! $o->final()) {
            $o = $orders->refresh($o);
        }
        $h = $this->signIn($juma);

        $kplc = $this->postJson('/api/mobile/v1/payees', ['type' => 'paybill', 'destination' => ['paybill' => '888880', 'account' => '54001234'], 'category' => 'Utilities'], $h)
            ->assertCreated()->assertJsonPath('name', 'KPLC prepaid')->assertJsonPath('subtitle', 'Paybill 888880 · 54001234')->assertJsonPath('tag', 'personal')->json();
        // the same destination again updates the same payee
        $this->postJson('/api/mobile/v1/payees', ['type' => 'paybill', 'destination' => ['paybill' => '888880', 'account' => '54001234'], 'name' => 'Home power'], $h)
            ->assertCreated()->assertJsonPath('id', $kplc['id'])->assertJsonPath('name', 'Home power');
        $bank = $this->postJson('/api/mobile/v1/payees', ['type' => 'bank', 'destination' => ['bank' => 'equity', 'account' => '0170123456789'], 'pinned' => true], $h)
            ->assertCreated()->assertJsonPath('name', 'Equity Bank')->json();
        $this->assertStringEndsWith('images/partners/equity.png', $bank['logo']);
        $this->postJson('/api/mobile/v1/payees', ['type' => 'phone', 'destination' => ['phone' => 'not a phone']], $h)->assertStatus(422);
        $this->postJson('/api/mobile/v1/payees', ['type' => 'paybill', 'destination' => ['paybill' => '888880'], 'category' => 'Jewellery'], $h)->assertStatus(422);

        $list = $this->getJson('/api/mobile/v1/payees', $h)->assertOk()->json('data');
        $this->assertSame(['Equity Bank', 'Home power'], array_column($list, 'name'));   // pinned first

        // paying it counts
        $q = $orders->quote($juma->fresh(), 'paybill', ['paybill' => '888880', 'account' => '54001234'], '1500', null, 'wallet');
        $q = $orders->confirm($q);
        while (! $q->final()) {
            $q = $orders->refresh($q);
        }
        $row = collect($this->getJson('/api/mobile/v1/payees', $h)->json('data'))->firstWhere('id', $kplc['id']);
        $this->assertSame([1, '1,500.00'], [$row['times_paid'], $row['last_amount']]);

        $this->patchJson('/api/mobile/v1/payees/'.$kplc['id'], ['tag' => 'business', 'category' => null], $h)->assertOk()->assertJsonPath('tag', 'business')->assertJsonPath('category', null);
        $this->deleteJson('/api/mobile/v1/payees/'.$kplc['id'], [], $h)->assertOk();
        $this->assertCount(1, $this->getJson('/api/mobile/v1/payees', $h)->json('data'));

        // nobody else's
        $other = $this->person('0722000111', 'Akinyi Achieng');
        $this->patchJson('/api/mobile/v1/payees/'.$bank['id'], ['name' => 'Mine now'], $this->signIn($other))->assertNotFound();
    }

    public function test_verification_photos_can_be_sent_from_the_app_one_at_a_time(): void
    {
        Storage::fake('local');
        $amina = $this->person('0733111222', 'Amina Wanjiru', 'none');
        $h = $this->signIn($amina);

        $state = $this->getJson('/api/mobile/v1/kyc', $h)->assertOk()->assertJsonPath('level', 'none')->json();
        $this->assertSame(['id_front', 'id_back', 'selfie_center', 'selfie_left', 'selfie_right'], array_column($state['documents'], 'type'));
        $this->assertFalse($state['documents'][0]['uploaded']);

        $this->post('/api/mobile/v1/kyc/documents/selfie_center', ['file' => UploadedFile::fake()->image('me.jpg', 1200, 1600)], $h + ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('documents.2.uploaded', true);
        $this->post('/api/mobile/v1/kyc/documents/selfie_left', ['file' => UploadedFile::fake()->image('tiny.jpg', 200, 200)], $h + ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->post('/api/mobile/v1/kyc/documents/signature', ['file' => UploadedFile::fake()->image('s.png', 800, 300)], $h + ['Accept' => 'application/json'])
            ->assertNotFound();   // only the verification photos here
    }
}
