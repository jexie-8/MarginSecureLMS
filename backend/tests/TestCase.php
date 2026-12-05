<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Administrators must have MFA, so the administrators that tests create
        // are already enrolled. Clear mfa_confirmed_at afterwards for one who is not.
        User::creating(function (User $user): void {
            if ($user->requiresMfa() && ! array_key_exists('mfa_confirmed_at', $user->getAttributes())) {
                $user->mfa_confirmed_at = now();
            }
        });
    }

    /**
     * In production every request is a fresh process. Inside one test several
     * requests share one application, so the Sanctum guard would remember the
     * first user it resolved and the default guard would stay on "sanctum".
     * Reset both after each request so tests behave like separate requests.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $this->app['auth']->guard('sanctum')->forgetUser();
            $this->app['auth']->shouldUse('web');
        }
    }
}
