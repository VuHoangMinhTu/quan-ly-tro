<?php

namespace Tests;

use App\Services\PayOSService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\OfflinePayOSService;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(PayOSService::class, OfflinePayOSService::class);
    }
}
