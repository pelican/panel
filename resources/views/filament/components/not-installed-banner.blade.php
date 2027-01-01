<x-filament::callout
    icon="tabler-alert-triangle"
    color="danger"
    class="mt-3"
>
    <x-slot name="heading">
        {{ trans('installer.not_installed_banner.title') }}
    </x-slot>

    <x-slot name="description">
        {{ trans('installer.not_installed_banner.body') }}
    </x-slot>
</x-filament::callout>
