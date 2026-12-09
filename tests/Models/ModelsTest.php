<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel\Tests\Models;

use PHPArazzo\Laravel\Models\ArazzoDefinition;
use PHPArazzo\Laravel\Models\ArazzoEvent;
use PHPArazzo\Laravel\Models\ArazzoExecution;
use PHPArazzo\Laravel\Models\ArazzoPendingCorrelation;
use PHPArazzo\Laravel\Support\Config;

it('ArazzoDefinition is instantiable with correct table', function (): void {
    $model = new ArazzoDefinition;
    expect($model)->toBeInstanceOf(ArazzoDefinition::class);
    expect($model->getTable())->toBe(Config::definitionsTable());
});

it('ArazzoExecution is instantiable with correct table', function (): void {
    $model = new ArazzoExecution;
    expect($model)->toBeInstanceOf(ArazzoExecution::class);
    expect($model->getTable())->toBe(Config::executionsTable());
});

it('ArazzoEvent is instantiable with correct table', function (): void {
    $model = new ArazzoEvent;
    expect($model)->toBeInstanceOf(ArazzoEvent::class);
    expect($model->getTable())->toBe(Config::eventsTable());
});

it('ArazzoPendingCorrelation is instantiable with correct table', function (): void {
    $model = new ArazzoPendingCorrelation;
    expect($model)->toBeInstanceOf(ArazzoPendingCorrelation::class);
    expect($model->getTable())->toBe(Config::pendingCorrelationsTable());
});
