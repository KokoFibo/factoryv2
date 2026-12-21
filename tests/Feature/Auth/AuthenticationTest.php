<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();
    $loginAt = now()->addMinute()->startOfSecond();
    $this->travelTo($loginAt);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('admin.dashboard', absolute: false));
    expect($user->refresh()->last_login_at?->toDateTimeString())->toBe($loginAt->toDateTimeString());
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
    expect($user->refresh()->last_login_at)->toBeNull();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});

test('authenticated roles below admin cannot access the application', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get('/admin')->assertForbidden();
})->with([
    'supervisor' => [3],
    'manager' => [4],
]);
