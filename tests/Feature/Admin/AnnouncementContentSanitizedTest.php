<?php

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Notice bodies are HTML written in the admin app and shown to every customer; the api now stores them
 * already filtered (scripts, on* handlers and javascript: URLs out; formatting, links and images kept).
 */
beforeEach(function () {
    Sanctum::actingAs(User::forceCreate([
        'name' => 'Ed', 'username' => 'ann-ed', 'email' => 'ann-ed@example.com', 'password' => bcrypt('x'),
        'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]));
});

const HOSTILE_NOTICE = '<p onclick="steal()">Hi <strong>all</strong></p><script>steal()</script>'
    .'<img src="/storage/admin/a.jpg" onerror="steal()" alt="a"><a href="javascript:steal()">x</a><a href="https://example.com/x">ok</a>';

it('filters the body on create and on update', function () {
    $id = test()->postJson('/api/v1/admin/announcements', ['title' => 'Notice', 'content' => HOSTILE_NOTICE])
        ->assertOk()->json('result.id');

    $created = Announcement::findOrFail($id)->content;

    test()->putJson("/api/v1/admin/announcements/{$id}", ['content' => HOSTILE_NOTICE.'<iframe src="https://evil.test"></iframe>'])->assertOk();
    $updated = Announcement::findOrFail($id)->content;

    foreach ([$created, $updated] as $html) {
        expect($html)->not->toContain('<script')->not->toContain('onclick')->not->toContain('onerror')
            ->not->toContain('javascript:')->not->toContain('<iframe')
            ->toContain('<strong>all</strong>')->toContain('src="/storage/admin/a.jpg"')->toContain('href="https://example.com/x"');
    }
});
