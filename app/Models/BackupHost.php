<?php

namespace App\Models;

use App\Contracts\Validatable;
use App\Traits\HasValidation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $schema
 * @property array<string, mixed> $configuration
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property Collection|Node[] $nodes
 * @property int|null $nodes_count
 * @property Collection|Backup[] $backups
 * @property int|null $backups_count
 *
 * @method static Builder<static>|BackupHost accessibleBy(?User $user)
 */
class BackupHost extends Model implements Validatable
{
    use HasFactory;
    use HasValidation;

    public const RESOURCE_NAME = 'backup_host';

    protected $fillable = [
        'name',
        'schema',
        'configuration',
    ];

    /** @var array<array-key, string[]> */
    public static array $validationRules = [
        'name' => ['required', 'string', 'max:255'],
        'schema' => ['required', 'string', 'max:255'],
        'configuration' => ['nullable', 'array'],
    ];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
        ];
    }

    public function nodes(): BelongsToMany
    {
        return $this->belongsToMany(Node::class);
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * Backup hosts the user may see, like BackupHostPolicy. A node-restricted user
     * sees the hosts whose nodes are all accessible to them, and the global hosts
     * (without nodes) only when one of their nodes has no host of its own and so
     * backs up to a global host.
     *
     * @param  Builder<BackupHost>  $query
     * @return Builder<BackupHost>
     */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        if ($user && !$user->isNodeRestricted()) {
            return $query;
        }

        $nodes = $user ? $user->accessibleNodes()->pluck('id')->all() : [];

        return $query->where(function (Builder $query) use ($user, $nodes) {
            $query->whereHas('nodes')
                ->whereDoesntHave('nodes', fn (Builder $query) => $query->whereNotIn('nodes.id', $nodes));

            if ($user && static::globalAppliesTo($user)) {
                $query->orDoesntHave('nodes');
            }
        });
    }

    /**
     * Whether a global host (without nodes) serves any node the user can access:
     * a node backs up to a global host when it has no host of its own.
     */
    public static function globalAppliesTo(User $user): bool
    {
        return $user->accessibleNodes()->doesntHave('backupHosts')->exists();
    }
}
