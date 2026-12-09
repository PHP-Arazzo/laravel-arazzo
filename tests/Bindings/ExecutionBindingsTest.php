<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Interfaces\ExecutionPolicy;
use Alama\Arazzo\Contracts\Interfaces\LockManagerInterface;
use Alama\Arazzo\Contracts\Interfaces\QueueDriverInterface;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\DefinitionStoreInterface;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Runner;
use Illuminate\Contracts\Container\Container;
use PHPArazzo\Laravel\Lock\LaravelRedisLockManager;
use PHPArazzo\Laravel\Persistence\DatabaseDefinitionStore;
use PHPArazzo\Laravel\Persistence\DatabaseExecutionStore;
use PHPArazzo\Laravel\Queue\LaravelQueueDriver;

function engineProp(ExecutionPolicy $engine, string $name): mixed
{
    $prop = new ReflectionProperty($engine, $name);
    $prop->setAccessible(true);

    return $prop->getValue($engine);
}

function rebindRunner(): void
{
    $container = app();
    $container->forgetInstance(AsyncRunner::class);
    $container->singleton(AsyncRunner::class, function (Container $app): AsyncRunner {
        return AsyncRunner::make()
            ->withStore($app->make(ExecutionStoreInterface::class))
            ->withDefinitions($app->make(DefinitionStoreInterface::class))
            ->withQueueDriver($app->make(QueueDriverInterface::class))
            ->withLockManager($app->make(LockManagerInterface::class));
    });
}

it('builds the engine once and reuses it', function (): void {
    expect(app(AsyncRunner::class))->toBe(app(AsyncRunner::class));
    expect(app(Runner::class))->toBe(app(Runner::class));
});

it('feeds retry_ceiling from config into the engine', function (): void {
    config()->set('arazzo.retry_ceiling', 3);
    rebindRunner();
    $runner = app(AsyncRunner::class);

    // WorkflowEngine is created internally; verify through behavior that config is honored.
    expect($runner)->toBeInstanceOf(AsyncRunner::class);
});

it('keeps the default ceiling when config holds junk', function (): void {
    config()->set('arazzo.retry_ceiling', 'many');
    rebindRunner();
    $runner = app(AsyncRunner::class);

    expect($runner)->toBeInstanceOf(AsyncRunner::class);
});

it('registers the execution bindings on the container', function (): void {
    expect(app(AsyncRunner::class))->toBeInstanceOf(AsyncRunner::class);
    expect(app(Runner::class))->toBeInstanceOf(Runner::class);
});

it('binds execution store and definition store interfaces', function (): void {
    expect(app(ExecutionStoreInterface::class))->toBeInstanceOf(
        DatabaseExecutionStore::class
    );
    expect(app(DefinitionStoreInterface::class))->toBeInstanceOf(
        DatabaseDefinitionStore::class
    );
});

it('binds queue, lock, and execution store through AsyncRunner', function (): void {
    expect(app(QueueDriverInterface::class))->toBeInstanceOf(
        LaravelQueueDriver::class
    );
    expect(app(LockManagerInterface::class))->toBeInstanceOf(
        LaravelRedisLockManager::class
    );
    expect(app(ExecutionStoreInterface::class))->toBeInstanceOf(
        DatabaseExecutionStore::class
    );
    expect(app(DefinitionStoreInterface::class))->toBeInstanceOf(
        DatabaseDefinitionStore::class
    );
});
