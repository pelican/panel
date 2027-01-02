<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\GetServer;
use App\Mcp\Tools\GetServerActivity;
use App\Mcp\Tools\GetServerResources;
use App\Mcp\Tools\ListServers;
use App\Mcp\Tools\Whoami;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('Pelican Panel')]
#[Instructions('Manage the game servers of this Pelican panel. Every tool acts as the user who owns the API key and can only do what that user can do in the panel. Use list_servers first: its "id" field is the "server" argument of the other tools.')]
class PelicanServer extends Server
{
    /**
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = [
        Whoami::class,
        ListServers::class,
        GetServer::class,
        GetServerResources::class,
        GetServerActivity::class,
    ];

    /**
     * Tools added by plugins.
     *
     * @var array<int, class-string<Tool>>
     */
    protected static array $customTools = [];

    /**
     * Lets a plugin offer its own tools, e.g. in the boot() method of its service provider.
     * The tools extend Laravel\Mcp\Server\Tool and must check the user's permissions themselves.
     *
     * @param  class-string<Tool>  ...$tools
     */
    public static function registerTools(string ...$tools): void
    {
        static::$customTools = array_values(array_unique([...static::$customTools, ...$tools]));
    }

    /**
     * @return array<int, class-string<Tool>>
     */
    public static function getCustomTools(): array
    {
        return static::$customTools;
    }

    protected function boot(): void
    {
        $this->tools = array_values(array_unique([...$this->tools, ...static::$customTools]));
    }
}
