<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\JobRole;
use App\Enums\PermissionKey;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser; // <-- 1. ADDED THIS IMPORT
use Filament\Panel; // <-- 2. ADDED THIS IMPORT
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'permission_group_id', 'area_code', 'project_list_team_id', 'job_role', 'last_login_at', 'business_units'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery // <-- 3. APPENDED FilamentUser HERE
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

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
            'role' => UserRole::class,
            'job_role' => JobRole::class,
            'project_list_team_id' => 'integer',
            'business_units' => 'array',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Since this is a front-end app panel, allow all authenticated users in
        return true;
    }

    /**
     * @return BelongsTo<PermissionGroup, $this>
     */
    public function permissionGroup(): BelongsTo
    {
        return $this->belongsTo(PermissionGroup::class);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)->withTimestamps();
    }

    /**
     * @return HasMany<ProjectPresence, $this>
     */
    public function projectPresences(): HasMany
    {
        return $this->hasMany(ProjectPresence::class);
    }

    /**
     * @return HasMany<DocumentPackTemplate, $this>
     */
    public function documentPackTemplates(): HasMany
    {
        return $this->hasMany(DocumentPackTemplate::class);
    }

    public function isAdministrator(): bool
    {
        return $this->role === UserRole::Admin || $this->permissionGroup?->slug === 'admin';
    }

    public function hasPermission(PermissionKey|string $permission): bool
    {
        $permissionKey = $permission instanceof PermissionKey ? $permission->value : $permission;

        if ($this->isAdministrator() && $permissionKey !== PermissionKey::ProjectsCreateNonSalesforce->value) {
            return true;
        }

        $group = $this->permissionGroup;

        if ($group === null) {
            return false;
        }

        return $group->permissions()->where('key', $permissionKey)->exists();
    }
}
