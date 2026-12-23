<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\BlocksExternalRequests;

abstract class TestCase extends BaseTestCase
{
    use BlocksExternalRequests;
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blockExternalRequests();
    }

    /**
     * 外部通信の例外がアプリの中で握りつぶされても気づけるよう、テストの最後に確かめる。
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->assertNoExternalRequests();
    }
}
