<?php

declare(strict_types=1);

use App\Events\ConversionUpdated;
use App\Models\Conversion;
use App\Models\User;
use App\Support\ClientNetwork;
use App\Support\SessionChannel;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;

beforeEach(function (): void {
    $this->withoutVite();
});

it('sends browser protection headers', function (): void {
    $this->get(route('home'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Content-Security-Policy');
});

it('never hands the session ID to the page', function (): void {
    $response = $this->get(route('home'))->assertOk();
    $sessionId = Session::getId();

    $props = $response->viewData('page')['props'];

    expect($props['session'])->toBe(['channel' => SessionChannel::name($sessionId)])
        ->and($response->getContent())->not->toContain($sessionId);
});

it('keeps the session ID out of conversions and their broadcasts', function (): void {
    $conversion = Conversion::factory()->create();
    $conversion->load('file');

    expect($conversion->toArray())->not->toHaveKey('session_id')
        ->and($conversion->toArray()['file'])->not->toHaveKey('session_id');

    $event = new ConversionUpdated($conversion->id);

    expect($event->broadcastWith())->not->toHaveKey('sessionId')
        ->and(json_encode($event->broadcastWith()))->not->toContain($conversion->session_id)
        ->and($event->broadcastOn()[0]->name)->toBe(SessionChannel::name($conversion->session_id))
        ->and($event->broadcastOn()[0]->name)->not->toContain($conversion->session_id);
});

it('limits how often a visitor can start conversions', function (): void {
    Queue::fake();
    $request = ['url' => 'https://www.youtube.com/watch?v=x', 'audio' => true, 'audioQuality' => 1.0];

    foreach (range(1, 10) as $_) {
        $this->post(route('converter.start'), $request)->assertRedirect(route('conversions.list'));
    }

    $this->post(route('converter.start'), $request)->assertStatus(429);
});

it('needs a file or a URL', function (): void {
    $this->from(route('home'))
        ->post(route('converter.start'), ['audio' => true, 'audioQuality' => 1.0])
        ->assertSessionHasErrors(['file', 'url']);

    expect(Conversion::count())->toBe(0);
});

it('limits login attempts', function (): void {
    User::factory()->create(['email' => 'admin@example.com']);

    foreach (range(1, 5) as $_) {
        $this->post(route('auth.login'), ['email' => 'admin@example.com', 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
    }

    $this->post(route('auth.login'), ['email' => 'admin@example.com', 'password' => 'wrong'])
        ->assertStatus(429);
});

it('caps the number of trim segments', function (): void {
    Queue::fake();

    $this->from(route('home'))->post(route('converter.start'), [
        'url' => 'https://www.youtube.com/watch?v=x',
        'audio' => true,
        'audioQuality' => 1.0,
        'segments' => array_fill(0, 21, ['start' => 1, 'duration' => 2]),
    ])->assertSessionHasErrors('segments');
});

it('counts IPv6 visitors per /64 network', function (): void {
    expect(ClientNetwork::fromIp('2001:db8:1234:5678:aaaa::1'))->toBe('2001:db8:1234:5678::/64')
        ->and(ClientNetwork::fromIp('2001:db8:1234:5678:ffff:ffff:ffff:ffff'))->toBe('2001:db8:1234:5678::/64')
        ->and(ClientNetwork::fromIp('2001:db8:1234:5679::1'))->toBe('2001:db8:1234:5679::/64')
        ->and(ClientNetwork::fromIp('203.0.113.7'))->toBe('203.0.113.7');
});

it('limits a visitor who rotates IPv6 addresses within one network', function (): void {
    Queue::fake();
    $request = ['url' => 'https://www.youtube.com/watch?v=x', 'audio' => true, 'audioQuality' => 1.0];

    foreach (range(1, 10) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::' . dechex($i)])
            ->post(route('converter.start'), $request)
            ->assertRedirect(route('conversions.list'));
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ff'])
        ->post(route('converter.start'), $request)
        ->assertStatus(429);
});
