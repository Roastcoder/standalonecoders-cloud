<?php

use Illuminate\Support\Facades\Http;

afterEach(fn () => $this->travelBack());

it('does not report a slow github response as clock drift', function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/zen' => function () {
        $stamped = now()->toRfc7231String();
        $this->travel(57)->seconds();

        return Http::response('ok', 200, ['Date' => $stamped]);
    }]);

    assertGithubClockInSync('https://api.github.com');
})->throwsNoExceptions();

it('reports a clock that is behind github', function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/zen' => Http::response('ok', 200, ['Date' => now()->addMinutes(2)->toRfc7231String()])]);

    assertGithubClockInSync('https://api.github.com');
})->throws(Exception::class, 'System time is out of sync with GitHub API time');

it('reports a clock that is ahead of github', function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/zen' => Http::response('ok', 200, ['Date' => now()->subMinutes(2)->toRfc7231String()])]);

    assertGithubClockInSync('https://api.github.com');
})->throws(Exception::class, 'System time is out of sync with GitHub API time');

it('passes when a later github response has a current date', function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    Http::fake(['https://api.github.com/zen' => Http::sequence()
        ->push('ok', 200, ['Date' => now()->subMinutes(2)->toRfc7231String()])
        ->push('ok', 200, ['Date' => now()->toRfc7231String()])]);

    assertGithubClockInSync('https://api.github.com');
    Http::assertSentCount(2);
});
