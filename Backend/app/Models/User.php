<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        'gender',
        'department',
        'department_id',
        'student_id',
        'preferred_locale',
        'last_login_at',
        'avatar_path',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    public function studentProfile()
    {
        return $this->hasOne(StudentProfile::class);
    }

    /** Link to the user's photo (a short-lived signed link on S3); null when they have none. */
    public function getAvatarUrlAttribute(): ?string
    {
        if (!$this->avatar_path) {
            return null;
        }

        $disk = \Illuminate\Support\Facades\Storage::disk((string) config('filesystems.attachments_disk', 's3'));

        try {
            return $disk->temporaryUrl($this->avatar_path, now()->addMinutes(60));
        } catch (\Throwable) {
            return $disk->url($this->avatar_path);
        }
    }

    public function department()
    {
        return $this->belongsTo(\App\Modules\Ticketing\Models\Department::class, 'department_id');
    }

    public function roles()
    {
        return $this->belongsToMany(
            Role::class,
            'role_user',
            'user_id',
            'role_id'
        )->withPivot('department_id');
    }

    public function isStudent(): bool
    {
        return $this->role === 'student';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /**
     * Organisation-wide ticket authority (the old "role === 'admin'" checks): the built-in
     * admin role, or any role — including custom ones — granted "view all tickets".
     * Such users see every ticket and are not limited to their own department.
     */
    public function hasFullTicketAccess(): bool
    {
        return $this->role === 'admin'
            || $this->hasPermission('admin.tickets.view_all')
            || $this->hasPermission('tickets.view_all');
    }

    /**
     * May the user perform this ticket ACTION (approve, assign, close, …)?
     * The built-in admin role can do everything; everyone else needs the permission itself.
     * Note: "view all tickets" (hasFullTicketAccess) only widens WHICH tickets — it never grants
     * an action on its own.
     */
    public function canPerform(string $permission): bool
    {
        return $this->role === 'admin' || $this->hasPermission($permission);
    }

    /**
     * Whether the user holds the role with this name. RBAC roles (role_user) are authoritative
     * when present; accounts without any RBAC role fall back to the users.role column.
     */
    public function hasRoleNamed(string $roleName): bool
    {
        $roles = $this->relationLoaded('roles') ? $this->roles : $this->roles()->get();
        if ($roles->isNotEmpty()) {
            return $roles->contains(fn ($role) => $role->name === $roleName);
        }

        return $this->role === $roleName;
    }

    public function hasRoleInDepartment(string $roleName, int $departmentId): bool
    {
        return $this->roles()
            ->wherePivot('department_id', $departmentId)
            ->where('name', $roleName)
            ->exists();
    }

    public function isManagerOf(int $departmentId): bool
    {
        return $this->hasRoleInDepartment('department_manager', $departmentId);
    }

    public function hasPermission(string $permissionName): bool
    {
        // When the user has RBAC roles assigned, those roles are authoritative: the user
        // has exactly the permissions their roles grant. This matches GET /api/admin/me/permissions
        // (what the admin UI shows/gates on) and keeps custom roles from silently inheriting
        // the built-in "staff" permissions they were never given.
        $hasRbacRoles = $this->relationLoaded('roles') ? $this->roles->isNotEmpty() : $this->roles()->exists();

        if ($hasRbacRoles) {
            return $this->roles()
                ->whereHas('permissions', function ($q) use ($permissionName) {
                    $q->where('name', $permissionName);
                })
                ->exists();
        }

        // ── Fallbacks below only apply to accounts with no role_user pivot yet ──

        // Secondary fallback: resolve effective role from users.role and read permissions
        // from roles/permissions tables (helps when role_user pivot is missing).
        $normalizedRole = match ($this->role) {
            'admin' => 'admin',
            'student' => 'student',
            default => 'staff',
        };

        $roleFromTable = Role::query()
            ->where('name', $normalizedRole)
            ->where('guard_name', 'web')
            ->first();

        if ($roleFromTable) {
            $fromRoleTable = $roleFromTable->permissions()
                ->where('name', $permissionName)
                ->exists();

            if ($fromRoleTable) {
                return true;
            }
        }

        // Legacy mapping from users.role => permissions
        $role = $this->role;

        $legacy = match ($role) {
            'admin' => [
                'admin.users.manage',
                'admin.users.profile.view',
                'admin.tickets.view_all',
                'admin.roles.manage',
                'admin.permissions.manage',
                'admin.roles.assign',
                'admin.events.manage',
                'tickets.escalate',
                'tickets.close',
            ],
            'staff' => [
                'tickets.view_scoped',
                'tickets.view_any',
                'tickets.assign',
                'tickets.approve',
            ],
            default => [
                'tickets.view_scoped',
                'tickets.view_any',
            ],
        };

        return in_array($permissionName, $legacy, true);
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }
}
