<?php

namespace Tests;

use App\Models\User;
use App\Support\OutboundHostGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Host names are not looked up for real in tests: nothing should wait on DNS, or pass or
     * fail by what it happens to answer. "localhost" is this machine and every other name is
     * an ordinary public host; a test about names that lead elsewhere (or nowhere) says so
     * with OutboundHostGuard::resolveUsing().
     */
    protected function setUp(): void
    {
        parent::setUp();

        OutboundHostGuard::resolveUsing(static fn (string $host): array => $host === 'localhost' ? ['127.0.0.1'] : ['203.0.113.10']);
    }

    protected function tearDown(): void
    {
        OutboundHostGuard::resolveUsing(null);

        parent::tearDown();
    }

    /**
     * Authenticate as a fresh **admin** operator.
     * Admin because most feature tests exercise management actions (create/edit/delete), which
     *  restricts to admins; read-only-tier behaviour is covered by tests that build a
     * non-admin `User::factory()->create()` explicitly (see ViewerReadOnlyTest).
     */
    protected function actingAsUser(): User
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);

        return $user;
    }
}
