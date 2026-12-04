<?php

namespace Omnibridge\Laravel\Console;

use Base\Console\Task\DemoReset;
use Base\Console\Task\DemoResetInput;
use Base\Demo\DemoAccountFactory;
use Base\Demo\DemoAccountRegistry;
use Base\Demo\DemoGuard;
use Base\Demo\DemoMode;
use Base\Exception\DemoRefusedException;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ConfigurationUrlParser;
use Omnibridge\Persistence\UnitOfWork;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * demo:reset on artisan: omnibase's DemoReset task - refused outside the `demo` environment, in debug, on the
 * production database (config omnibridge.demo.production_database) - run with artisan's commands (ArtisanCommands),
 * the same Report as Symfony's command. The guard (guard()) is handed Laravel's own connections (connections()): the
 * default one and those opened, each to be the demonstration's own - never production's, and named after `demo`. The
 * provider asks the same guard when the application boots. Its lock is symfony/lock's, in storage/framework, where it
 * is installed.
 */
final class DemoResetCommand extends TaskCommand
{
    protected $signature = 'demo:reset {--keep-files : Leave the uploaded files as they are (the database and the caches only)}';

    protected $description = 'Reloads the demonstration: fixtures, uploaded files, caches (demo environment only)';

    public function handle(): int
    {
        $app = $this->laravel;
        $mode = new DemoMode($app->environment());
        try {
            $guard = self::guard($app);
        } catch (DemoRefusedException $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }
        $task = new DemoReset(
            $mode,
            $guard,
            $app->bound(DemoAccountFactory::class) ? $app->make(DemoAccountFactory::class) : null,
            $app->bound(UnitOfWork::class) ? $app->make(UnitOfWork::class) : null,
            class_exists(LockFactory::class) ? new LockFactory(new FlockStore($app->storagePath('framework'))) : null,
            $app->make('log'),
            $app->bound(DemoAccountRegistry::class) ? $app->make(DemoAccountRegistry::class) : null,
        );

        return $task->run(new DemoResetInput(
            (bool) $this->option('keep-files'),
            (array) config('omnibridge.demo.reset.purge', []),
            (bool) config('omnibridge.demo.reset.orphans', true),
            (array) config('omnibridge.demo.reset.groups', []),
            // The application's own artisan commands run after the fixtures (omnibridge/demo 1.4), where some are named.
            ...(($commands = array_values(array_filter((array) config('omnibridge.demo.reset.commands', []), \is_string(...)))) ? [$commands] : []),
        ), new ArtisanCommands($app->make(Kernel::class), $this->output), $this->sink())->status();
    }

    /**
     * The guard of this application - its environment, its debug switch, production's database as the configuration
     * names it, and Laravel's connections: what demo:reset runs behind, and what BaseServiceProvider::boot() asks before
     * the `demo` environment answers a page or a command.
     *
     * @internal
     *
     * @throws DemoRefusedException in `demo`, with a guard that takes no connections but Doctrine's registry's
     *                              (omnibridge/demo before 1.3, a 7.0-7.3 core): it would compare nothing here
     */
    public static function guard(Application $app): DemoGuard
    {
        $environment = $app->environment();
        $mode = new DemoMode(\is_string($environment) ? $environment : 'production');
        if ($mode->isActive() && !self::guardReadsConnections()) {
            throw new DemoRefusedException('The demo environment needs omnibridge/demo ^1.3 on Laravel: an older guard cannot tell which database the application is on.');
        }
        $config = $app->make(Config::class);
        $production = $config->get('omnibridge.demo.production_database');

        // The other servers the demonstration writes to, by name (omnibridge.demo.servers, omnibridge/demo 1.5): each
        // address named after it too. A guard that does not read them, where some are listed, compares nothing.
        $servers = (array) $config->get('omnibridge.demo.servers', []);
        $readsServers = 5 <= \count((new \ReflectionMethod(DemoGuard::class, '__construct'))->getParameters());
        if ($mode->isActive() && [] !== $servers && !$readsServers) {
            throw new DemoRefusedException('omnibridge.demo.servers needs omnibridge/demo ^1.5: an older guard does not read the servers listed.');
        }

        return new DemoGuard($mode, (bool) $config->get('app.debug'), \is_string($production) ? $production : null, ...(self::guardReadsConnections() ? [self::connections($app), ...($readsServers ? [$servers] : [])] : []));
    }

    /** Whether DemoGuard takes a host's own connections (omnibridge/demo 1.3), not Doctrine's registry alone. */
    public static function guardReadsConnections(): bool
    {
        $parameter = (new \ReflectionMethod(DemoGuard::class, '__construct'))->getParameters()[3] ?? null;

        // "iterable" reads back as Traversable|array.
        return null !== $parameter && 1 === preg_match('/\\b(array|iterable)\\b/', (string) $parameter->getType());
    }

    /**
     * The connections the reset may write to - Laravel's default one and every connection already opened -, their
     * parameters as DemoGuard reads them (DBAL's names): driver, host, port, dbname, path for SQLite, and the other
     * servers of a read/write connection as replicas. A `url` is read as Laravel reads it.
     *
     * @internal
     *
     * @return array<string, array<string, mixed>>
     */
    public static function connections(Application $app): array
    {
        $config = $app->make(Config::class);
        $default = $config->get('database.default');
        $names = \is_string($default) ? [$default] : [];
        if ($app->resolved('db')) {
            $names = [...$names, ...array_map(strval(...), array_keys($app->make(DatabaseManager::class)->getConnections()))];
        }

        $text = static fn (mixed $value): ?string => \is_scalar($value) && '' !== (string) $value ? (string) $value : null;
        $connections = [];
        foreach (array_unique($names) as $name) {
            $connection = $config->get('database.connections.'.$name);
            if (!\is_array($connection)) {
                continue;
            }
            /** @var array<string, mixed> $settings */
            $settings = $connection;
            $connection = (new ConfigurationUrlParser())->parseConfiguration($settings);
            $driver = $text($connection['driver'] ?? null) ?? '';
            if ('sqlite' === $driver) {
                $path = $text($connection['database'] ?? null) ?? '';
                $connections[$name] = ['driver' => 'pdo_sqlite'] + (':memory:' === $path || '' === $path || str_contains($path, 'mode=memory') ? ['memory' => true] : ['path' => $path]);
                continue;
            }

            // One server, or several: a host may be a list, and `read` and `write` each name theirs.
            $servers = [];
            foreach ([$connection, [...$connection, ...(array) ($connection['write'] ?? [])], [...$connection, ...(array) ($connection['read'] ?? [])]] as $server) {
                foreach ((array) ($server['host'] ?? 'localhost') as $host) {
                    $params = ['driver' => $driver, 'host' => $text($host), 'port' => $text($server['port'] ?? null), 'dbname' => $text($server['database'] ?? null)];
                    $servers[implode('/', array_map(strval(...), $params))] = $params;
                }
            }
            $servers = array_values($servers);
            $connections[$name] = $servers[0] + ['replica' => \array_slice($servers, 1)];
        }

        return $connections;
    }
}
