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

namespace CakeDC\Auth\Authenticator;

use Authentication\Authenticator\AbstractAuthenticator;
use Authentication\Authenticator\AuthenticatorInterface;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Psr\Http\Message\ServerRequestInterface;
use UnexpectedValueException;

/**
 * Logs in a user with a one time token.
 *
 * Options:
 * - `behavior`: alias of the users table behavior that provides `loginWithToken()`, default
 *   `OneTimeLoginLink`. Used only when the users table does not define `loginWithToken()` itself.
 */
class OneTimeTokenAuthenticator extends AbstractAuthenticator implements AuthenticatorInterface
{
    /**
     * Default behavior alias that provides `loginWithToken()`
     *
     * @var string
     */
    public const DEFAULT_BEHAVIOR = 'OneTimeLoginLink';

    /**
     * @inheritDoc
     */
    public function authenticate(ServerRequestInterface $request): ResultInterface
    {
        /** @var \Cake\Http\ServerRequest $request */
        $token = $request->getQuery('token') ?: $request->getData('token');
        // The CakeDC/Users token form posts one input per character, `token[0]`, `token[1]`...
        if (is_array($token)) {
            $isStringList = array_is_list($token) && array_filter($token, 'is_string') === $token;
            $token = $isStringList ? implode('', $token) : null;
        }

        if (!is_string($token) || $token === '') {
            return new Result(null, Result::FAILURE_CREDENTIALS_MISSING);
        }

        $user = $this->loginWithToken($token);
        if (!$user) {
            return new Result(null, Result::FAILURE_CREDENTIALS_MISSING);
        }

        return new Result($user, Result::SUCCESS);
    }

    /**
     * Find the user for a one time token.
     *
     * Calls `loginWithToken()` on the users table when the table defines it, otherwise on the
     * configured behavior. When no behavior is loaded under that alias, the first loaded behavior
     * that defines `loginWithToken()` is used. Calling a behavior method through the table is
     * deprecated since CakePHP 5.3.
     *
     * @param string $token one time token
     * @return mixed the user, or a falsy value when the token is invalid
     */
    protected function loginWithToken(string $token): mixed
    {
        $usersTable = TableRegistry::getTableLocator()->get(Configure::read('Users.table'));
        if (method_exists($usersTable, 'loginWithToken')) {
            return $usersTable->loginWithToken($token);
        }

        $behaviors = $usersTable->behaviors();
        $alias = $this->getConfig('behavior', static::DEFAULT_BEHAVIOR);
        if (!$behaviors->has($alias)) {
            foreach ($behaviors->loaded() as $name) {
                if (method_exists($behaviors->get($name), 'loginWithToken')) {
                    $alias = $name;
                    break;
                }
            }
        }
        if (!$behaviors->has($alias)) {
            throw new UnexpectedValueException(sprintf(
                'Table `%s` has no `loginWithToken()` method and no `%s` behavior. '
                . 'Load the behavior, or set the `behavior` option of OneTimeTokenAuthenticator.',
                $usersTable->getAlias(),
                $alias,
            ));
        }

        $behavior = $behaviors->get($alias);
        if (!method_exists($behavior, 'loginWithToken')) {
            throw new UnexpectedValueException(sprintf(
                'Behavior `%s` of table `%s` has no `loginWithToken()` method.',
                $behavior::class,
                $usersTable->getAlias(),
            ));
        }

        return $behavior->loginWithToken($token);
    }
}
