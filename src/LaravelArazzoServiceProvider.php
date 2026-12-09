<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel;

use Alama\Arazzo\Cli\Generator\ArazzoGenerator;
use Alama\Arazzo\Cli\Generator\Clients\OpenAiClient;
use Alama\Arazzo\Contracts\Interfaces\AiClientInterface;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\LockManagerInterface;
use Alama\Arazzo\Contracts\Interfaces\LockStrategyInterface;
use Alama\Arazzo\Contracts\Interfaces\QueueDriverInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Contracts\Support\Events\Dispatcher\SimpleEventDispatcher;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationResolver;
use Alama\Arazzo\Runner\AsyncRunner;
use Alama\Arazzo\Runner\DefinitionStoreInterface;
use Alama\Arazzo\Runner\ExecutionStoreInterface;
use Alama\Arazzo\Runner\Runner;
use Alama\Arazzo\Sources\Sources;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Route;
use PHPArazzo\Laravel\Http\Controllers\ArazzoApiController;
use PHPArazzo\Laravel\Http\Controllers\WebhookResumeController;
use PHPArazzo\Laravel\Lock\LaravelRedisLockManager;
use PHPArazzo\Laravel\Persistence\DatabaseDefinitionStore;
use PHPArazzo\Laravel\Persistence\DatabaseExecutionStore;
use PHPArazzo\Laravel\Queue\LaravelQueueDriver;
use PHPArazzo\Laravel\Support\Config;
use PHPArazzo\Laravel\Support\ConfigValue;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelArazzoServiceProvider extends PackageServiceProvider
{
    public function register(): void
    {
        parent::register();
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-arazzo')
            ->hasConfigFile('arazzo')
            ->hasMigrations([
                'create_arazzo_definitions_table',
                'create_arazzo_executions_table',
                'create_arazzo_events_table',
                'update_arazzo_executions_table_add_status',
                'create_arazzo_pending_correlations_table',
            ])
            ->runsMigrations();
    }

    public function packageRegistered(): void
    {
        // Persistence bindings
        $this->app->singleton(Config::class);

        $this->app->singleton(ConnectionInterface::class, function (Container $app) {
            $dbManager = $app->make('db');

            return $dbManager->connection();
        });

        $this->app->singleton(ExecutionStoreInterface::class, DatabaseExecutionStore::class);
        $this->app->singleton(DefinitionStoreInterface::class, DatabaseDefinitionStore::class);
        $this->app->singleton(LockManagerInterface::class, LaravelRedisLockManager::class);
        $this->app->singleton(LockStrategyInterface::class, LockManagerInterface::class);
        $this->app->singleton(QueueDriverInterface::class, LaravelQueueDriver::class);

        // Event bindings
        $this->app->singleton(SimpleEventDispatcher::class, static fn (): SimpleEventDispatcher => new SimpleEventDispatcher);
        $this->app->bindIf(EventDispatcherInterface::class, fn (Container $app) => $app->make(SimpleEventDispatcher::class));

        // HTTP bindings
        $this->app->bindIf(ClientInterface::class, Client::class);
        $this->app->bindIf(RequestFactoryInterface::class, HttpFactory::class);
        $this->app->bindIf(StreamFactoryInterface::class, HttpFactory::class);

        // Generator bindings
        $this->app->singleton(AiClientInterface::class, function (Container $app) {
            return new OpenAiClient(
                httpClient: $app->make(ClientInterface::class),
                requestFactory: $app->make(RequestFactoryInterface::class),
                streamFactory: $app->make(StreamFactoryInterface::class),
                apiKey: ConfigValue::string(config('arazzo.openai.api_key', ''), ''),
                endpoint: ConfigValue::string(config('arazzo.openai.endpoint', 'https://api.openai.com/v1/chat/completions'), 'https://api.openai.com/v1/chat/completions'),
                model: ConfigValue::string(config('arazzo.openai.model', 'gpt-4o'), 'gpt-4o'),
            );
        });

        $this->app->singleton(ArazzoGenerator::class, function (Container $app) {
            return new ArazzoGenerator($app->make(AiClientInterface::class));
        });

        // Execution bindings
        $this->app->singleton(AsyncRunner::class, function (Container $app): AsyncRunner {
            return AsyncRunner::make()
                ->withStore($app->make(ExecutionStoreInterface::class))
                ->withDefinitions($app->make(DefinitionStoreInterface::class))
                ->withQueueDriver($app->make(QueueDriverInterface::class))
                ->withLockManager($app->make(LockManagerInterface::class));
        });

        $this->app->singleton(Runner::class, static fn (Container $app): Runner => Runner::make());

        // Facade bindings
        $this->app->singleton(Sources::class, fn (Container $app): Sources => Sources::make());
        $this->app->singleton(SourceResolverInterface::class, fn (Container $app) => $app->make(Sources::class));
        $this->app->singleton(DocumentInterface::class, fn (Container $app): DocumentInterface => new Document);
        $this->app->singleton(OpenApiOperationResolver::class, fn (Container $app): OpenApiOperationResolver => OpenApiOperationResolver::make($app->make(SourceResolverInterface::class)));
    }

    public function packageBooted(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'arazzo');

        Route::get('/arazzo-builder', function () {
            /** @var view-string $view */
            $view = 'arazzo::arazzo';

            return view($view);
        })->middleware('web');

        Route::prefix(ConfigValue::string(config('arazzo.webhook_prefix'), 'api/arazzo'))
            ->middleware('api')
            ->group(function () {
                Route::get('/endpoints', [ArazzoApiController::class, 'endpoints']);
                Route::post('/generate', [ArazzoApiController::class, 'generate']);
                Route::post('/webhooks/{correlationId}', [WebhookResumeController::class, 'resume']);
            });
    }
}
