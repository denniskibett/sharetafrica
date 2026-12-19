<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\People;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SignupChartTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_sign_up_is_counted_once_per_nairobi_day_even_without_a_lane(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:00', 'Africa/Nairobi'));
        // 15 Dec: three people the same day, two of them haven't picked a lane
        foreach (['undecided', 'undecided', 'merchant'] as $i => $intent) {
            User::factory()->create(['intent' => $intent, 'created_at' => Carbon::parse('2026-12-15 10:0'.$i, 'Africa/Nairobi')]);
        }
        // 22:30 UTC on 16 Dec is 01:30 on 17 Dec in Nairobi
        User::factory()->create(['intent' => 'individual', 'created_at' => Carbon::parse('2026-12-16 22:30', 'UTC')]);

        [$labels, $all] = People::signupSeries(30);
        $day = fn (string $d) => $all[array_search($d, $labels, true)];
        $this->assertSame(3, $day('15 Dec'));
        $this->assertSame(0, $day('16 Dec'));
        $this->assertSame(1, $day('17 Dec'));
        $this->assertSame(2, People::signupSeries(30, 'none')[1][array_search('15 Dec', $labels, true)]);

        // the lanes plus "Not chosen yet" add up to everyone
        $sum = collect(array_keys(People::LANES))->push('none')->sum(fn ($lane) => array_sum(People::signupSeries(30, $lane)[1]));
        $this->assertSame(array_sum($all), $sum);
        $this->assertSame(4, $sum);
    }
}
