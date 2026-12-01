<?php

namespace Tests\Feature;

use App\Mail\SharetMail;
use App\Models\RampOrder;
use App\Ramp\RampOrders;
use App\Support\Handle;
use App\Support\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Business\BusinessTestHelpers;
use Tests\TestCase;

/** Payment emails run in one thread per wallet: a person's own, and each business they own. */
class ReceiptThreadTest extends TestCase
{
    use BusinessTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBusiness();
        config(['aml.enabled' => false, 'pricing.receipt_email_min' => 0]);
    }

    /** @return array{0: string, 1: string} this email's Message-ID and the thread it points at */
    private function ids(SharetMail $m): array
    {
        $h = $m->headers();

        return [$h->messageId, $h->references[0]];
    }

    public function test_a_persons_payments_share_one_thread_and_a_business_goes_to_its_owners_in_its_own(): void
    {
        $peter = $this->person('Peter Kamau', '5000');
        $jane = $this->person('Jane Wanjiru');
        $co = $this->business($peter, 'Kamau Logistics Ltd', '20000');
        $orders = app(RampOrders::class);
        Mail::fake();

        $o1 = $orders->transfer($peter->fresh(), Handle::for($jane), '100');
        $o2 = $orders->transfer($peter->fresh(), Handle::for($jane), '200');
        $b1 = $orders->transfer($co->walletUser()->fresh(), Handle::for($jane), '300');
        Mail::fake();   // only what notify() sends from here
        foreach ([$o1, $o2, $b1] as $o) {
            Receipt::notify($o->fresh());
        }

        $toPeter = Mail::sent(SharetMail::class, fn (SharetMail $m) => $m->hasTo($peter->email))->values();
        $this->assertCount(3, $toPeter);   // two personal payments, and the business payment as its owner
        $personal = $toPeter->filter(fn ($m) => $m->subjectLine === 'Your payments on Sharet')->values();
        $business = $toPeter->filter(fn ($m) => $m->subjectLine === 'Kamau Logistics Ltd · payments on Sharet')->values();
        $this->assertCount(2, $personal);
        $this->assertCount(1, $business);

        [$id1, $thread1] = $this->ids($personal[0]);
        [$id2, $thread2] = $this->ids($personal[1]);
        [$idB, $threadB] = $this->ids($business[0]);
        $this->assertSame($thread1, $thread2);          // one running thread for Peter's own payments
        $this->assertNotSame($id1, $id2);               // each email its own message in it
        $this->assertNotSame($thread1, $threadB);       // the business has its own thread
        $this->assertStringContainsString($b1->sharetReference(), $business[0]->data['preheader']);

        // Jane received three: all in her one personal thread; nothing went to the business wallet's own address
        $toJane = Mail::sent(SharetMail::class, fn (SharetMail $m) => $m->hasTo($jane->email));
        $this->assertCount(3, $toJane);
        $this->assertCount(1, $toJane->map(fn ($m) => $this->ids($m)[1])->unique());
        Mail::assertNotSent(SharetMail::class, fn (SharetMail $m) => $m->hasTo($co->walletUser()->email));
        $this->assertSame(3, RampOrder::where('status', 'paid')->whereIn('id', [$o1->id, $o2->id, $b1->id])->count());
    }
}
