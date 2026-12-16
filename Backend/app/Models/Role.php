<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    protected $fillable = ['name', 'guard_name'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'permission_role',
            'role_id',
            'permission_id'
        );
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'role_user',
            'role_id',
            'user_id'
        )->withPivot('department_id');
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Modules\Ticketing\Models\Department::class,
            'role_department_scopes',
            'role_id',
            'department_id'
        );
    }
}
