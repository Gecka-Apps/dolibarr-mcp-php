<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use phpseclib4\Crypt\RSA;

abstract class TestCase extends BaseTestCase
{
    /**
     * Passport key pair shared by the whole run: generating one per test
     * would dominate the run time.
     *
     * @var array{private: string, public: string}|null
     */
    private static ?array $passportKeys = null;

    /**
     * Give Passport keys through configuration, so no test reads or writes
     * the key files of the instance.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (self::$passportKeys === null) {
            $key = RSA::createKey(2048);
            self::$passportKeys = ['private' => (string) $key, 'public' => (string) $key->getPublicKey()];
        }

        config([
            'passport.private_key' => self::$passportKeys['private'],
            'passport.public_key' => self::$passportKeys['public'],
        ]);
    }
}
