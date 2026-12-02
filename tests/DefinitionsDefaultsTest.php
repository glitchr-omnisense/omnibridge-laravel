<?php

namespace Omnibridge\Laravel\Tests;

use Illuminate\Container\Container;
use Omnibridge\Laravel\Container\Definitions;
use PHPUnit\Framework\TestCase;

/**
 * The fallbacks that name no candidate bound before the declaration (Definitions::defaults()): a service of the list
 * taking one is bound and built - omnisense/omnibase's services on its Base\Database\Nullable\UnitOfWork where no
 * persistence is installed; a binding already there is kept, and a fallback with candidates waits for discover().
 */
final class DefinitionsDefaultsTest extends TestCase
{
    public function testTheDefaultsAreBoundBeforeTheDeclaration(): void
    {
        $container = new Container();
        $container->singleton(DefaultsKept::class, static fn (): DefaultsKept => new DefaultsKept('the application\'s'));
        Definitions::defaults($container, ['fallbacks' => [
            DefaultsUnitOfWork::class => ['default' => DefaultsNullableUnitOfWork::class],
            DefaultsKept::class => ['default' => DefaultsKept::class],
            DefaultsLinks::class => ['candidates' => ['links.admin'], 'default' => DefaultsNullLinks::class],
        ]]);
        Definitions::bind($container, [['class' => DefaultsService::class]], static fn (string $name): mixed => null);

        self::assertInstanceOf(DefaultsNullableUnitOfWork::class, $container->make(DefaultsService::class)->unitOfWork);
        self::assertSame('the application\'s', $container->make(DefaultsKept::class)->who);
        self::assertFalse($container->bound(DefaultsLinks::class), 'a fallback with candidates is discover()\'s');
    }
}

interface DefaultsUnitOfWork
{
}

final class DefaultsNullableUnitOfWork implements DefaultsUnitOfWork
{
}

final class DefaultsKept
{
    public function __construct(public readonly string $who = 'the default')
    {
    }
}

interface DefaultsLinks
{
}

final class DefaultsNullLinks implements DefaultsLinks
{
}

final class DefaultsService
{
    public function __construct(public readonly DefaultsUnitOfWork $unitOfWork)
    {
    }
}
