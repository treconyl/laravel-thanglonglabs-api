<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function routeMatches(string $method, string $uri): bool
{
    try {
        Route::getRoutes()->match(Request::create($uri, $method));

        return true;
    } catch (NotFoundHttpException) {
        return false;
    }
}

it('only routes numeric keys to id-bound endpoints', function (string $method, string $prefix) {
    expect(routeMatches($method, $prefix.'123'))->toBeTrue()
        ->and(routeMatches($method, $prefix.'abc'))->toBeFalse()
        ->and(routeMatches($method, $prefix.'1;DROP'))->toBeFalse();
})->with([
    'admin order' => ['GET', '/api/v1/admin/orders/'],
    'admin customer' => ['GET', '/api/v1/admin/customer/'],
    'admin product' => ['GET', '/api/v1/admin/products/'],
    'public product' => ['GET', '/api/products/'],
    'user team member' => ['PUT', '/api/v1/user/team-members/'],
]);

it('routes UUID notification ids and string proposal ids', function () {
    $uuid = (string) Str::uuid();

    expect(routeMatches('POST', "/api/v1/user/notifications/{$uuid}/read"))->toBeTrue()
        ->and(routeMatches('DELETE', "/api/v1/admin/notifications/{$uuid}"))->toBeTrue()
        ->and(routeMatches('DELETE', '/api/v1/user/notifications/123'))->toBeFalse()
        ->and(routeMatches('POST', '/api/v1/admin/mobile-ops/proposals/prop_ab12/approve'))->toBeTrue()
        ->and(routeMatches('GET', '/api/v1/admin/orders/by-code/26120001'))->toBeTrue();
});
