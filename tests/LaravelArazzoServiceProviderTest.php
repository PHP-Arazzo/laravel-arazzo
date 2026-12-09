<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel\Tests;

use Illuminate\Container\Container;
use PHPArazzo\Laravel\LaravelArazzoServiceProvider;
use Spatie\LaravelPackageTools\Package;

it('configurePackage sets package name', function (): void {
    $sp = new LaravelArazzoServiceProvider(new Container);
    $pkg = new Package;
    $sp->configurePackage($pkg);
    expect($pkg->name)->toBe('laravel-arazzo');
});
