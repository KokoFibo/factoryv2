<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'username', 'password', 'role', 'language'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_SUPER_ADMIN = 7;

    public const ROLE_DEVELOPER = 8;

    public const USER_MANAGEMENT_ROLES = [
        self::ROLE_SUPER_ADMIN,
        self::ROLE_DEVELOPER,
    ];

    public const DEVELOPER_ONLY_EMAILS = [
        'admin@gmail.com',
        'kokonacci@gmail.com',
        'manager@gmail.com',
        'senior@gmail.com',
        'super@gmail.com',
        'supervisor@gmail.com',
    ];

    public const ASSIGNABLE_ROLE_IDS = [3, 4, 5, 6, 7, 8];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'username' => 'integer',
            'role' => 'integer',
        ];
    }

    public function assignedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role');
    }

    /**
     * @return list<int>
     */
    public function manageableRoleIds(): array
    {
        if ((int) $this->role === self::ROLE_DEVELOPER) {
            return self::ASSIGNABLE_ROLE_IDS;
        }

        return array_values(array_filter(
            self::ASSIGNABLE_ROLE_IDS,
            fn (int $roleId): bool => $roleId !== self::ROLE_DEVELOPER,
        ));
    }

    public function canManageUser(User $user): bool
    {
        if (
            (int) $this->role !== self::ROLE_DEVELOPER
            && in_array(mb_strtolower(trim((string) $user->email)), self::DEVELOPER_ONLY_EMAILS, true)
        ) {
            return false;
        }

        return in_array((int) $user->role, $this->manageableRoleIds(), true);
    }
}
