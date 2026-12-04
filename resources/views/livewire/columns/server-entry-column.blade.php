@php
    /** @var \App\Models\Server $server */
    $server = $getRecord();
    $records = $getLivewire()->getTableRecords();
    $sharesNode = collect($records instanceof \Illuminate\Support\Collection ? $records : $records->items())
        ->where('node_id', $server->node_id)
        ->count() > 1;
@endphp

<div class="w-full">
    {{-- Bundled: all cards load in one request, so they can share one daemon request per node. --}}
    @livewire('server-entry', ['server' => $server, 'sharesNode' => $sharesNode, 'lazy.bundle' => true], key($server->id))
</div>
