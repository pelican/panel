<?php

namespace App\Filament\Components\Actions;

use Filament\Forms\Components\TextInput\Actions\CopyAction as Action;
use Illuminate\Support\Js;

class CopyAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->hiddenLabel();

        $this->alpineClickHandler(function (mixed $state): string {
            $copyableState = Js::from($state);
            $copyMessageJs = Js::from($this->getCopyMessage($state));
            $copyMessageDurationJs = Js::from($this->getCopyMessageDuration($state));

            return <<<JS
                window.navigator.clipboard.writeText({$copyableState})
                \$tooltip({$copyMessageJs}, {
                    theme: \$store.theme,
                    timeout: {$copyMessageDurationJs},
                })
                JS;
        });
    }
}
