<?php

namespace App\Extensions\BackupAdapter\Schemas;

use App\Enums\TablerIcon;
use App\Http\Controllers\Api\Remote\Backups\BackupRemoteUploadController;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\User;
use App\Repositories\Daemon\DaemonBackupRepository;
use Aws\Credentials\CredentialsInterface;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Aws\Signature\S3SignatureV4;
use Carbon\CarbonImmutable;
use Exception;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\StateCasts\BooleanStateCast;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;

final class S3BackupSchema extends BackupAdapterSchema
{
    public function __construct(private readonly DaemonBackupRepository $repository) {}

    private function createClient(BackupHost $backupHost): S3Client
    {
        $config = $backupHost->configuration;
        $config['version'] = 'latest';

        if (!empty($config['key']) && !empty($config['secret'])) {
            $config['credentials'] = Arr::only($config, ['key', 'secret', 'token']);
        }

        // Some providers (e.g. Hetzner) only accept query string auth, so sign every request like a presigned url.
        if (Arr::pull($config, 'use_presigned_requests')) {
            $config['signature_provider'] = fn (string $version, string $service, string $region): object => new class($service, $region) extends S3SignatureV4
            {
                /** @param ?string $signingService */
                public function signRequest(RequestInterface $request, CredentialsInterface $credentials, $signingService = null): RequestInterface
                {
                    return $this->presign($request, $credentials, '+5 minutes');
                }
            };
        }

        // Resolved through the container so tests can stand in for the bucket.
        return Container::getInstance()->make(S3Client::class, ['args' => $config]);
    }

    public function getId(): string
    {
        return 's3';
    }

    /**
     * The key of a backup's archive in the bucket.
     */
    public function objectKey(Backup $backup): string
    {
        return "{$backup->sourceServerUuid()}/$backup->uuid.tar.gz";
    }

    /**
     * The key of the server configuration stored next to an archive.
     */
    public static function configKey(string $archiveKey): string
    {
        return preg_replace('/\.tar\.gz$/', '', $archiveKey) . '.pelicanconfig.json';
    }

    public function createBackup(Backup $backup): void
    {
        $this->repository->setServer($backup->server)->create($backup);
    }

    public function deleteBackup(Backup $backup): void
    {
        $client = $this->createClient($backup->backupHost);

        // A backup that did not complete has no object in the bucket, only the parts of its
        // multipart upload. Deleting the object does not remove those, and the upload_id is
        // lost together with the backup, so the upload has to be aborted here.
        if (!$backup->is_successful) {
            try {
                $this->abortMultipartUpload($client, $backup);
            } catch (S3Exception $exception) {
                // An unsuccessful backup is deleted even when the bucket refuses, so this is the
                // last record of the upload: log it so the parts can still be removed by hand.
                Log::warning('Could not abort the multipart upload of a deleted backup.', [
                    'bucket' => $backup->backupHost->configuration['bucket'],
                    'key' => $this->objectKey($backup),
                    'upload_id' => $backup->upload_id,
                    'error' => $exception->getAwsErrorCode(),
                ]);
            }
        }

        $client->deleteObject([
            'Bucket' => $backup->backupHost->configuration['bucket'],
            'Key' => $this->objectKey($backup),
        ]);

        if ($backup->pelican_config) {
            $client->deleteObject([
                'Bucket' => $backup->backupHost->configuration['bucket'],
                'Key' => self::configKey($this->objectKey($backup)),
            ]);
        }
    }

    /**
     * Aborts the multipart upload of the given backup, if there is one, which removes
     * the parts uploaded so far. An upload that no longer exists is not an error.
     */
    private function abortMultipartUpload(S3Client $client, Backup $backup): void
    {
        if (empty($backup->upload_id)) {
            return;
        }

        try {
            $client->abortMultipartUpload([
                'Bucket' => $backup->backupHost->configuration['bucket'],
                'Key' => $this->objectKey($backup),
                'UploadId' => $backup->upload_id,
            ]);
        } catch (S3Exception $exception) {
            if ($exception->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $exception;
            }
        }
    }

    /**
     * Stores the backup's server configuration next to its archive, so the
     * server can be restored from the bucket even without the Panel's record.
     */
    public function storeConfig(Backup $backup): void
    {
        if (!$backup->pelican_config) {
            return;
        }

        $this->createClient($backup->backupHost)->putObject([
            'Bucket' => $backup->backupHost->configuration['bucket'],
            'Key' => self::configKey($this->objectKey($backup)),
            'Body' => json_encode($backup->pelican_config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'ContentType' => 'application/json',
        ]);
    }

    /**
     * Reads the server configuration stored next to the archive with the given
     * key. Returns null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function readConfig(BackupHost $backupHost, string $archiveKey): ?array
    {
        try {
            $result = $this->createClient($backupHost)->getObject([
                'Bucket' => $backupHost->configuration['bucket'],
                'Key' => self::configKey($archiveKey),
            ]);
        } catch (Exception) {
            return null;
        }

        $config = json_decode((string) $result['Body'], true);

        return is_array($config) ? $config : null;
    }

    /**
     * A presigned link for downloading any object in the bucket, used to
     * restore a server from a backup.
     */
    public function getObjectLink(BackupHost $backupHost, string $key, int $minutes = 5): string
    {
        $client = $this->createClient($backupHost);

        $request = $client->createPresignedRequest(
            $client->getCommand('GetObject', [
                'Bucket' => $backupHost->configuration['bucket'],
                'Key' => $key,
                'ContentType' => 'application/x-gzip',
            ]),
            CarbonImmutable::now()->addMinutes($minutes)
        );

        return $request->getUri()->__toString();
    }

    public function getDownloadLink(Backup $backup, User $user): string
    {
        return $this->getObjectLink($backup->backupHost, $this->objectKey($backup));
    }

    /** @return Component[] */
    public function getConfigurationForm(): array
    {
        return [
            TextInput::make('configuration.region')
                ->label(trans('admin/setting.backup.s3.default_region'))
                ->required(),
            TextInput::make('configuration.key')
                ->label(trans('admin/setting.backup.s3.access_key'))
                ->password()
                ->revealable()
                ->autocomplete(false)
                ->required(),
            TextInput::make('configuration.secret')
                ->label(trans('admin/setting.backup.s3.secret_key'))
                ->password()
                ->revealable()
                ->autocomplete(false)
                ->required(),
            TextInput::make('configuration.bucket')
                ->label(trans('admin/setting.backup.s3.bucket'))
                ->required(),
            TextInput::make('configuration.endpoint')
                ->label(trans('admin/setting.backup.s3.endpoint'))
                ->required(),
            Toggle::make('configuration.use_path_style_endpoint')
                ->label(trans('admin/setting.backup.s3.use_path_style_endpoint'))
                ->inline(false)
                ->onIcon(TablerIcon::Check)
                ->offIcon(TablerIcon::X)
                ->onColor('success')
                ->offColor('danger')
                ->live()
                ->default(false)
                ->stateCast(new BooleanStateCast(false)),
            Toggle::make('configuration.use_presigned_requests')
                ->label(trans('admin/setting.backup.s3.use_presigned_requests'))
                ->helperText(trans('admin/setting.backup.s3.use_presigned_requests_help'))
                ->inline(false)
                ->onIcon(TablerIcon::Check)
                ->offIcon(TablerIcon::X)
                ->onColor('success')
                ->offColor('danger')
                ->default(false)
                ->stateCast(new BooleanStateCast(false)),
        ];
    }

    /** @return array{parts: string[], part_size: int} */
    public function getUploadParts(Backup $backup, int $size): array
    {
        $expires = CarbonImmutable::now()->addMinutes(config('backups.presigned_url_lifespan', 60));

        // Params for generating the presigned urls
        $params = [
            'Bucket' => $backup->backupHost->configuration['bucket'],
            'Key' => $this->objectKey($backup),
            'ContentType' => 'application/x-gzip',
        ];

        $storageClass = $backup->backupHost->configuration['storage_class'] ?? null;
        if (!is_null($storageClass)) {
            $params['StorageClass'] = $storageClass;
        }

        $client = $this->createClient($backup->backupHost);

        // The upload_id is overwritten below, so abort the upload of an earlier request first.
        $this->abortMultipartUpload($client, $backup);

        // Execute the CreateMultipartUpload request
        $result = $client->execute($client->getCommand('CreateMultipartUpload', $params));

        // Get the UploadId from the CreateMultipartUpload request, this is needed to create
        // the other presigned urls.
        $params['UploadId'] = $result->get('UploadId');

        // Retrieve configured part size
        $maxPartSize = config('backups.max_part_size', BackupRemoteUploadController::DEFAULT_MAX_PART_SIZE);
        if ($maxPartSize < BackupRemoteUploadController::MIN_MAX_PART_SIZE || $maxPartSize > BackupRemoteUploadController::MAX_MAX_PART_SIZE) {
            $maxPartSize = BackupRemoteUploadController::DEFAULT_MAX_PART_SIZE;
        }

        // Create as many UploadPart presigned urls as needed
        $parts = [];
        for ($i = 0; $i < ($size / $maxPartSize); $i++) {
            $parts[] = $client->createPresignedRequest(
                $client->getCommand('UploadPart', array_merge($params, ['PartNumber' => $i + 1])),
                $expires
            )->getUri()->__toString();
        }

        $maxConcurrentUploads = config('backups.max_concurrent_uploads', BackupRemoteUploadController::MAX_CONCURRENT_UPLOADS);

        // Set the upload_id on the backup in the database.
        $backup->update(['upload_id' => $params['UploadId']]);

        return [
            'parts' => $parts,
            'part_size' => $maxPartSize,
            'max_concurrent_uploads' => $maxConcurrentUploads,
        ];
    }

    /**
     * Marks a multipart upload in a given S3-compatible instance as failed or successful for the given backup.
     *
     * @param  ?array<array{int, etag: string, part_number: string}>  $parts
     *
     * @throws Exception
     */
    public function completeMultipartUpload(Backup $backup, bool $successful, ?array $parts): void
    {
        // This should never really happen, but if it does don't let us fall victim to Amazon's
        // wildly fun error messaging. Just stop the process right here.
        if (empty($backup->upload_id)) {
            // A failed backup doesn't need to error here, this can happen if the backup encounters
            // an error before we even start the upload. AWS gives you tooling to clear these failed
            // multipart uploads as needed too.
            if (!$successful) {
                return;
            }

            throw new Exception('Cannot complete backup request: no upload_id present on model.');
        }

        $params = [
            'Bucket' => $backup->backupHost->configuration['bucket'],
            'Key' => $this->objectKey($backup),
            'UploadId' => $backup->upload_id,
        ];

        $client = $this->createClient($backup->backupHost);

        if (!$successful) {
            // The upload may already be gone, for example when a later parts request aborted it.
            $this->abortMultipartUpload($client, $backup);

            return;
        }

        // Otherwise send a CompleteMultipartUpload request.
        $params['MultipartUpload'] = [
            'Parts' => [],
        ];

        if (is_null($parts)) {
            $params['MultipartUpload']['Parts'] = $client->execute($client->getCommand('ListParts', $params))['Parts'];
        } else {
            foreach ($parts as $part) {
                $params['MultipartUpload']['Parts'][] = [
                    'ETag' => $part['etag'],
                    'PartNumber' => $part['part_number'],
                ];
            }
        }

        $client->execute($client->getCommand('CompleteMultipartUpload', $params));
    }
}
