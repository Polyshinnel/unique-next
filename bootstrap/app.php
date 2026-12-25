<?php

use App\Domain\Catalog\Changes\CleanCatalogChangeLogCommand;
use App\Domain\Catalog\Import\Commands\ImportProductsCommand;
use App\Domain\Catalog\Import\Commands\UpdateExistingProductsCommand;
use App\Domain\Catalog\Import\Commands\UpdateRevisionProductsCommand;
use App\Domain\Feed\Commands\CleanFeedsCommand;
use App\Domain\Feed\Commands\GenerateFeedCommand;
use App\Domain\Feed\Commands\ScheduleFeedsCommand;
use App\Domain\Seo\Commands\GenerateSitemapCommand;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        ImportProductsCommand::class,
        UpdateExistingProductsCommand::class,
        UpdateRevisionProductsCommand::class,
        GenerateSitemapCommand::class,
        GenerateFeedCommand::class,
        ScheduleFeedsCommand::class,
        CleanFeedsCommand::class,
        CleanCatalogChangeLogCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
