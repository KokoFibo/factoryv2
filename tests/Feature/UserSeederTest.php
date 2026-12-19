<?php

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\Hash;

test('user seeder creates the configured development accounts', function () {
    $this->seed(UserSeeder::class);

    $accounts = [
        'supervisor@gmail.com' => ['Supervisor', 3, true],
        'manager@gmail.com' => ['Manager', 4, true],
        'kokonacci@gmail.com' => ['Developer', 8, true],
        'super@gmail.com' => ['Super Admin', 7, true],
        'senior@gmail.com' => ['Senior Admin', 6, true],
        'admin@gmail.com' => ['Admin', 5, true],
        'funghuang@yahoo.com' => ['Rudy Chan', 7, true],
        'viayifang25@gmail.com' => ['Novia Nurullita', 6, true],
        'nukemutiarask@gmail.com' => ['Nuke Mutiara Sukma', 5, true],
        'meggmrp@gmail.com' => ['Kwarti Artista Megawati Marpaung', 5, true],
        'lulusyauqiyah@gmail.com' => ['Nila Vildakh Syauqiyah', 5, true],
        'karistaaulia36@gmail.com' => ['Karista Aulia', 5, true],
        'anggitaaag8@gmail.com' => ['Anggita Gustiaraningsih', 5, true],
        'merievyzen14@gmail.com' => ['Suzen Merievy', 6, true],
    ];

    expect(User::query()->count())->toBe(14);

    foreach ($accounts as $email => [$name, $role, $mustChangePassword]) {
        $user = User::query()->where('email', $email)->firstOrFail();

        expect($user->name)->toBe($name)
            ->and($user->role)->toBe($role)
            ->and($user->language)->toBe('Id')
            ->and($user->email_verified_at)->not->toBeNull()
            ->and($user->must_change_password)->toBe($mustChangePassword)
            ->and(Hash::check('12345678', $user->password))->toBeTrue();
    }
});

test('user seeder does not duplicate accounts when run repeatedly', function () {
    $this->seed(UserSeeder::class);
    $this->seed(UserSeeder::class);

    expect(User::query()->count())->toBe(14);
});

test('user seeder resets passwords and requires a password change when run repeatedly', function () {
    $this->seed(UserSeeder::class);
    $user = User::query()->where('email', 'funghuang@yahoo.com')->firstOrFail();
    $user->forceFill([
        'password' => Hash::make('PrivatePassword123!'),
        'must_change_password' => false,
    ])->save();

    $this->seed(UserSeeder::class);

    expect($user->refresh())
        ->must_change_password->toBeTrue()
        ->and(Hash::check('12345678', $user->password))->toBeTrue();
});

test('user seeder requires existing seeded accounts to change their password', function () {
    $this->seed(UserSeeder::class);
    $user = User::query()->where('email', 'admin@gmail.com')->firstOrFail();
    $user->forceFill(['must_change_password' => false])->save();

    $this->seed(UserSeeder::class);

    expect($user->refresh()->must_change_password)->toBeTrue()
        ->and(Hash::check('12345678', $user->password))->toBeTrue();
});

test('seeded account can authenticate with the configured password', function (string $email) {
    $this->seed(UserSeeder::class);
    $user = User::query()->where('email', $email)->firstOrFail();

    $this->post('/login', [
        'email' => $email,
        'password' => '12345678',
    ])->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);
})->with([
    'developer' => ['kokonacci@gmail.com'],
    'super admin' => ['super@gmail.com'],
    'senior admin' => ['senior@gmail.com'],
    'admin' => ['admin@gmail.com'],
    'new super admin' => ['funghuang@yahoo.com'],
    'new senior admin' => ['merievyzen14@gmail.com'],
]);

test('seeded admins are forced to change their password before accessing admin pages', function (string $email) {
    $this->seed(UserSeeder::class);
    $user = User::query()->where('email', $email)->firstOrFail();

    $this->post('/login', [
        'email' => $email,
        'password' => '12345678',
    ])->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);

    $this->actingAs($user)
        ->get('/admin')
        ->assertRedirect(route('password.change-required'));
})->with([
    'developer' => ['kokonacci@gmail.com'],
    'super admin' => ['super@gmail.com'],
    'senior admin' => ['senior@gmail.com'],
    'admin' => ['admin@gmail.com'],
]);

test('supervisor and manager accounts cannot authenticate', function (string $email) {
    $this->seed(UserSeeder::class);

    $this->post('/login', [
        'email' => $email,
        'password' => '12345678',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
})->with([
    'manager' => ['manager@gmail.com'],
    'supervisor' => ['supervisor@gmail.com'],
]);
