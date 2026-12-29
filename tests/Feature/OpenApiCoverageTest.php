<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\Yaml\Yaml;

it('documents every registered /api/v1 route in docs/openapi.yaml with no missing or extra operations', function (): void {
    /** @var array{openapi: string, paths: array<string, array<string, mixed>>} $spec */
    $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));

    expect($spec['openapi'])->toBe('3.1.0');

    $specOperations = [];
    foreach ($spec['paths'] as $path => $methods) {
        foreach (array_keys($methods) as $method) {
            $upper = strtoupper($method);
            if (in_array($upper, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $specOperations[] = "{$upper} {$path}";
            }
        }
    }
    sort($specOperations);

    $laravelOperations = [];
    /** @var Route $route */
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $uri = '/'.ltrim($route->uri(), '/');
        if (! str_starts_with($uri, '/api/v1/')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                continue;
            }

            $laravelOperations[] = "{$method} {$uri}";
        }
    }
    sort($laravelOperations);

    $missingFromSpec = array_values(array_diff($laravelOperations, $specOperations));
    $extraInSpec = array_values(array_diff($specOperations, $laravelOperations));

    expect($missingFromSpec)->toBe([], 'Routes missing from docs/openapi.yaml: '.implode(', ', $missingFromSpec))
        ->and($extraInSpec)->toBe([], 'Extra operations in docs/openapi.yaml not registered in Laravel: '.implode(', ', $extraInSpec));
});
