<?php

namespace Base\Auth\Controllers;

use Base\Auth\Account\Outcome;
use Base\Auth\OmniauthGuard;
use Base\Demo\DemoSignIn;
use Base\Service\ParameterBagInterface;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Omniauth\Contract\Accounts;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Signing in as a demonstration account in one click (omnibridge/symfony's DemoController): the buttons of the sign-in
 * page's "Demonstration accounts" panel (@Base/demo/_accounts.html.twig) post here. Which account, if any, is omnibase's
 * Base\Demo\DemoSignIn's decision - the `demo` environment, the token (`demo_login`, through the Tokens contract), a
 * declared account that opens no back office -, the accounts loaded by omniauth's Accounts store; this controller only
 * answers it: the account signed in through the omniauth guard and sent to the site's index (base.site.index), a refusal
 * back to the route it names, anything else 404. The route exists in the `demo` environment only (Auth\Routes::demo()).
 */
final class DemoLogin
{
    public const PATH = '/login/demo';
    public const ROUTE = 'security_loginDemo';

    public function __construct(
        private readonly Container $app,
        private readonly DemoSignIn $demo,
        private readonly Accounts $accounts,
        private readonly Auth $auth,
        private readonly Redirector $redirector,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $token = $request->request->get('_token');
        $account = $request->request->get('account');
        $outcome = $this->demo->decide(\is_string($token) ? $token : null, \is_string($account) ? $account : null, fn (string $identifier): ?object => $this->accounts->byIdentifier($identifier));

        return match ($outcome->kind) {
            Outcome::SIGNED_IN => $this->signIn($outcome->signIn ?? throw new \LogicException('A signed-in outcome has its account.')),
            Outcome::ROUTE => $this->redirector->route((string) $outcome->route, $outcome->parameters),
            default => throw new NotFoundHttpException(),
        };
    }

    private function signIn(object $account): Response
    {
        $guard = $this->auth->guard();
        if (!$guard instanceof OmniauthGuard) {
            throw new \LogicException(\sprintf('The default guard is no %s: config/auth.php, driver "omniauth".', OmniauthGuard::class));
        }
        $guard->loginUsingId($this->accounts->handle($account));

        $parameters = $this->app->bound(ParameterBagInterface::class) ? $this->app->make(ParameterBagInterface::class) : null;
        $index = $parameters?->get('base.site.index') ?? $this->app->make(\Illuminate\Contracts\Config\Repository::class)->get('base.site.index');
        $router = $this->app->make(Router::class);

        return \is_string($index) && '' !== $index && $router->has($index) ? $this->redirector->route($index) : $this->redirector->to('/');
    }
}
