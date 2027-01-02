<?php

namespace App\Services\Activity;

use Illuminate\Database\Eloquent\Model;

class ActivityLogTargetableService
{
    protected ?Model $actor = null;

    protected ?Model $subject = null;

    protected ?int $apiKeyId = null;

    protected ?string $via = null;

    public function setActor(Model $actor): void
    {
        $this->actor = $actor;
    }

    public function setSubject(Model $subject): void
    {
        $this->subject = $subject;
    }

    public function setApiKeyId(?int $apiKeyId): void
    {
        $this->apiKeyId = $apiKeyId;
    }

    /**
     * Marks the activity logged during this request as coming through another channel, e.g. "mcp"
     * for actions an AI assistant takes through the MCP endpoint.
     */
    public function setVia(?string $via): void
    {
        $this->via = $via;
    }

    public function via(): ?string
    {
        return $this->via;
    }

    public function actor(): ?Model
    {
        return $this->actor;
    }

    public function subject(): ?Model
    {
        return $this->subject;
    }

    public function apiKeyId(): ?int
    {
        return $this->apiKeyId;
    }

    public function reset(): void
    {
        $this->actor = null;
        $this->subject = null;
        $this->apiKeyId = null;
        $this->via = null;
    }
}
