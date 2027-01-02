<?php

namespace App\Models;

use App\Contracts\Validatable;
use App\Enums\CustomizationKey;
use App\Enums\ServerUserSettingKey;
use App\Enums\SubuserPermission;
use App\Events\User\Deleting;
use App\Exceptions\DisplayException;
use App\Extensions\Avatar\AvatarService;
use App\Models\Traits\HasAccessTokens;
use App\Services\Helpers\LanguageService;
use App\Services\Users\RoleAccessRevocationService;
use App\Traits\HasValidation;
use BackedEnum;
use Closure;
use DateTimeZone;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\In;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use ResourceBundle;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

/**
 * App\Models\User.
 *
 * @property int $id
 * @property string $uuid
 * @property string $email
 * @property string $password
 * @property string|null $remember_token
 * @property bool $legacy_remember
 * @property string $language
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $username
 * @property string|null $external_id
 * @property string $timezone
 * @property array<string, mixed>|null $oauth
 * @property string|array<string, mixed>|null $customization
 * @property string|null $mfa_app_secret
 * @property string[]|null $mfa_app_recovery_codes
 * @property bool $mfa_email_enabled
 * @property bool $is_managed_externally
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ActivityLog> $activity
 * @property-read int|null $activity_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ApiKey> $apiKeys
 * @property-read int|null $api_keys_count
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Server> $servers
 * @property-read int|null $servers_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, UserSSHKey> $sshKeys
 * @property-read \Illuminate\Database\Eloquent\Collection<int, UserSession> $sessions
 * @property-read int|null $ssh_keys_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Server> $subServers
 * @property-read int|null $sub_servers_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Subuser> $subusers
 * @property-read int|null $subusers_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ServerUserSettings> $serverSettings
 * @property-read int|null $server_settings_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ApiKey> $tokens
 * @property-read int|null $tokens_count
 *
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static Builder<static>|User newModelQuery()
 * @method static Builder<static>|User newQuery()
 * @method static Builder<static>|User permission($permissions, $without = false)
 * @method static Builder<static>|User query()
 * @method static Builder<static>|User role($roles, $guard = null, $without = false)
 * @method static Builder<static>|User whereCreatedAt($value)
 * @method static Builder<static>|User whereCustomization($value)
 * @method static Builder<static>|User whereEmail($value)
 * @method static Builder<static>|User whereExternalId($value)
 * @method static Builder<static>|User whereId($value)
 * @method static Builder<static>|User whereIsManagedExternally($value)
 * @method static Builder<static>|User whereLanguage($value)
 * @method static Builder<static>|User whereMfaAppRecoveryCodes($value)
 * @method static Builder<static>|User whereMfaAppSecret($value)
 * @method static Builder<static>|User whereMfaEmailEnabled($value)
 * @method static Builder<static>|User whereOauth($value)
 * @method static Builder<static>|User wherePassword($value)
 * @method static Builder<static>|User whereRememberToken($value)
 * @method static Builder<static>|User whereTimezone($value)
 * @method static Builder<static>|User whereUpdatedAt($value)
 * @method static Builder<static>|User whereUsername($value)
 * @method static Builder<static>|User whereUuid($value)
 * @method static Builder<static>|User withoutPermission($permissions)
 * @method static Builder<static>|User withoutRole($roles, $guard = null)
 */
class User extends Model implements AuthenticatableContract, AuthorizableContract, CanResetPasswordContract, FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, HasEmailAuthentication, HasName, HasTenants, PasskeyUser, Validatable
{
    use Authenticatable;
    use Authorizable { can as protected canned; }
    use CanResetPassword;
    use HasAccessTokens;
    use HasFactory;
    use HasRoles {
        assignRole as protected baseAssignRole;
        removeRole as protected baseRemoveRole;
        syncRoles as protected baseSyncRoles;
    }
    use HasValidation { getRules as getValidationRules; }
    use Notifiable;
    use PasskeyAuthenticatable;

    public const USER_LEVEL_USER = 0;

    public const USER_LEVEL_ADMIN = 1;

    /**
     * The resource name for this model when it is transformed into an
     * API representation using fractal. Also used as name for api key permissions.
     */
    public const RESOURCE_NAME = 'user';

    /**
     * A list of mass-assignable variables.
     */
    protected $fillable = [
        'external_id',
        'is_managed_externally',
        'username',
        'email',
        'password',
        'language',
        'timezone',
        'mfa_app_secret',
        'mfa_app_recovery_codes',
        'mfa_email_enabled',
        'oauth',
        'customization',
    ];

    /**
     * The attributes excluded from the model's JSON form.
     */
    protected $hidden = ['password', 'remember_token', 'legacy_remember', 'mfa_app_secret', 'mfa_app_recovery_codes', 'oauth'];

    /** @var array<string, int[]|null> */
    protected array $restrictedNodeIdsCache = [];

    /**
     * Default values for specific fields in the database.
     */
    protected $attributes = [
        'external_id' => null,
        'is_managed_externally' => false,
        'language' => 'en',
        'timezone' => 'UTC',
        'mfa_app_secret' => null,
        'mfa_app_recovery_codes' => null,
        'mfa_email_enabled' => false,
        'oauth' => '[]',
        'customization' => null,
    ];

    /** @var array<array-key, string[]> */
    public static array $validationRules = [
        'uuid' => ['nullable', 'string', 'size:36', 'unique:users,uuid'],
        'email' => ['required', 'email', 'between:1,255', 'unique:users,email'],
        'external_id' => ['sometimes', 'nullable', 'string', 'max:255', 'unique:users,external_id'],
        'is_managed_externally' => ['boolean'],
        'username' => ['required', 'between:1,255', 'unique:users,username'],
        'password' => ['sometimes', 'nullable', 'string'],
        'language' => ['string'],
        'timezone' => ['string'],
        'mfa_app_secret' => ['nullable', 'string'],
        'mfa_app_recovery_codes' => ['nullable', 'array'],
        'mfa_app_recovery_codes.*' => ['string'],
        'mfa_email_enabled' => ['boolean'],
        'oauth' => ['array', 'nullable'],
        'customization' => ['array', 'nullable'],
        'customization.console_rows' => ['integer', 'min:1'],
        'customization.console_font' => ['string'],
        'customization.console_font_size' => ['integer', 'min:1'],
        'customization.console_graph_period' => ['integer', 'min:1'],
        'customization.top_navigation' => ['boolean'],
        'customization.dashboard_layout' => ['string', 'in:grid,table'],
        'customization.theme' => ['string'],
        'customization.servers_per_page' => ['integer', 'min:0'],
    ];

    protected function casts(): array
    {
        return [
            'is_managed_externally' => 'boolean',
            'legacy_remember' => 'boolean',
            'mfa_app_secret' => 'encrypted',
            'mfa_app_recovery_codes' => 'encrypted:array',
            'mfa_email_enabled' => 'boolean',
            'oauth' => 'array',
            'customization' => 'array',
        ];
    }

    protected static function booting(): void
    {
        // Registered before HasRoles adds its own hook, which takes the roles away.
        static::deleting(function (self $user) {
            throw_if($user->servers()->count() > 0, new DisplayException(trans('exceptions.users.has_servers')));

            throw_if(request()->user()?->id === $user->id, new DisplayException(trans('exceptions.users.is_self')));

            event(new Deleting($user));
        });
    }

    protected static function booted(): void
    {
        static::creating(function (self $user) {
            $user->uuid ??= Str::uuid()->toString();
            $user->timezone ??= config('app.timezone');

            return true;
        });

        static::saving(function (self $user) {
            $user->username = str($user->username)->lower()->toString();
            $user->email = str($user->email)->lower()->toString();
        });
    }

    /** Another role can also take access away, by limiting the user to its nodes. */
    public function assignRole(mixed ...$roles): static
    {
        return $this->revokingLostAccess(fn () => $this->baseAssignRole(...$roles));
    }

    public function removeRole(mixed ...$role): static
    {
        return $this->revokingLostAccess(fn () => $this->baseRemoveRole(...$role));
    }

    public function syncRoles(mixed ...$roles): static
    {
        return $this->revokingLostAccess(fn () => $this->baseSyncRoles(...$roles));
    }

    /** @param  Closure(): mixed  $change */
    private function revokingLostAccess(Closure $change): static
    {
        if (!$this->exists) {
            $change();

            return $this;
        }

        $service = App::make(RoleAccessRevocationService::class);
        $snapshot = $service->snapshot([$this]);

        $change();

        $service->revokeLostAccess($snapshot);

        return $this;
    }

    /**
     * Implement language verification by overriding Eloquence's gather
     * rules function.
     */
    public static function getRules(): array
    {
        $rules = self::getValidationRules();

        $rules['language'][] = new In(ResourceBundle::getLocales(''));
        $rules['timezone'][] = new In(DateTimeZone::listIdentifiers());

        return $rules;
    }

    /**
     * A saved language can stop being available, e.g. when its plugin is removed,
     * so fall back to the default locale when reading it.
     */
    public function language(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value && App::call(fn (LanguageService $service) => $service->isLanguageAvailable($value)) ? $value : config('app.locale', 'en'),
        );
    }

    public function username(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => str($value)->lower()->trim()->toString(),
        );
    }

    public function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => str($value)->lower()->trim()->toString(),
        );
    }

    /**
     * Returns all servers that a user owns.
     *
     * @return HasMany<Server, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class, 'owner_id');
    }

    /** @return HasMany<ApiKey, $this> */
    public function apiKeys(?int $type = ApiKey::TYPE_ACCOUNT): HasMany
    {
        return $this->hasMany(ApiKey::class)
            ->where('key_type', $type);
    }

    /** @return HasMany<UserSSHKey, $this> */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(UserSSHKey::class);
    }

    /**
     * Devices this user is signed in on.
     *
     * @return HasMany<UserSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(UserSession::class);
    }

    /**
     * Returns all the activity logs where this user is the subject — not to
     * be confused by activity logs where this user is the _actor_.
     *
     * @return MorphToMany<ActivityLog, $this>
     */
    public function activity(): MorphToMany
    {
        return $this->morphToMany(ActivityLog::class, 'subject', 'activity_log_subjects');
    }

    /**
     * Returns all the servers that a user can access.
     * Either because they are an admin or because they are the owner/ a subuser of the server.
     */
    public function accessibleServers(): Builder
    {
        if ($this->canned('viewAny', Server::class)) {
            return Server::select('servers.*')
                ->leftJoin('subusers', 'subusers.server_id', '=', 'servers.id')
                ->where(function (Builder $builder) {
                    $builder->where('servers.owner_id', $this->id)->orWhere('subusers.user_id', $this->id)->orWhereIn('servers.node_id', $this->accessibleNodes()->pluck('id'));
                })
                ->distinct('servers.id');
        }

        return $this->directAccessibleServers();
    }

    /**
     * Returns all the servers that a user can access "directly".
     * This means either because they are the owner or a subuser of the server.
     */
    public function directAccessibleServers(): Builder
    {
        return Server::select('servers.*')
            ->leftJoin('subusers', 'subusers.server_id', '=', 'servers.id')
            ->where(function (Builder $builder) {
                $builder->where('servers.owner_id', $this->id)->orWhere('subusers.user_id', $this->id);
            })
            ->distinct('servers.id');
    }

    /** @return Builder<Node> */
    public function accessibleNodes(): Builder
    {
        // Root admins can access all nodes
        if ($this->isRootAdmin()) {
            return Node::query();
        }

        $nodeIds = $this->restrictedNodeIds();

        return $nodeIds === null ? Node::query() : Node::whereIn('id', $nodeIds);
    }

    /**
     * Node ids the given roles (by default the user's own) are limited to, or null when no role restricts nodes.
     * Empty when the nodes of a limited role were all deleted.
     * Cached per role set, since policies call this once per row.
     *
     * @param  Collection<int, Role>|null  $roles
     * @return int[]|null
     */
    protected function restrictedNodeIds(?Collection $roles = null): ?array
    {
        $roles ??= $this->roles;
        $roleIds = $roles->pluck('id')->sort()->values()->all();
        $key = implode(',', $roleIds);

        if (!array_key_exists($key, $this->restrictedNodeIdsCache)) {
            $nodeIds = NodeRole::whereIn('role_id', $roleIds)->distinct()->pluck('node_id')->all();
            $restricted = $nodeIds !== [] || $roles->contains('restricted_to_nodes', true);
            $this->restrictedNodeIdsCache[$key] = $restricted ? $nodeIds : null;
        }

        return $this->restrictedNodeIdsCache[$key];
    }

    /**
     * Whether the user's roles limit them to certain nodes.
     */
    public function isNodeRestricted(): bool
    {
        return !$this->isRootAdmin() && $this->restrictedNodeIds() !== null;
    }

    public function subusers(): HasMany
    {
        return $this->hasMany(Subuser::class);
    }

    public function subServers(): BelongsToMany
    {
        return $this->belongsToMany(Server::class, 'subusers');
    }

    /** @return HasMany<ServerUserSettings, $this> */
    public function serverSettings(): HasMany
    {
        return $this->hasMany(ServerUserSettings::class);
    }

    public function getServerSetting(Server $server, ServerUserSettingKey $key): string|int|bool
    {
        $settings = $this->serverSettings()->where('server_id', $server->id)->first()->settings ?? [];

        return $settings[$key->value] ?? $key->getDefaultValue();
    }

    public function updateServerSetting(Server $server, ServerUserSettingKey $key, string|int|bool $value): void
    {
        $row = $this->serverSettings()->firstOrNew(['server_id' => $server->id]);

        $settings = $row->settings ?? [];
        $settings[$key->value] = $value;

        $row->settings = array_intersect_key($settings, ServerUserSettingKey::getDefaultSettings());
        $row->save();
    }

    /** @return ($key is null ? array<string, string|int|bool> : string|int|bool) */
    public function getCustomization(?CustomizationKey $key = null): array|string|int|bool|null
    {
        $customization = (is_string($this->customization) ? json_decode($this->customization, true) : $this->customization) ?? [];
        $customization = array_merge(CustomizationKey::getDefaultCustomization(), $customization);

        return !$key ? $customization : $customization[$key->value];
    }

    public function setCustomization(CustomizationKey $key, string|int|bool $value): void
    {
        DB::transaction(function () use ($key, $value) {
            // Re-read the raw stored data under lock so concurrent updates to other
            // keys aren't lost, and merge into it rather than getCustomization(),
            // which mixes in enum defaults that don't all pass this model's
            // validation rules.
            $raw = static::query()->whereKey($this->getKey())->lockForUpdate()->value('customization');
            $customization = (is_string($raw) ? json_decode($raw, true) : $raw) ?? [];
            $customization[$key->value] = $value;

            $this->update(['customization' => $customization]);
        });
    }

    protected function hasPermission(Server $server, string $permission = ''): bool
    {
        // The demo accounts are shared publicly, so nobody may change a server, not even its owner.
        if (config('panel.demo') && !in_array($permission, SubuserPermission::readOnly(), true)) {
            return false;
        }

        if ($server->owner_id === $this->id) {
            return true;
        }

        // Admins with "update server" get every permission. This is the expensive check, so share it across permissions.
        if (Context::remember("users.$this->id.servers.$server->id:update", fn () => $this->canned('update', $server))) {
            return true;
        }

        // If the user only has "view" permissions allow viewing the console
        if ($permission === SubuserPermission::WebsocketConnect->value && $this->canned('view', $server)) {
            return true;
        }

        $subuser = $server->subusers->where('user_id', $this->id)->first();
        if (!$subuser || empty($permission)) {
            return false;
        }

        return in_array($permission, $subuser->permissions);
    }

    protected function checkPermission(Server $server, string|SubuserPermission $permission = ''): bool
    {
        if ($permission instanceof SubuserPermission) {
            $permission = $permission->value;
        }

        $contextKey = "users.$this->id.servers.$server->id.$permission";

        return Context::remember($contextKey, fn () => $this->hasPermission($server, $permission));
    }

    /**
     * Laravel's policies strictly check for the existence of a real method,
     * this checks if the ability is one of our permissions and then checks if the user can do it or not
     * Otherwise it calls the Authorizable trait's parent method
     *
     * @param  iterable<string|BackedEnum>|BackedEnum|string  $abilities
     * @param  array<mixed>|mixed  $arguments
     */
    public function can($abilities, mixed $arguments = []): bool
    {
        if ($arguments instanceof Server) {
            if ($abilities instanceof SubuserPermission || Subuser::doesPermissionExist($abilities)) {
                return $this->checkPermission($arguments, $abilities);
            }
        }

        return $this->canned($abilities, $arguments);
    }

    public function isLastRootAdmin(): bool
    {
        $rootAdmins = User::all()->filter(fn ($user) => $user->isRootAdmin());

        return once(fn () => $rootAdmins->count() === 1 && $rootAdmins->first()->is($this));
    }

    public function isRootAdmin(): bool
    {
        return $this->hasRole(Role::ROOT_ADMIN);
    }

    public function isAdmin(): bool
    {
        return $this->isRootAdmin() || ($this->roles->isNotEmpty() && $this->getAllPermissions()->count() >= 1);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->isRootAdmin()) {
            return true;
        }

        if ($panel->getId() === 'admin') {
            return $this->isAdmin();
        }

        return true;
    }

    public function getFilamentName(): string
    {
        return $this->username;
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return App::call(fn (AvatarService $service) => $service->getAvatarUrl($this));
    }

    /**
     * Whether someone holding exactly these roles would have no more access than this user.
     * Check the complete set of roles, since a missing role can lift a node limit.
     *
     * @param  Collection<int, Role>  $roles
     */
    public function canGrantRoles(Collection $roles): bool
    {
        if ($this->isRootAdmin()) {
            return true;
        }

        if (!$this->holdsPermissionsOf($roles)) {
            return false;
        }

        // Roles without any permission give no access to nodes either
        return static::permissionNamesOf($roles)->isEmpty() || $this->coversNodesOf($roles);
    }

    /**
     * Whether the user has every permission the given roles have.
     *
     * @param  Collection<int, Role>  $roles
     */
    public function holdsPermissionsOf(Collection $roles): bool
    {
        if ($this->isRootAdmin()) {
            return true;
        }

        // The root admin role has no permissions of its own, it skips the checks
        if ($roles->contains(fn (Role $role) => $role->isRootAdmin())) {
            return false;
        }

        return static::permissionNamesOf($roles)->diff($this->getAllPermissions()->pluck('name'))->isEmpty();
    }

    /** @param  Collection<int, Role>  $roles */
    protected function coversNodesOf(Collection $roles): bool
    {
        if (!$this->isNodeRestricted()) {
            return true;
        }

        $nodeIds = $this->restrictedNodeIds($roles);

        return $nodeIds !== null && array_diff($nodeIds, $this->restrictedNodeIds() ?? []) === [];
    }

    /**
     * Read from the permission cache, so checking a list of users doesn't query or load relations for each.
     *
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, string>
     */
    protected static function permissionNamesOf(Collection $roles): Collection
    {
        $roleIds = $roles->pluck('id');

        return App::make(PermissionRegistrar::class)->getPermissions()
            ->filter(fn (Model $permission) => $permission->getRelationValue('roles')->pluck('id')->intersect($roleIds)->isNotEmpty())
            ->pluck('name')
            ->values()
            ->toBase();
    }

    public function canTarget(Model $model): bool
    {
        // Root admins can target everyone and everything
        if ($this->isRootAdmin()) {
            return true;
        }

        // Make sure normal admins can't target root admins or anyone else with more access than themselves
        if ($model instanceof User) {
            return $this->canGrantRoles($model->roles);
        }

        // A role can be assigned to anyone later, so its node limit counts even while it has no permissions
        if ($model instanceof Role) {
            $roles = collect([$model]);

            return $this->holdsPermissionsOf($roles) && $this->coversNodesOf($roles);
        }

        // Make sure the user can only target accessible nodes
        if ($model instanceof Node) {
            $nodeIds = $this->restrictedNodeIds();

            return $nodeIds === null || in_array($model->id, $nodeIds);
        }

        return false;
    }

    public function getTenants(Panel $panel): array|Collection
    {
        // The tenant switcher reads each server's egg icon.
        return $this->accessibleServers()->with('egg')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        if ($tenant instanceof Server) {
            if ($this->canned('view', $tenant) || $tenant->owner_id === $this->id) {
                return true;
            }

            $subuser = $tenant->subusers->where('user_id', $this->id)->first();

            return $subuser !== null;
        }

        return false;
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->mfa_app_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        $this->update(['mfa_app_secret' => $secret]);
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return array<string>|null
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->mfa_app_recovery_codes;
    }

    /**
     * @param  array<string>|null  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        $this->update(['mfa_app_recovery_codes' => $codes]);
    }

    public function hasEmailAuthentication(): bool
    {
        return $this->mfa_email_enabled;
    }

    public function toggleEmailAuthentication(bool $condition): void
    {
        $this->update(['mfa_email_enabled' => $condition]);
    }

    public function getPasskeyDisplayName(): string
    {
        return $this->username ?? $this->email;
    }

    public function getPasskeyUsername(): string
    {
        return $this->email;
    }
}
