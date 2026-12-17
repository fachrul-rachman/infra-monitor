<?php

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;

test('publishes a stable uncached marker on a successful health request', function (): void {
    $this->get('/up')->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertContent("infra-monitor-up\n");
    $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
    $this->get('/login')->assertOk()->assertDontSee('infra-monitor-up');
});

test('omits the startup marker when a health diagnostic fails', function (): void {
    config(['app.debug' => false]);
    Event::listen(DiagnosingHealth::class, static function (): never {
        throw new RuntimeException('Controlled health diagnostic failure');
    });

    $this->get('/up')->assertServerError()->assertDontSee('infra-monitor-up');
    $this->getJson('/up')->assertServerError()->assertExactJson(['status' => 'down']);
});
