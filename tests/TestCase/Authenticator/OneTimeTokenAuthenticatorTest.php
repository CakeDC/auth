<?php
declare(strict_types=1);

/**
 * Copyright 2010 - 2026, Cake Development Corporation (https://www.cakedc.com)
 *
 * Licensed under The MIT License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright 2010 - 2026, Cake Development Corporation (https://www.cakedc.com)
 * @license MIT License (http://www.opensource.org/licenses/mit-license.php)
 */

namespace CakeDC\Auth\Test\TestCase\Authenticator;

use Authentication\Authenticator\Result;
use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\ORM\Behavior;
use Cake\ORM\Entity;
use Cake\ORM\Table;
use Cake\TestSuite\TestCase;
use CakeDC\Auth\Authenticator\OneTimeTokenAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

class OneTimeTokenAuthenticatorTest extends TestCase
{
    /**
     * Tokens received by the users table
     *
     * @var array<string>
     */
    public static array $receivedTokens = [];

    /**
     * @var \CakeDC\Auth\Authenticator\OneTimeTokenAuthenticator
     */
    protected OneTimeTokenAuthenticator $Authenticator;

    /**
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        static::$receivedTokens = [];
        $table = new class (['alias' => 'TokenUsers', 'table' => 'users']) extends Table {
            /**
             * @param string $token one time token
             * @return \Cake\ORM\Entity|null
             */
            public function loginWithToken(string $token): ?Entity
            {
                OneTimeTokenAuthenticatorTest::$receivedTokens[] = $token;

                return $token === 'valid-token' ? new Entity(['id' => 1, 'username' => 'user-1']) : null;
            }
        };
        $this->getTableLocator()->set('TokenUsers', $table);
        Configure::write('Users.table', 'TokenUsers');
        $this->Authenticator = new OneTimeTokenAuthenticator();
    }

    /**
     * @return array<string, array{0: array, 1: array, 2: string, 3: array<string>}>
     */
    public static function authenticateProvider(): array
    {
        return [
            'valid query token' => [['token' => 'valid-token'], [], Result::SUCCESS, ['valid-token']],
            'valid post token' => [[], ['token' => 'valid-token'], Result::SUCCESS, ['valid-token']],
            'query token wins' => [
                ['token' => 'invalid-token'],
                ['token' => 'valid-token'],
                Result::FAILURE_CREDENTIALS_MISSING,
                ['invalid-token'],
            ],
            'invalid token' => [['token' => 'invalid-token'], [], Result::FAILURE_CREDENTIALS_MISSING, ['invalid-token']],
            'per character inputs are joined' => [
                [],
                ['token' => ['v', 'a', 'l', 'i', 'd', '-', 't', 'o', 'k', 'e', 'n']],
                Result::SUCCESS,
                ['valid-token'],
            ],
            'nested array token' => [['token' => ['valid-', ['token']]], [], Result::FAILURE_CREDENTIALS_MISSING, []],
            'associative array token' => [
                [],
                ['token' => [
                    'a' => 'v', 'b' => 'a', 'c' => 'l', 'd' => 'i', 'e' => 'd', 'f' => '-',
                    'g' => 't', 'h' => 'o', 'i' => 'k', 'j' => 'e', 'k' => 'n',
                ]],
                Result::FAILURE_CREDENTIALS_MISSING,
                [],
            ],
            'non zero based list token' => [
                [],
                ['token' => [
                    1 => 'v', 2 => 'a', 3 => 'l', 4 => 'i', 5 => 'd', 6 => '-',
                    7 => 't', 8 => 'o', 9 => 'k', 10 => 'e', 11 => 'n',
                ]],
                Result::FAILURE_CREDENTIALS_MISSING,
                [],
            ],
            'no token' => [[], [], Result::FAILURE_CREDENTIALS_MISSING, []],
            'empty token' => [['token' => ''], ['token' => ''], Result::FAILURE_CREDENTIALS_MISSING, []],
        ];
    }

    /**
     * @param array $query query params
     * @param array $data post data
     * @param string $status expected result status
     * @param array<string> $lookups tokens passed to the users table
     * @return void
     */
    #[DataProvider('authenticateProvider')]
    public function testAuthenticate(array $query, array $data, string $status, array $lookups): void
    {
        $request = (new ServerRequest(['url' => '/login']))
            ->withQueryParams($query)
            ->withParsedBody($data);

        $result = $this->Authenticator->authenticate($request);

        $this->assertSame($status, $result->getStatus());
        $this->assertSame($lookups, static::$receivedTokens);
        if ($status === Result::SUCCESS) {
            $this->assertSame('user-1', $result->getData()['username']);
        } else {
            $this->assertNull($result->getData());
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function behaviorProvider(): array
    {
        return [
            'default behavior alias' => [[], 'OneTimeLoginLink'],
            'custom behavior alias' => [['behavior' => 'MagicLink'], 'MagicLink'],
            'behavior found under another alias' => [[], 'MagicLink'],
        ];
    }

    /**
     * The token is checked by the behavior, without calling behavior methods through the table
     *
     * @param array<string, mixed> $config authenticator config
     * @param string $alias behavior alias
     * @return void
     */
    #[DataProvider('behaviorProvider')]
    public function testAuthenticateWithBehavior(array $config, string $alias): void
    {
        $table = new Table(['alias' => 'BehaviorTokenUsers', 'table' => 'users']);
        $behavior = new class ($table) extends Behavior {
            /**
             * @param string $token one time token
             * @return \Cake\ORM\Entity|null
             */
            public function loginWithToken(string $token): ?Entity
            {
                OneTimeTokenAuthenticatorTest::$receivedTokens[] = $token;

                return $token === 'valid-token' ? new Entity(['id' => 2, 'username' => 'user-2']) : null;
            }
        };
        $table->addBehavior('Timestamp');
        $table->behaviors()->set($alias, $behavior);
        $this->getTableLocator()->set('BehaviorTokenUsers', $table);
        Configure::write('Users.table', 'BehaviorTokenUsers');
        $authenticator = new OneTimeTokenAuthenticator(null, $config);

        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, E_USER_DEPRECATED | E_DEPRECATED);
        try {
            $valid = $authenticator->authenticate(new ServerRequest(['url' => '/login?token=valid-token']));
            $invalid = $authenticator->authenticate(new ServerRequest(['url' => '/login?token=invalid-token']));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertSame(Result::SUCCESS, $valid->getStatus());
        $this->assertSame('user-2', $valid->getData()['username']);
        $this->assertSame(Result::FAILURE_CREDENTIALS_MISSING, $invalid->getStatus());
        $this->assertSame(['valid-token', 'invalid-token'], static::$receivedTokens);
    }

    /**
     * A users table that defines `loginWithToken()` wins over a behavior that also provides it
     *
     * @return void
     */
    public function testAuthenticateTableMethodWinsOverBehavior(): void
    {
        $table = $this->getTableLocator()->get('TokenUsers');
        $behavior = new class ($table) extends Behavior {
            /**
             * @var array<string>
             */
            public array $tokens = [];

            /**
             * @param string $token one time token
             * @return \Cake\ORM\Entity|null
             */
            public function loginWithToken(string $token): ?Entity
            {
                $this->tokens[] = $token;

                return new Entity(['id' => 2, 'username' => 'user-2']);
            }
        };
        $table->behaviors()->set('OneTimeLoginLink', $behavior);

        $valid = $this->Authenticator->authenticate(new ServerRequest(['url' => '/login?token=valid-token']));
        $invalid = $this->Authenticator->authenticate(new ServerRequest(['url' => '/login?token=invalid-token']));

        $this->assertSame(Result::SUCCESS, $valid->getStatus());
        $this->assertSame('user-1', $valid->getData()['username']);
        $this->assertSame(Result::FAILURE_CREDENTIALS_MISSING, $invalid->getStatus());
        $this->assertSame(['valid-token', 'invalid-token'], static::$receivedTokens);
        $this->assertSame([], $behavior->tokens);
    }

    /**
     * A behavior without `loginWithToken()` is a configuration error
     *
     * @return void
     */
    public function testAuthenticateWithBehaviorWithoutMethod(): void
    {
        $table = new Table(['alias' => 'NoTokenUsers', 'table' => 'users']);
        $table->behaviors()->set('OneTimeLoginLink', new class ($table) extends Behavior {
        });
        $this->getTableLocator()->set('NoTokenUsers', $table);
        Configure::write('Users.table', 'NoTokenUsers');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('has no `loginWithToken()` method');
        $this->Authenticator->authenticate(new ServerRequest(['url' => '/login?token=valid-token']));
    }

    /**
     * A users table with neither `loginWithToken()` nor a behavior that defines it is a configuration error
     *
     * @return void
     */
    public function testAuthenticateWithoutBehavior(): void
    {
        $table = new Table(['alias' => 'PlainUsers', 'table' => 'users']);
        $table->addBehavior('Timestamp');
        $this->getTableLocator()->set('PlainUsers', $table);
        Configure::write('Users.table', 'PlainUsers');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(
            'Table `PlainUsers` has no `loginWithToken()` method and no `OneTimeLoginLink` behavior.',
        );
        $this->Authenticator->authenticate(new ServerRequest(['url' => '/login?token=valid-token']));
    }
}
