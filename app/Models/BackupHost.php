<?php

namespace App\Models;

use App\Contracts\LimitedToNodes;
use App\Contracts\Validatable;
use App\Traits\HasValidation;
use App\Traits\LimitsToNodes;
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
class BackupHost extends Model implements LimitedToNodes, Validatable
{
    use HasFactory;
    use HasValidation;
    use LimitsToNodes;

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
     * Whether a global host (without nodes) serves any node the user can access:
     * a node backs up to a global host when it has no host of its own.
     */
    public static function globalAppliesTo(User $user): bool
    {
        return $user->accessibleNodes()->doesntHave('backupHosts')->exists();
    }
}
