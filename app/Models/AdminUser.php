<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AdminUser extends Authenticatable
{
    use HasFactory;
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasConfirmedTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(AdminRole::class, 'admin_user_role')->withTimestamps();
    }

    /** @var array<string, true>|null Per-instance memo of permission slugs (keys); the auth user lives for the whole request. */
    private ?array $permissionSlugMemo = null;

    /**
     * Distinct permission slugs granted through this admin's roles, loaded with one query and memoized on the instance.
     * Callers that change roles or role permissions must call forgetPermissionCache() on any instance still in use.
     *
     * @return Collection<int, string>
     */
    public function permissionSlugs(): Collection
    {
        if ($this->permissionSlugMemo === null) {
            $slugs = DB::table('admin_permissions')
                ->join('admin_permission_role', 'admin_permission_role.admin_permission_id', '=', 'admin_permissions.id')
                ->join('admin_user_role', 'admin_user_role.admin_role_id', '=', 'admin_permission_role.admin_role_id')
                ->where('admin_user_role.admin_user_id', $this->getKey())
                ->distinct()
                ->pluck('admin_permissions.slug');
            $this->permissionSlugMemo = array_fill_keys($slugs->all(), true);
        }

        return collect(array_keys($this->permissionSlugMemo))->values();
    }

    public function forgetPermissionCache(): void
    {
        $this->permissionSlugMemo = null;
    }

    public function refresh(): static
    {
        $this->forgetPermissionCache();

        return parent::refresh();
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $this->permissionSlugs();

        return isset($this->permissionSlugMemo[$permission]);
    }
}
