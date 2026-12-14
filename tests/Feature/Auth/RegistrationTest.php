<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/**
 * This is an internal tool: public self-registration is disabled by default
 * (config guild.allow_registration). Administrators create user accounts.
 */
class RegistrationTest extends TestCase
{
    public function test_public_registration_is_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('guild.allow_registration'));

        $this->get('/register')->assertNotFound();
    }
}
