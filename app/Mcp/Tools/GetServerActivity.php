<?php

namespace App\Mcp\Tools;

use App\Enums\SubuserPermission;
use App\Mcp\Tools\Concerns\ResolvesServers;
use App\Models\ActivityLog;
use App\Models\ActivityLogSubject;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Recent activity of a server (who did what and when), newest first, as shown on the server activity page. Needs the activity permission.')]
class GetServerActivity extends Tool
{
    use ResolvesServers;

    protected string $name = 'get_server_activity';

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'server' => ['required', 'string'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'event' => ['nullable', 'string', 'max:191'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $server = $this->resolveServer($request, $user, SubuserPermission::ActivityRead);

        // The same entries as the client API activity endpoint.
        $logs = ActivityLog::whereIn('activity_logs.id', ActivityLogSubject::select('activity_log_id')->where('subject_id', $server->id)->where('subject_type', $server->getMorphClass()))
            ->visibleEvents()
            ->when(config('activity.hide_admin_activity'), fn (Builder $builder) => $builder->hideAdminActivity($server))
            ->when(!empty($validated['event']), fn (Builder $builder) => $builder->where('event', 'like', str_replace(['%', '_'], ['\%', '\_'], $validated['event']) . '%'))
            ->with('actor')
            ->orderByDesc('timestamp')
            ->limit($validated['limit'] ?? 25)
            ->get();

        return Response::json([
            'server' => $server->name,
            'entries' => $logs->map(fn (ActivityLog $log) => [
                'event' => $log->event,
                'description' => strip_tags($log->getLabel()),
                'actor' => $log->actor instanceof User ? $log->actor->username : null,
                'via_api' => $log->api_key_id !== null,
                'via_mcp' => $log->isViaMcp(),
                'ip' => $log->actor?->is($user) || $user->can('seeIps activityLog') ? $log->ip : null,
                'timestamp' => $log->timestamp->toAtomString(),
            ])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'server' => $schema->string()->description('Server id from list_servers (short id or uuid).')->required(),
            'limit' => $schema->integer()->description('Number of entries, 1-100. Default 25.'),
            'event' => $schema->string()->description('Optional event prefix, e.g. "server:power" or "server:file".'),
        ];
    }
}
