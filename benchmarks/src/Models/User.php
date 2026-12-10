<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    /**
     * @var array<string, true>|null
     */
    private ?array $permissionNames = null;

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    /**
     * The user's permissions through their roles, loaded once.
     */
    public function hasPermission(string $permission): bool
    {
        $this->permissionNames ??= Permission::query()
            ->join('permission_role', 'permission_role.permission_id', '=', 'permissions.id')
            ->join('role_user', 'role_user.role_id', '=', 'permission_role.role_id')
            ->where('role_user.user_id', $this->getKey())
            ->distinct()
            ->pluck('permissions.name')
            ->flip()
            ->map(static fn (): bool => true)
            ->all();

        return isset($this->permissionNames[$permission]);
    }
}
