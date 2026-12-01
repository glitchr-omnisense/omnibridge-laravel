<?php

namespace Base\Http;

use Base\Demo\DemoSafeguards;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Omnibridge\Contract\Access;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Two of a demonstration's safeguards on every page of the web group (appended in the `demo` environment only,
 * BaseServiceProvider), hooked where Laravel answers a page as omnibridge/symfony's DemoSubscriber and
 * DemoBackOfficeSubscriber hook Symfony's; the rules are omnibase's Base\Demo\DemoSafeguards:
 *
 *  - its headers() on every answer (no page indexed), a refusal's too;
 *  - a page of the back office (/admin and what is under it, or a route RequestPage::isAdmin() names; never the
 *    rescue's security_rescue) answers 403 to whoever refusesBackOffice() refuses - the account signed in, through
 *    the Access contract.
 */
final class DemoPages
{
    public function __construct(private readonly Container $app)
    {
    }

    public function handle(Request $request, \Closure $next): Response
    {
        $safeguards = $this->app->make(DemoSafeguards::class);
        if ($this->backOffice($request) && $safeguards->refusesBackOffice($this->app->make(Access::class)->getUser())) {
            // Answered here, as the exception handler renders it, for the headers below to be on it too.
            $response = $this->app->make(ExceptionHandler::class)->render($request, new AccessDeniedHttpException('The back office is not part of the demonstration.'));
        } else {
            $response = $next($request);
        }
        \assert($response instanceof Response);
        foreach ($safeguards->headers() as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private function backOffice(Request $request): bool
    {
        $path = $request->getPathInfo();
        $page = new RequestPage($request);

        return '/admin' === $path || str_starts_with($path, '/admin/') || ('security_rescue' !== $page->name() && $page->isAdmin());
    }
}
