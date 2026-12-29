<?php

namespace App\Filament\Components\Actions;

use App\Enums\TablerIcon;
use App\Models\Traits\HasIcon;
use App\Services\Helpers\ExternalUrlFetcher;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class UploadIcon extends Action
{
    /** The largest icon that is downloaded from a link, the same as an uploaded one. */
    public const MAX_ICON_BYTES = 256 * 1024;

    /** @var string[] */
    protected ?array $iconFormats = null;

    public static function getDefaultName(): ?string
    {
        return 'upload_icon';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->hiddenLabel();

        $this->tooltip(trans('admin/egg.import.import_icon'));

        $this->icon(TablerIcon::PhotoUp);

        $this->modal();

        $this->modalHeading('');

        $this->modalSubmitActionLabel(trans('admin/egg.import.import_icon'));

        $this->schema([
            Tabs::make()
                ->contained(false)
                ->tabs([
                    Tab::make(trans('admin/egg.import.url'))
                        ->schema([
                            TextInput::make('icon_url')
                                ->label(trans('admin/egg.import.icon_url'))
                                ->reactive()
                                ->autocomplete(false)
                                ->debounce(500)
                                ->afterStateUpdated(function ($state, Set $set, ExternalUrlFetcher $fetcher) {
                                    if (!$state) {
                                        $set('icon_url_error', null);

                                        return;
                                    }

                                    try {
                                        $this->validateIconUrl($state, $fetcher);

                                        $set('icon_url_error', null);
                                    } catch (Exception $exception) {
                                        $set('icon_url_error', $exception->getMessage());
                                    }
                                }),
                            TextEntry::make('icon_url_error')
                                ->hiddenLabel()
                                ->visible(fn (Get $get): bool => $get('icon_url_error') !== null)
                                ->afterStateHydrated(fn (Get $get) => $get('icon_url_error')),
                            Image::make(fn (Get $get) => $get('icon_url'), '')
                                ->imageSize(150)
                                ->visible(fn (Get $get): bool => $get('icon_url') && !$get('icon_url_error'))
                                ->alignCenter(),
                        ]),
                    Tab::make(trans('admin/egg.import.file'))
                        ->schema([
                            FileUpload::make('icon')
                                ->hiddenLabel()
                                ->previewable()
                                ->openable(false)
                                ->downloadable(false)
                                ->maxSize(256)
                                ->maxFiles(1)
                                ->columnSpanFull()
                                ->alignCenter()
                                ->imageEditor()
                                ->image()
                                ->acceptedFileTypes(fn (): array => $this->getIconFormats())
                                ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file, $record) => $record->writeIcon($file->getClientOriginalExtension(), $file->getContent())),
                        ]),
                ]),
        ]);

        $this->action(function (array $data, $record, ExternalUrlFetcher $fetcher) {
            if (!empty($data['icon_url'])) {
                $this->validateIconUrl($data['icon_url'], $fetcher);

                // One byte past the limit tells an icon that is too large from one that fits.
                $content = $fetcher->fetch($data['icon_url'], self::MAX_ICON_BYTES + 1, deadline: 5);

                throw_if($content === null || strlen($content) > self::MAX_ICON_BYTES, new Exception(trans('admin/egg.import.invalid_url')));

                // Icons are public, so only store what is an image, with the extension of
                // the format it is in rather than the one the link names.
                $extension = $this->detectIconExtension($content);

                throw_if($extension === null, new Exception(trans('admin/egg.import.invalid_url')));

                $record->writeIcon($extension, $content);

                Notification::make()
                    ->title(trans('admin/egg.import.icon_updated'))
                    ->success()
                    ->send();
            } elseif (!empty($data['icon'])) {
                Notification::make()
                    ->title(trans('admin/egg.import.icon_updated'))
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title(trans('admin/egg.import.no_icon'))
                    ->warning()
                    ->send();
            }
        });
    }

    protected function validateIconUrl(string $url, ExternalUrlFetcher $fetcher): void
    {
        throw_unless(in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true), new Exception(trans('admin/egg.import.invalid_url')));

        throw_unless(filter_var($url, FILTER_VALIDATE_URL), new Exception(trans('admin/egg.import.invalid_url')));

        throw_unless($fetcher->isPublicUrl($url), new Exception(trans('admin/egg.import.no_local_ip')));
    }

    /**
     * The extension of an image in one of the allowed icon formats, or null when
     * the content is not one.
     */
    protected function detectIconExtension(string $content): ?string
    {
        $info = @getimagesizefromstring($content);
        $mime = is_array($info) ? $info['mime'] : null;
        if (!is_string($mime) || !in_array($mime, $this->getIconFormats(), true)) {
            return null;
        }

        $extension = array_search($mime, HasIcon::$iconFormats, true);

        return is_string($extension) ? $extension : null;
    }

    /** @param string[] $iconFormats */
    public function iconFormats(?array $iconFormats): static
    {
        $this->iconFormats = $iconFormats;

        return $this;
    }

    /** @return string[] */
    public function getIconFormats(): array
    {
        return $this->iconFormats ?? array_values(HasIcon::$iconFormats);
    }
}
