<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

dataset('workshop token endpoints', [
    'image callback' => ['/api/workshop/callback', ['order_code' => 'OD1', 'status' => 'success']],
    'frame-joining signal' => ['/api/workshop/order-in-ghep-khung', ['order_codes' => 'OD1']],
    'system alert' => ['/api/workshop/alert', ['source' => 'SYSTEM', 'title' => 'Disk full', 'message' => 'x']],
]);

it('refuses every caller when no workshop token is configured', function (string $url, array $payload) {
    config(['services.workshop.callback_token' => '']);

    $status = $this->withHeader('X-WORKSHOP-TOKEN', '')->postJson($url, $payload)->status();
    $this->postJson($url, $payload + ['token' => ''])->assertStatus($status);

    expect($status)->toBeIn([401, 403])
        ->and(DB::table('system_alerts')->count())->toBe(0);
})->with('workshop token endpoints');

it('refuses a wrong token and accepts the configured one', function (string $url, array $payload) {
    config(['services.workshop.callback_token' => 'configured-workshop-token']);

    expect($this->withHeader('X-WORKSHOP-TOKEN', 'wrong')->postJson($url, $payload)->status())->toBeIn([401, 403])
        ->and($this->withHeader('X-WORKSHOP-TOKEN', 'configured-workshop-token')->postJson($url, $payload)->status())
        ->not->toBeIn([401, 403]);
})->with('workshop token endpoints');

it('ships no fallback AI callback token', function () {
    expect(file_get_contents(base_path('config/workshop.php')))->toContain("env('AI_CALLBACK_TOKEN', '')");
});
