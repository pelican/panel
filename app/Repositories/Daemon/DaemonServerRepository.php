<?php

namespace App\Repositories\Daemon;

use App\Enums\ContainerStatus;
use App\Enums\HttpStatusCode;
use App\Facades\Activity;
use Exception;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

class DaemonServerRepository extends DaemonRepository
{
    /**
     * Returns details about a server from the Daemon instance.
     *
     * @return array<string, mixed>
     */
    public function getDetails(int $timeout = 1): array
    {
        return $this->getDetailsIfAnswered($timeout) ?? ['state' => ContainerStatus::Missing->value];
    }

    /**
     * Like getDetails(), but returns null when the daemon didn't answer, so callers can tell a daemon
     * that is down apart from a server it doesn't have.
     *
     * @return array<string, mixed>|null
     */
    public function getDetailsIfAnswered(int $timeout = 1): ?array
    {
        try {
            return $this->getHttpClient()->connectTimeout($timeout)->timeout($timeout)->get("/api/servers/{$this->server->uuid}")->throw()->json();
        } catch (RequestException $exception) {
            $cfId = $exception->response->header('Cf-Ray');
            $cfCache = $exception->response->header('Cf-Cache-Status');
            $code = HttpStatusCode::tryFrom($exception->getCode());

            $requestFromCloudflare = !empty($cfId);
            $requestCachedFromCloudflare = !empty($cfCache);
            $requestBadGateway = $code === HttpStatusCode::BadGateway;

            if ($requestBadGateway && $requestFromCloudflare && !$requestCachedFromCloudflare) {
                Notification::make()
                    ->title(trans('admin/node.cloudflare_issue.title'))
                    ->body(trans('admin/node.cloudflare_issue.body'))
                    ->danger()
                    ->send();
            }

            // The daemon answered, it just doesn't have the server.
            if ($exception->response->notFound()) {
                return ['state' => ContainerStatus::Missing->value];
            }
        } catch (Exception $exception) {
            report($exception);
        }

        return null;
    }

    /**
     * Returns the state of the server, or null if the daemon couldn't say. Unlike getDetails(), this
     * tells a server that isn't on the daemon (Missing) apart from a daemon that isn't answering.
     */
    public function getState(int $timeout = 1): ?ContainerStatus
    {
        try {
            $response = $this->getHttpClient()->connectTimeout($timeout)->timeout($timeout)->get("/api/servers/{$this->server->uuid}");
        } catch (RequestException $exception) {
            return $exception->response->notFound() ? ContainerStatus::Missing : null;
        } catch (ConnectionException) {
            return null;
        }

        return ContainerStatus::tryFrom($response->json('state') ?? '');
    }

    /**
     * Returns the state and utilization of every server on the node in one request, keyed by uuid.
     * Null when the daemon didn't answer with a server list, so callers can tell that apart from a
     * node without servers.
     *
     * @return array<string, array{state: ContainerStatus, utilization: array<string, mixed>}>|null
     */
    public function getAllDetails(int $timeout = 5, ?int $connectTimeout = null): ?array
    {
        try {
            $servers = $this->getHttpClient()->connectTimeout($connectTimeout ?? $timeout)->timeout($timeout)->get('/api/servers')->throw()->json();
        } catch (Exception $exception) {
            report($exception);

            return null;
        }

        if (!is_array($servers) || !array_is_list($servers)) {
            return null;
        }

        return collect($servers)
            ->filter(fn ($server): bool => isset($server['configuration']['uuid']))
            ->mapWithKeys(fn (array $server): array => [$server['configuration']['uuid'] => [
                'state' => ContainerStatus::tryFrom($server['state'] ?? '') ?? ContainerStatus::Missing,
                'utilization' => $server['utilization'] ?? [],
            ]])
            ->all();
    }

    /**
     * Returns the state of all servers on the node in one request. Empty if the daemon can't be reached.
     *
     * @return array<string, ContainerStatus> keyed by server uuid
     */
    public function getStates(int $timeout = 5): array
    {
        return array_map(fn (array $server) => $server['state'], $this->getAllDetails($timeout) ?? []);
    }

    /**
     * Creates a new server on the daemon.
     *
     * @throws ConnectionException
     */
    public function create(bool $startOnCompletion = true): void
    {
        $this->getHttpClient()->post('/api/servers', [
            'uuid' => $this->server->uuid,
            'start_on_completion' => $startOnCompletion,
        ]);
    }

    /**
     * Triggers a server sync on daemon.
     *
     * @throws ConnectionException
     */
    public function sync(): void
    {
        $this->getHttpClient()->post("/api/servers/{$this->server->uuid}/sync");
    }

    /**
     * Delete a server from the daemon, forcibly if passed.
     *
     * @throws ConnectionException
     */
    public function delete(bool $keepBackups = false): void
    {
        $this->getHttpClient()->delete("/api/servers/{$this->server->uuid}" . ($keepBackups ? '?keep_backups=1' : ''));
    }

    /**
     * Reinstall a server on the daemon.
     *
     * @throws ConnectionException
     */
    public function reinstall(): void
    {
        $this->getHttpClient()->post("/api/servers/{$this->server->uuid}/reinstall");
    }

    /**
     * Requests the daemon to create a full archive of the server. Once the daemon is finished
     * they will send a POST request to "/api/remote/servers/{uuid}/archive" with a boolean.
     *
     * @throws ConnectionException
     */
    public function requestArchive(): void
    {
        $this->getHttpClient()->post("/api/servers/{$this->server->uuid}/archive");
    }

    /**
     * Cancels a server transfer.
     *
     * @throws ConnectionException
     */
    public function cancelTransfer(): void
    {
        $transfer = $this->server->transfer;
        if (!$transfer) {
            return;
        }

        // Source node
        $this->setNode($transfer->oldNode);

        $this->getHttpClient()->delete("/api/servers/{$this->server->uuid}/transfer");

        // Destination node
        $this->setNode($transfer->newNode);

        $this->getHttpClient()->delete("/api/transfers/{$this->server->uuid}");
    }

    /**
     * Revokes a single user's JTI by using their ID. This is simply a helper function to
     * make it easier to revoke tokens on the fly. This ensures that the JTI key is formatted
     * correctly and avoids any costly mistakes in the codebase.
     *
     * @deprecated
     * @see self::deauthorize()
     *
     * @throws ConnectionException
     */
    public function revokeUserJTI(int $id): void
    {
        $this->getHttpClient()
            ->post("/api/servers/{$this->server->uuid}/ws/deny", [
                'jtis' => [md5($id . $this->server->uuid)],
            ]);
    }

    /**
     * Deauthorizes a user (disconnects websockets and SFTP) on the Wings instance for the server (or all servers of a node).
     *
     * @throws ConnectionException
     */
    public function deauthorize(string $user): void
    {
        $this->getHttpClient()->post('/api/deauthorize-user', [
            'user' => $user,
            'servers' => isset($this->server) ? [$this->server->uuid] : [],
        ]);
    }

    public function getInstallLogs(): string
    {
        return $this->getHttpClient()
            ->get("/api/servers/{$this->server->uuid}/install-logs")
            ->throw()
            ->json('data');
    }

    /**
     * Sends a power action to the server instance.
     *
     * @throws ConnectionException
     */
    public function power(string $action): Response
    {
        $response = $this->getHttpClient()->post("/api/servers/{$this->server->uuid}/power",
            ['action' => $action],
        );

        Activity::event(strtolower("server:power.$action"))->subject($this->server)->log();

        return $response;
    }
}
