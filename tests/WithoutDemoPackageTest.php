<?php

namespace Omnibridge\Laravel\Tests;

use Base\Auth\Controllers\DemoLogin;
use Base\Http\DemoPages;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Omnibridge\Laravel\Mail\DemoMail;
use Twig\Environment;

/**
 * The `demo` environment without omnibridge/demo (omnibase 7.4): the package is the switch, as a debug bundle is - the
 * application boots and answers as in any other environment, with nothing of a demonstration: no one-click route, no
 * middleware nor header, its e-mails sent, no demo:reset, no Twig function, no @Base/demo template.
 */
final class WithoutDemoPackageTest extends TestCase
{
    protected function setUp(): void
    {
        if (class_exists('Base\\Demo\\DemoMode')) {
            self::markTestSkipped('omnibridge/demo is installed (or a 7.x core): its own tests say what it does.');
        }
        parent::setUp();
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['env'] = 'demo';
        $config = $app->make(Config::class);
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        $config->set('mail.default', 'array');
        $config->set('mail.mailers.array', ['transport' => 'array']);
    }

    /** @param Router $router */
    protected function defineRoutes($router): void
    {
        $router->middleware('web')->group(static function () use ($router): void {
            $router->get('/', static fn () => 'home')->name('home');
            $router->get('/admin/orders', static fn () => 'orders')->name('admin_orders');
        });
    }

    private function container(): Application
    {
        return $this->app ?? throw new \LogicException('No application.');
    }

    public function testTheDemoEnvironmentHasNothingOfADemonstration(): void
    {
        self::assertSame('demo', $this->container()->environment());
        self::assertFalse(\Base\BaseServiceProvider::demo($this->container()));

        // No one-click sign-in, no middleware, no header; the back office answers as anywhere else.
        self::assertFalse($this->container()->make(Router::class)->has(DemoLogin::ROUTE));
        $kernel = $this->container()->make(Kernel::class);
        \assert($kernel instanceof HttpKernel);
        self::assertNotContains(DemoPages::class, $kernel->getMiddlewareGroups()['web'] ?? []);
        $this->get('/')->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $this->get('/admin/orders')->assertOk();

        // Its e-mails leave.
        self::assertFalse($this->container()->bound(DemoMail::class));
        Mail::raw('Hello', static fn (Message $message) => $message->to('someone@example.org')->subject('Hi'));
        $mailer = $this->container()->make('mailer');
        \assert($mailer instanceof Mailer);
        $transport = $mailer->getSymfonyTransport();
        \assert($transport instanceof ArrayTransport);
        self::assertCount(1, $transport->messages());

        // No demo:reset, no Twig function nor template of the demonstration.
        self::assertArrayNotHasKey('demo:reset', Artisan::all());
        if ($this->container()->bound(Environment::class)) {
            $twig = $this->container()->make(Environment::class);
            self::assertNull($twig->getFunction('demo_mode'));
            self::assertFalse($twig->getLoader()->exists('@Base/demo/_notice.html.twig'));
        }
    }
}
