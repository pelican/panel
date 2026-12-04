<?php

namespace App\Livewire;

use App\Filament\Server\Pages\Console;
use App\Models\Server;
use Filament\Support\Facades\FilamentView;
use Illuminate\View\View;
use Livewire\Component;

class ServerEntry extends Component
{
    public Server $server;

    /**
     * The snapshot only holds the server id and access can be taken away while the dashboard is open, so it is checked
     * on every render. Livewire skips the lifecycle hooks for a card that was not lazy loaded yet, but never the render.
     */
    public function render(): View|string
    {
        if (!user()?->accessibleServers()->whereKey($this->server->id)->exists()) {
            // Without wire:poll the card stops refreshing, and unlike abort() this keeps the other cards in the same request working.
            return '<div></div>';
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
