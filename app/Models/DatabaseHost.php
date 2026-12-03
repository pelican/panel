<?php

namespace App\Models;

use App\Contracts\LimitedToNodes;
use App\Contracts\Validatable;
use App\Traits\HasValidation;
use App\Traits\LimitsToNodes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 * @property string $host
 * @property int $port
 * @property string $username
 * @property string $password
 * @property int|null $max_databases
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, Database> $databases
 * @property-read int|null $databases_count
 * @property-read Collection<int, Node> $nodes
 * @property-read int|null $nodes_count
 *
 * @method static \Database\Factories\DatabaseHostFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereHost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereMaxDatabases($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost wherePort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost whereUsername($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|DatabaseHost accessibleBy(?User $user)
 */
class DatabaseHost extends Model implements LimitedToNodes, Validatable
{
    use HasFactory;
    use HasValidation;
    use LimitsToNodes;

    /**
     * The resource name for this model when it is transformed into an
     * API representation using fractal. Also used as name for api key permissions.
     */
    public const RESOURCE_NAME = 'database_host';

    /**
     * The attributes excluded from the model's JSON form.
     */
    protected $hidden = ['password'];

    /**
     * Fields that are mass assignable.
     */
    protected $fillable = [
        'name', 'host', 'port', 'username', 'password', 'max_databases',
    ];

    /** @var array<array-key, string[]> */
    public static array $validationRules = [
        'name' => ['required', 'string', 'max:255'],
        'host' => ['required', 'string'],
        'port' => ['required', 'numeric', 'between:1,65535'],
        'username' => ['required', 'string', 'max:32'],
        'password' => ['nullable', 'string'],
        'node_ids' => ['nullable', 'array'],
        'node_ids.*' => ['required', 'integer', 'exists:nodes,id'],
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'max_databases' => 'integer',
            'password' => 'encrypted',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function nodes(): BelongsToMany
    {
        return $this->belongsToMany(Node::class);
    }

    /**
     * Gets the databases associated with this host.
     */
    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    /**
     * Determines if this host has reached its database limit and cannot take another database.
     */
    public function isFull(): bool
    {
        return !is_null($this->max_databases) && $this->databases()->count() >= $this->max_databases;
    }
  
    /**
     * Database hosts without nodes are only used when random hosts are allowed.
     */
    public static function globalAppliesTo(User $user): bool
    {
        return static::everyRecordAppliesTo($user);
    }

    /**
     * When random hosts are allowed, a server on a node without a host of its own may get
     * a database on any host, see DeployServerDatabaseService.
     */
    public static function everyRecordAppliesTo(User $user): bool
    {
        return (bool) config('panel.client_features.databases.allow_random');
    }

    public function buildConnection(string $database = 'mysql', string $charset = 'utf8', string $collation = 'utf8_unicode_ci'): Connection
    {
        /** @var Connection $connection */
        $connection = DB::build([
            'driver' => 'mysql',
            'host' => $this->host,
            'port' => $this->port,
            'database' => $database,
            'username' => $this->username,
            'password' => $this->password,
            'charset' => $charset,
            'collation' => $collation,
        ]);

        return $connection;
    }
}
