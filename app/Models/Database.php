<?php

namespace App\Models;

use App\Contracts\Validatable;
use App\Exceptions\Service\Database\DatabaseNameTooLongException;
use App\Traits\HasValidation;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * @property int $id
 * @property int $server_id
 * @property int $database_host_id
 * @property string $database
 * @property string $username
 * @property string $remote
 * @property string $password
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $max_connections
 * @property-read DatabaseHost $host
 * @property-read string $jdbc
 * @property-read Server $server
 *
 * @method static \Database\Factories\DatabaseFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereDatabase($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereDatabaseHostId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereMaxConnections($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereRemote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereServerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database whereUsername($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Database accessibleBy(?User $user)
 */
class Database extends Model implements Validatable
{
    use HasFactory;
    use HasValidation;

    /**
     * The resource name for this model when it is transformed into an
     * API representation using fractal. Also used as name for api key permissions.
     */
    public const RESOURCE_NAME = 'server_database';

    /**
     * MySQL and MariaDB store grant database names in a 64 character column.
     */
    public const MAX_GRANT_PATTERN_LENGTH = 64;

    /**
     * The attributes excluded from the model's JSON form.
     */
    protected $hidden = ['password'];

    /**
     * Fields that are mass assignable.
     */
    protected $fillable = [
        'server_id', 'database_host_id', 'database', 'username', 'password', 'remote', 'max_connections',
    ];

    /** @var array<array-key, string[]> */
    public static array $validationRules = [
        'server_id' => ['required', 'numeric', 'exists:servers,id'],
        'database_host_id' => ['required', 'exists:database_hosts,id'],
        'database' => ['required', 'string', 'alpha_dash', 'between:3,48'],
        'username' => ['string', 'alpha_dash', 'between:3,100'],
        'max_connections' => ['nullable', 'integer'],
        'remote' => ['required', 'string', 'regex:/^[\w\-\/.%:]+$/'],
        'password' => ['string'],
    ];

    protected function casts(): array
    {
        return [
            'server_id' => 'integer',
            'database_host_id' => 'integer',
            'max_connections' => 'integer',
            'password' => 'encrypted',
        ];
    }

    /**
     * Gets the host database server associated with a database.
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(DatabaseHost::class, 'database_host_id');
    }

    /**
     * Databases of servers on the nodes the user can access. A database host can hold
     * the databases of servers on other nodes.
     *
     * @param  Builder<Database>  $query
     * @return Builder<Database>
     */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        if ($user && !$user->isNodeRestricted()) {
            return $query;
        }

        $nodes = $user ? $user->accessibleNodes()->pluck('id')->all() : [];

        return $query->whereHas('server', fn (Builder $query) => $query->whereIn('node_id', $nodes));
    }

    /**
     * Gets the server associated with a database.
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function address(): string
    {
        return $this->host->name . ':' . $this->host->port;
    }

    protected function jdbc(): Attribute
    {
        return Attribute::make(
            get: fn (): string => 'jdbc:mysql://' . $this->username . ':' . urlencode($this->password) . '@' . $this->address() . '/' . $this->database,
        );
    }

    /**
     * @throws PDOException
     *
     * Run the provided statement against the database on a given connection.
     */
    private function run(string $statement, ?Connection $connection = null): void
    {
        ($connection ?? $this->host->buildConnection())->statement($statement);
    }

    /**
     * Quotes a database, user or host name for use in a statement. Statements that manage
     * databases and users cannot take bound parameters, so the names are written into them.
     */
    private static function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Refuses a database, user or host name the model's rules do not allow before it is
     * used to create anything on the host. Model validation does not run on save, and
     * not every caller validates its input.
     *
     * @throws ValidationException
     */
    public function ensureValidNames(): void
    {
        $fields = ['database', 'username', 'remote'];

        Validator::make(
            Arr::only($this->getAttributes(), $fields),
            Arr::only(static::getRules(), $fields),
        )->validate();
    }

    /**
     * @throws PDOException
     *
     * Create a new database on a given connection.
     */
    public function createDatabase(): self
    {
        $this->ensureValidNames();

        $this->run('CREATE DATABASE IF NOT EXISTS ' . self::quoteIdentifier($this->database));

        return $this;
    }

    /**
     * @throws PDOException
     *
     * Create a new database user on a given connection.
     */
    public function createUser(): self
    {
        $this->ensureValidNames();

        $connection = $this->host->buildConnection();
        $command = sprintf(
            'CREATE USER %s@%s IDENTIFIED BY %s',
            self::quoteIdentifier($this->username),
            self::quoteIdentifier($this->remote),
            $connection->escape($this->password),
        );

        if (!empty($this->max_connections)) {
            $command .= ' WITH MAX_USER_CONNECTIONS ' . (int) $this->max_connections;
        }

        $this->run($command, $connection);

        return $this;
    }

    /**
     * @throws PDOException
     *
     * Give a specific user access to a given database.
     */
    public function assignUserToDatabase(): self
    {
        $this->ensureValidNames();

        $this->run(sprintf(
            'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, REFERENCES, INDEX, LOCK TABLES, CREATE ROUTINE, ALTER ROUTINE, EXECUTE, CREATE TEMPORARY TABLES, CREATE VIEW, SHOW VIEW, EVENT, TRIGGER ON %s.* TO %s@%s',
            self::quoteIdentifier($this->grantPattern()),
            self::quoteIdentifier($this->username),
            self::quoteIdentifier($this->remote)
        ));

        return $this;
    }

    /**
     * @throws PDOException
     *
     * Remove a grant issued on the unescaped database name by older versions of the panel,
     * which acted as a wildcard pattern. Missing grants are ignored. Issue the escaped grant first:
     * REVOKE commits implicitly, so revoking first could leave the user without any access.
     */
    public function revokeLegacyGrant(): self
    {
        // The pattern is unchanged when partial_revokes is enabled, so the "legacy" grant is the current one.
        if ($this->grantPattern() === $this->database) {
            return $this;
        }

        try {
            $this->run(sprintf('REVOKE ALL PRIVILEGES ON %s.* FROM %s@%s', self::quoteIdentifier($this->database), self::quoteIdentifier($this->username), self::quoteIdentifier($this->remote)));
        } catch (QueryException $exception) {
            // 1141: there is no such grant defined for the user.
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1141) {
                throw $exception;
            }
        }

        return $this;
    }

    /**
     * In a database-level GRANT, MySQL and MariaDB treat "_" and "%" in the database name as
     * wildcards. Every server database name contains "_" (s{id}_{name}) and users may add more,
     * so the raw name would also match other servers' databases on the same host. MySQL with
     * partial_revokes enabled treats the name literally, so escaping would break the grant there.
     *
     * @throws DatabaseNameTooLongException when the escaped name exceeds MySQL's 64 character limit
     */
    public function grantPattern(): string
    {
        $variable = $this->host->buildConnection()->select("SHOW GLOBAL VARIABLES LIKE 'partial_revokes'")[0] ?? null;

        if (strtoupper((string) ($variable->Value ?? '')) === 'ON') {
            return $this->database;
        }

        $pattern = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $this->database);

        // Never fall back to the unescaped name here, it would reintroduce the wildcard match.
        throw_if(mb_strlen($pattern) > self::MAX_GRANT_PATTERN_LENGTH, new DatabaseNameTooLongException());

        return $pattern;
    }

    /**
     * @throws PDOException
     *
     * Flush the privileges for a given connection.
     */
    public function flushPrivileges(): self
    {
        $this->run('FLUSH PRIVILEGES');

        return $this;
    }

    /**
     * @throws PDOException
     *
     * Drop a given database on a specific connection.
     */
    public function dropDatabase(): self
    {
        $this->run('DROP DATABASE IF EXISTS ' . self::quoteIdentifier($this->database));

        return $this;
    }

    /**
     * @throws PDOException
     *
     * Drop a given user on a specific connection.
     */
    public function dropUser(): self
    {
        $this->run(sprintf('DROP USER IF EXISTS %s@%s', self::quoteIdentifier($this->username), self::quoteIdentifier($this->remote)));

        return $this;
    }
}
