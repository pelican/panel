<?php

namespace App\Livewire;

use App\Filament\Server\Pages\Console;
use App\Models\Server;
use Filament\Support\Facades\FilamentView;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ServerEntry extends Component
{
    public Server $server;

    /** Whether the page shows other servers on this server's node. */
    #[Locked]
    public bool $sharesNode = false;

    /**
     * The snapshot only holds the server id and access can be taken away while the dashboard is open, so it is checked
     * on every render. Livewire skips the lifecycle hooks for a card that was not lazy loaded yet, but never the render.
     */
    public function render(): View|string
    {
        if (!user()?->accessibleServers()->whereKey($this->server->id)->exists()) {
            // Without wire:poll the card stops refreshing, and unlike abort() this keeps the other cards in the same request working.
            // The attribute lets the dashboard grid hide the card's cell too, see resources/css/app.css.
            return '<div data-inaccessible-server></div>';
        }

        // Cards load and poll together, so the first card on a node asks it about all its servers
        // once, and the others read their status and usage from that instead of a request each.
        if ($this->sharesNode) {
            Server::preloadNodeDaemonDetails($this->server->node, [$this->server->uuid]);
        }

        return view('livewire.server-entry', ['component' => $this]);
    }

    public function placeholder(): View
    {
        return view('livewire.server-entry-placeholder', ['server' => $this->server, 'component' => $this]);
    }

    public function redirectUrl(?bool $shouldOpenUrlInNewTab = false): string
    {
        $url = Console::getUrl(panel: 'server', tenant: $this->server);
        $target = $shouldOpenUrlInNewTab ? '_blank' : '_self';

        if (!$shouldOpenUrlInNewTab && FilamentView::hasSpaMode($url)) {
            return sprintf("Livewire.navigate('%s')", $url);
        }

        return sprintf("window.open('%s', '%s')", $url, $target);
    }
}
