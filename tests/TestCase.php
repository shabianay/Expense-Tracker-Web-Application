<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test tidak bergantung pada hasil `npm run build` (public/build/manifest.json),
        // jadi tetap jalan di checkout bersih seperti GitHub Actions.
        $this->withoutVite();
    }
}
