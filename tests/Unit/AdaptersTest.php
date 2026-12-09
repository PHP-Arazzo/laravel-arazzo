<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Queue;
use PHPArazzo\Laravel\Queue\LaravelQueueDriver;

it('dispatches to the queue', function (): void {
    Queue::fake();

    $driver = new LaravelQueueDriver;
    $driver->dispatch(new \stdClass);

    Queue::assertPushed(\stdClass::class);
});
