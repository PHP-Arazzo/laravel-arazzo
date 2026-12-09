<?php

declare(strict_types=1);

use Alama\Arazzo\Cli\Generator\ArazzoGenerator;
use Alama\Arazzo\Cli\Generator\Clients\OpenAiClient;
use Alama\Arazzo\Contracts\Interfaces\AiClientInterface;
use Illuminate\Contracts\Container\Container;
use PHPArazzo\Laravel\Support\ConfigValue;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

function generatorClientProp(object $client, string $name): mixed
{
    $prop = new ReflectionProperty($client, $name);
    $prop->setAccessible(true);

    return $prop->getValue($client);
}

function rebindAiClient(): void
{
    $container = app();
    $container->forgetInstance(AiClientInterface::class);
    $container->singleton(AiClientInterface::class, function (Container $app) {
        return new OpenAiClient(
            httpClient: $app->make(ClientInterface::class),
            requestFactory: $app->make(RequestFactoryInterface::class),
            streamFactory: $app->make(StreamFactoryInterface::class),
            apiKey: ConfigValue::string(config('arazzo.openai.api_key', ''), ''),
            endpoint: ConfigValue::string(config('arazzo.openai.endpoint', 'https://api.openai.com/v1/chat/completions'), 'https://api.openai.com/v1/chat/completions'),
            model: ConfigValue::string(config('arazzo.openai.model', 'gpt-4o'), 'gpt-4o'),
        );
    });
}

it('binds AiClientInterface to an OpenAiClient', function (): void {
    expect(app(AiClientInterface::class))->toBeInstanceOf(OpenAiClient::class);
});

it('feeds the openai api_key config into the client', function (): void {
    config()->set('arazzo.openai.api_key', 'sk-test-123');
    rebindAiClient();

    expect(generatorClientProp(app(AiClientInterface::class), 'apiKey'))->toBe('sk-test-123');
});

it('falls back to an empty api key when config is missing', function (): void {
    config()->set('arazzo.openai.api_key', null);
    rebindAiClient();

    expect(generatorClientProp(app(AiClientInterface::class), 'apiKey'))->toBe('');
});

it('binds the ArazzoGenerator', function (): void {
    expect(app(ArazzoGenerator::class))->toBeInstanceOf(ArazzoGenerator::class);
});

it('builds the generator around the bound ai client', function (): void {
    $generator = app(ArazzoGenerator::class);

    expect(generatorClientProp($generator, 'aiClient'))->toBe(app(AiClientInterface::class));
});
