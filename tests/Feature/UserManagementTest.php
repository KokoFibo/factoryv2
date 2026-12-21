<?php

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia as Assert;

test('user management is available to privileged roles', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->get('/admin/users')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Users/Index')
            ->has('users.data')
            ->has('roles'));
})->with([
    'senior admin' => [6],
    'super admin' => [7],
    'developer' => [8],
]);

test('user management forbids admin roles below privileged level', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get('/admin/users')->assertForbidden();
})->with([
    'supervisor' => [3],
    'manager' => [4],
    'admin' => [5],
]);

test('privileged user can create update and delete an internal user', function (int $actorRole) {
    $this->seed(RoleSeeder::class);
    $actor = User::factory()->create(['role' => $actorRole]);

    $this->actingAs($actor)
        ->post('/admin/users', [
            'name' => 'Internal Admin',
            'email' => 'internal@example.com',
            'username' => 7001,
            'role' => 5,
            'language' => 'Id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])
        ->assertRedirect();

    $user = User::query()->where('email', 'internal@example.com')->firstOrFail();

    expect($user->role)->toBe(5)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->must_change_password)->toBeTrue();

    $this->actingAs($actor)
        ->put(route('admin.users.update', $user), [
            'name' => 'Internal Super Admin',
            'email' => 'internal@example.com',
            'username' => 7001,
            'role' => 7,
            'language' => 'En',
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertRedirect();

    expect($user->refresh()->name)->toBe('Internal Super Admin')
        ->and($user->role)->toBe(7)
        ->and($user->language)->toBe('En');

    $this->actingAs($actor)
        ->delete(route('admin.users.destroy', $user))
        ->assertRedirect();

    $this->assertModelMissing($user);
})->with([
    'senior admin' => [6],
    'super admin' => [7],
    'developer' => [8],
]);

test('privileged user cannot delete their own account from user management', function () {
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->from('/admin/users')
        ->delete(route('admin.users.destroy', $developer))
        ->assertSessionHasErrors('user');

    $this->assertModelExists($developer);
});

test('super admin cannot create a developer account', function () {
    $this->seed(RoleSeeder::class);
    $superAdmin = User::factory()->create(['role' => 7]);

    $this->actingAs($superAdmin)
        ->from('/admin/users')
        ->post('/admin/users', [
            'name' => 'New Developer',
            'email' => 'new-developer@example.com',
            'username' => 7002,
            'role' => 8,
            'language' => 'Id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])
        ->assertRedirect('/admin/users')
        ->assertSessionHasErrors('role');

    $this->assertDatabaseMissing('users', [
        'email' => 'new-developer@example.com',
    ]);
});

test('super admin cannot promote an account to developer', function () {
    $this->seed(RoleSeeder::class);
    $superAdmin = User::factory()->create(['role' => 7]);
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($superAdmin)
        ->from('/admin/users')
        ->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'username' => $admin->username,
            'role' => 8,
            'language' => $admin->language,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertRedirect('/admin/users')
        ->assertSessionHasErrors('role');

    expect($admin->refresh()->role)->toBe(5);
});

test('super admin cannot modify or delete a developer account', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($superAdmin)
        ->put(route('admin.users.update', $developer), [
            'name' => 'Changed Developer',
            'email' => $developer->email,
            'username' => $developer->username,
            'role' => 7,
            'language' => $developer->language,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertForbidden();

    $this->actingAs($superAdmin)
        ->delete(route('admin.users.destroy', $developer))
        ->assertForbidden();

    expect($developer->refresh())
        ->name->not->toBe('Changed Developer')
        ->role->toBe(8);
});

test('developer can assign the developer role', function () {
    $this->seed(RoleSeeder::class);
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->post('/admin/users', [
            'name' => 'Second Developer',
            'email' => 'second-developer@example.com',
            'username' => 7003,
            'role' => 8,
            'language' => 'Id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('users', [
        'email' => 'second-developer@example.com',
        'role' => 8,
    ]);
});

test('senior admin cannot modify or delete a developer account', function () {
    $seniorAdmin = User::factory()->create(['role' => 6]);
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($seniorAdmin)
        ->put(route('admin.users.update', $developer), [
            'name' => 'Changed Developer',
            'email' => $developer->email,
            'username' => $developer->username,
            'role' => 7,
            'language' => $developer->language,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertForbidden();

    $this->actingAs($seniorAdmin)
        ->delete(route('admin.users.destroy', $developer))
        ->assertForbidden();

    expect($developer->refresh())
        ->name->not->toBe('Changed Developer')
        ->role->toBe(8);
});

test('developer can see restricted last login data for the six configured emails', function () {
    $developer = User::factory()->create(['role' => 8, 'email' => 'developer.viewer@example.com']);
    $restrictedAccounts = [
        'admin@gmail.com' => 5,
        'kokonacci@gmail.com' => 8,
        'manager@gmail.com' => 4,
        'senior@gmail.com' => 6,
        'super@gmail.com' => 7,
        'supervisor@gmail.com' => 3,
    ];
    $generalAdmin = User::factory()->create(['role' => 5, 'email' => 'general.admin@example.com']);
    $generalManager = User::factory()->create(['role' => 4, 'email' => 'general.manager@example.com']);
    $restrictedLoginAt = now()->subDay()->startOfSecond();
    $generalLoginAt = now()->subHours(2)->startOfSecond();

    foreach ($restrictedAccounts as $email => $role) {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);
        $user->forceFill(['last_login_at' => $restrictedLoginAt])->save();
    }

    $generalAdmin->forceFill(['last_login_at' => $generalLoginAt])->save();
    $generalManager->forceFill(['last_login_at' => $generalLoginAt])->save();

    $response = $this->actingAs($developer)->get('/admin/users');

    $response->assertOk();
    $rows = collect($response->viewData('page')['props']['users']['data'])->keyBy('email');
    foreach (array_keys($restrictedAccounts) as $email) {
        expect($rows[$email])->toHaveKey('last_login_at')
            ->and($rows[$email]['last_login_at'])->toBe($restrictedLoginAt->toIso8601String());
    }

    expect($rows['general.admin@example.com'])->toHaveKey('last_login_at')
        ->and($rows['general.admin@example.com']['last_login_at'])->toBe($generalLoginAt->toIso8601String());
    expect($rows['general.manager@example.com'])->toHaveKey('last_login_at')
        ->and($rows['general.manager@example.com']['last_login_at'])->toBe($generalLoginAt->toIso8601String());
});

test('non developer user managers cannot see restricted last login data', function (int $viewerRole) {
    $viewer = User::factory()->create(['role' => $viewerRole]);
    $restrictedAccounts = [
        'admin@gmail.com' => 5,
        'kokonacci@gmail.com' => 8,
        'manager@gmail.com' => 4,
        'senior@gmail.com' => 6,
        'super@gmail.com' => 7,
        'supervisor@gmail.com' => 3,
    ];
    $generalSeniorAdmin = User::factory()->create(['role' => 6, 'email' => 'general.senior@example.com']);
    $generalAdmin = User::factory()->create(['role' => 5, 'email' => 'general.admin@example.com']);
    $generalSupervisor = User::factory()->create(['role' => 3, 'email' => 'general.supervisor@example.com']);
    $loginAt = now()->subHour()->startOfSecond();

    foreach ($restrictedAccounts as $email => $role) {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);
        $user->forceFill(['last_login_at' => $loginAt])->save();
    }

    $generalSeniorAdmin->forceFill(['last_login_at' => $loginAt])->save();
    $generalAdmin->forceFill(['last_login_at' => $loginAt])->save();
    $generalSupervisor->forceFill(['last_login_at' => $loginAt])->save();

    $response = $this->actingAs($viewer)->get('/admin/users');

    $response->assertOk();
    $rows = collect($response->viewData('page')['props']['users']['data'])->keyBy('email');

    foreach (array_keys($restrictedAccounts) as $email) {
        expect($rows)->not->toHaveKey($email);
    }

    expect($rows['general.senior@example.com'])->toHaveKey('last_login_at')
        ->and($rows['general.senior@example.com']['last_login_at'])->toBe($loginAt->toIso8601String());
    expect($rows['general.admin@example.com'])->toHaveKey('last_login_at');
    expect($rows['general.supervisor@example.com'])->toHaveKey('last_login_at');
    expect($response->viewData('page')['props']['stats']['total'])->toBe(4);
})->with([
    'senior admin' => [6],
    'super admin' => [7],
]);

test('non developer managers cannot modify or delete restricted email accounts', function (int $actorRole) {
    $actor = User::factory()->create(['role' => $actorRole]);
    $restrictedManager = User::factory()->create([
        'role' => 4,
        'email' => 'manager@gmail.com',
        'name' => 'Restricted Manager',
    ]);

    $this->actingAs($actor)
        ->put(route('admin.users.update', $restrictedManager), [
            'name' => 'Changed Manager',
            'email' => $restrictedManager->email,
            'username' => $restrictedManager->username,
            'role' => 4,
            'language' => $restrictedManager->language,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertForbidden();

    $this->actingAs($actor)
        ->delete(route('admin.users.destroy', $restrictedManager))
        ->assertForbidden();

    expect($restrictedManager->refresh())
        ->name->toBe('Restricted Manager')
        ->role->toBe(4);
})->with([
    'senior admin' => [6],
    'super admin' => [7],
]);

test('developer can modify a restricted email account', function () {
    $this->seed(RoleSeeder::class);
    $developer = User::factory()->create(['role' => 8]);
    $restrictedManager = User::factory()->create([
        'role' => 4,
        'email' => 'manager@gmail.com',
        'name' => 'Restricted Manager',
    ]);

    $this->actingAs($developer)
        ->put(route('admin.users.update', $restrictedManager), [
            'name' => 'Updated Restricted Manager',
            'email' => $restrictedManager->email,
            'username' => $restrictedManager->username,
            'role' => 4,
            'language' => $restrictedManager->language,
            'password' => '',
            'password_confirmation' => '',
        ])
        ->assertRedirect();

    expect($restrictedManager->refresh()->name)->toBe('Updated Restricted Manager');
});

test('registration route remains removed', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', [])->assertNotFound();
});
