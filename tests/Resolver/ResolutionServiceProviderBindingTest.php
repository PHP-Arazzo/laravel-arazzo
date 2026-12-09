<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel\Tests\Resolution;

use Alama\Arazzo\Contracts\Interfaces\SourceResolverInterface;
use Alama\Arazzo\Sources\Sources;

it('resolves SourceResolverInterface from the container as a Sources', function (): void {
    $resolver = $this->app->make(SourceResolverInterface::class);

    expect($resolver)->toBeInstanceOf(Sources::class);
});
