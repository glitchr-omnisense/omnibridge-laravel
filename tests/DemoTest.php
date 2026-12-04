<?php

namespace Omnibridge\Laravel\Tests;

use Base\Auth\Controllers\DemoLogin;
use Base\Auth\DemoPasswords;
use Base\Auth\OmniauthGuard;
use Base\Demo\DemoAccount;
use Base\Demo\DemoAccountFactory;
use Base\Demo\DemoAccountProviderInterface;
use Base\Demo\DemoAccountRegistry;
use Base\Http\DemoPages;
use Base\Notifier\Abstract\BaseNotifierInterface;
use Base\Service\TranslatorInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Mail;
use Omniauth\Contract\Accounts;
use Omniauth\Contract\Passwords;
use Omnibridge\Laravel\Mail\DemoMail;
use Omnibridge\Laravel\Tests\Fixtures\Auth\User;
use Omnibridge\Laravel\Tests\Fixtures\Auth\Users;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * omnibase's demonstration hosted here (the `demo` environment), each of its rules the core's and only hooked by the
 * bridge: the back office's accounts sign in with Base\Demo\DemoSecrets' password (omniauth's Passwords wrapped in
 * Base\Auth\DemoPasswords), every page carries DemoSafeguards' headers and the back office answers 403 to the others
 * (Http\DemoPages), no e-mail leaves (Mail\DemoMail), the one-click sign-in is DemoSignIn's decision
 * (Controllers\DemoLogin), the Twig functions see the declared accounts. Outside `demo`, none of it.
 */
final class DemoTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists('Base\\Demo\\DemoSafeguards') || !class_exists('Base\\Demo\\DemoSecrets')) {
            self::markTestSkipped('omnibridge/demo (Base\\Demo\\DemoSafeguards, DemoSecrets) is not installed.');
        }
        parent::setUp();
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['env'] = 'testOutsideTheDemonstrationNothingIsHooked' === $this->name() ? 'testing' : 'demo';
        $config = $app->make(Config::class);
        // What the demonstration starts on (Base\Demo\DemoGuard, asked when the provider boots): no debug, production's
        // database named, and a database of its own - here none on disk.
        $config->set('app.debug', false);
        $config->set('omnibridge.demo.production_database', 'mysql://database:3306/site');
        $config->set('database.connections.testing.database', ':memory:');
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        $config->set('mail.default', 'array');
        $config->set('mail.mailers.array', ['transport' => 'array']);
        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.web', ['driver' => 'omniauth', 'provider' => 'omniauth']);
        $config->set('auth.providers.omniauth', ['driver' => 'omniauth']);
        $config->set('omnibridge.auth', true);
        $config->set('omniauth', [
            'secret' => 'omnibridge-demo-test-secret-0123456789abcdef',
            'stores' => ['accounts' => Users::class, 'passwords' => Users::class, 'trusted_version' => Users::class],
            'password' => ['path' => '/login'],
            'role_hierarchy' => ['ROLE_ADMIN' => ['ROLE_USER']],
        ]);
        $config->set('base.site.index', 'home');
        $app->singleton(Users::class);
        // The declared accounts: a visitor's, and the back office's (never offered).
        $app->singleton(DemoAccountRegistry::class, static fn (): DemoAccountRegistry => new DemoAccountRegistry([new class implements DemoAccountProviderInterface {
            public function getDemoAccounts(): iterable
            {
                yield new DemoAccount('ada@example.org', 'Ada');
                yield new DemoAccount('boss@example.org', 'Boss', roles: ['ROLE_ADMIN']);
            }
        }]));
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

    /** @param list<string> $roles */
    private function account(string $email, array $roles = ['ROLE_USER']): User
    {
        return $this->container()->make(Users::class)->add(new User(bin2hex(random_bytes(4)), $email, password_hash('stored-password', \PASSWORD_BCRYPT, ['cost' => 4]), roles: $roles));
    }

    private function guard(): OmniauthGuard
    {
        $guard = $this->container()->make(AuthFactory::class)->guard();
        \assert($guard instanceof OmniauthGuard);

        return $guard;
    }

    private function signIn(User $user): void
    {
        $this->guard()->loginUsingId($user->handle);
    }

    /** @return array<mixed> the web group's middlewares */
    private function web(): array
    {
        $kernel = $this->container()->make(Kernel::class);
        \assert($kernel instanceof HttpKernel);

        return $kernel->getMiddlewareGroups()['web'] ?? [];
    }

    /** @return list<mixed> what the default mailer's transport sent */
    private function sent(): array
    {
        $mailer = $this->container()->make('mailer');
        \assert($mailer instanceof Mailer);
        $transport = $mailer->getSymfonyTransport();
        \assert($transport instanceof ArrayTransport);

        return array_values($transport->messages()->all());
    }

    private function hasRoute(string $name): bool
    {
        return $this->container()->make(Router::class)->has($name);
    }

    public function testThePasswordsAreTheDemonstrationsAndTheStoreAnswersTheRest(): void
    {
        $passwords = $this->container()->make(Passwords::class);
        self::assertInstanceOf(DemoPasswords::class, $passwords);
        self::assertInstanceOf(Users::class, $this->container()->make(Accounts::class), 'the store\'s other contracts are not wrapped');

        $visitor = $this->account('ada@example.org');
        $boss = $this->account('boss@example.org', ['ROLE_ADMIN']);
        self::assertSame($visitor->password, $passwords->hash($visitor), 'a visitor\'s own password');
        self::assertNull($passwords->hash($boss), 'no secret set: the back office cannot sign in, the stored password never read');
    }

    public function testEveryPageIsNotIndexedAndTheBackOfficeIsItsOwnAccountsAlone(): void
    {
        self::assertContains(DemoPages::class, $this->web());

        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // Not signed in: the sign-in's to ask, not the demonstration's.
        $this->get('/admin/orders')->assertOk();

        $this->signIn($this->account('ada@example.org'));
        $this->get('/admin/orders')->assertForbidden()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/')->assertOk();
    }

    public function testTheBackOfficesAccountOpensIt(): void
    {
        $this->signIn($this->account('boss@example.org', ['ROLE_ADMIN']));
        $this->get('/admin/orders')->assertOk()->assertSee('orders');
    }

    public function testNoEmailLeaves(): void
    {
        Mail::raw('Hello', static fn (Message $message) => $message->to('someone@example.org')->subject('Hi'));
        $this->container()->make(MailerInterface::class)->send((new Email())->from('site@example.org')->to('someone@example.org')->subject('Hi')->text('Hello'));

        self::assertCount(0, $this->sent(), 'neither Laravel\'s mailer nor the bridge\'s own sent anything');
        self::assertTrue($this->container()->bound(DemoMail::class));
    }

    public function testOneClickSignsADeclaredAccountIn(): void
    {
        $ada = $this->account('ada@example.org');
        $this->get('/');
        $token = (string) $this->container()->make(Session::class)->token();

        $this->post(DemoLogin::PATH, ['_token' => $token, 'account' => 'ada@example.org'])->assertRedirect('/');
        self::assertSame($ada, $this->guard()->account());
        self::assertTrue($this->hasRoute(DemoLogin::ROUTE));
    }

    public function testOneClickRefusesTheBackOfficeAndAMissingToken(): void
    {
        // The refusal is said through omnibase's Notifier and translator (DemoSignIn), as on any site that runs omnibase's services.
        $this->container()->instance(BaseNotifierInterface::class, self::createStub(BaseNotifierInterface::class));
        $this->container()->instance(TranslatorInterface::class, self::createStub(TranslatorInterface::class));
        $this->account('boss@example.org', ['ROLE_ADMIN']);
        $this->get('/');
        $token = (string) $this->container()->make(Session::class)->token();

        $this->post(DemoLogin::PATH, ['_token' => $token, 'account' => 'boss@example.org'])->assertRedirect('/login');
        $this->post(DemoLogin::PATH, ['account' => 'ada@example.org'])->assertRedirect('/login');
        self::assertNull($this->guard()->user());
    }

    public function testTheTemplatesSeeTheDeclaredAccountsTheDatabaseHas(): void
    {
        // The core's factory finds a declared account's row; here, in the omniauth store.
        $users = $this->container()->make(Users::class);
        $this->container()->instance(DemoAccountFactory::class, new class($users) extends DemoAccountFactory {
            public function __construct(private readonly Users $users)
            {
            }

            public function find(string $identifier, ?object $manager = null): ?object
            {
                return $this->users->byIdentifier($identifier);
            }
        });
        $this->container()->make(Config::class)->set('base.demo.identifier_passwords', '1');
        $this->account('ada@example.org');
        $this->account('boss@example.org', ['ROLE_ADMIN']);

        $twig = $this->container()->make(\Twig\Environment::class);
        self::assertSame('1:ada@example.org:1', $twig->createTemplate('{{ demo_mode() ? 1 : 0 }}:{% for a in demo_accounts() %}{{ a.identifier }}{% endfor %}:{{ demo_identifier_passwords() ? 1 : 0 }}')->render());
    }

    public function testOutsideTheDemonstrationNothingIsHooked(): void
    {
        self::assertInstanceOf(Users::class, $this->container()->make(Passwords::class));
        self::assertFalse($this->hasRoute(DemoLogin::ROUTE));
        $this->post(DemoLogin::PATH, ['account' => 'ada@example.org'])->assertNotFound();
        self::assertNotContains(DemoPages::class, $this->web());
        self::assertFalse($this->container()->bound(DemoMail::class));
        $this->get('/')->assertOk()->assertHeaderMissing('X-Robots-Tag');

        Mail::raw('Hello', static fn (Message $message) => $message->to('someone@example.org')->subject('Hi'));
        self::assertCount(1, $this->sent());
    }
}
