<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \App\Helpers\SystemHelper::clearCache();   // the per-request settings memo must not leak between tests
        // No test ever reaches a real Cloud9, Safaricom, KenyaSMS or any other outside service: an unfaked call fails
        // at once instead of waiting on the network (and code that must survive an outage catches it)
        Http::preventStrayRequests();
    }
}
