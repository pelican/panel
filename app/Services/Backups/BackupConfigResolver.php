<?php

namespace App\Services\Backups;

use App\Extensions\BackupAdapter\BackupAdapterService;
use App\Extensions\BackupAdapter\Schemas\S3BackupSchema;
use App\Extensions\BackupAdapter\Schemas\WingsBackupSchema;
use App\Services\Helpers\ExternalUrlFetcher;
use Exception;
use Illuminate\Support\Facades\Http;

/**
 * Finds the .pelicanconfig for a restore source. Wings stores it as the first
 * entry in the archive, so when the Panel has no copy only the start of the
 * archive needs to be downloaded to read it.
 */
class BackupConfigResolver
{
    public const CONFIG_FILE = '.pelicanconfig';

    /** The most of an archive that is downloaded to find the configuration. */
    public const MAX_READ_BYTES = 256 * 1024;

    /** The largest configuration that is read. */
    public const MAX_CONFIG_BYTES = 64 * 1024;

    /** How long reading the start of an archive may take in total, in seconds. */
    public const READ_DEADLINE = 15;

    /** How many redirects of an administrator's link are followed. */
    public const MAX_REDIRECTS = 3;

    public function __construct(
        private readonly BackupAdapterService $backupAdapterService,
        private readonly ExternalUrlFetcher $externalUrlFetcher,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function resolve(RestoreSource $source): ?array
    {
        return match ($source->type) {
            RestoreSource::TYPE_BACKUP => $this->fromBackup($source),
            RestoreSource::TYPE_S3 => $this->fromS3($source),
            RestoreSource::TYPE_URL => $this->fromUrl((string) $source->url, external: true),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromBackup(RestoreSource $source): ?array
    {
        $backup = $source->getBackup();
        if (!$backup) {
            return null;
        }

        if ($backup->pelican_config) {
            return $backup->pelican_config;
        }

        // Backups made before the configuration was kept by the Panel may still
        // have it in the archive.
        try {
            $schema = $this->backupAdapterService->get($backup->backupHost->schema);

            $url = match (true) {
                $schema instanceof S3BackupSchema => $schema->getObjectLink($backup->backupHost, $schema->objectKey($backup)),
                $schema instanceof WingsBackupSchema => $schema->getRestoreLink($backup, 5),
                default => null,
            };
        } catch (Exception) {
            return null;
        }

        return $url ? $this->fromUrl($url) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromS3(RestoreSource $source): ?array
    {
        $backupHost = $source->getBackupHost();
        $schema = $backupHost ? $this->backupAdapterService->get($backupHost->schema) : null;
        if (!$schema instanceof S3BackupSchema || !$source->key) {
            return null;
        }

        return $schema->readConfig($backupHost, $source->key)
            ?? $this->fromUrl($schema->getObjectLink($backupHost, $source->key));
    }

    /**
     * Downloads the start of a gzipped tar archive and returns the
     * configuration if it is the first entry.
     *
     * Links entered by an administrator are external: they may not point at this
     * Panel's own network, are not redirected, and are connected to at the address
     * that was checked.
     *
     * @return array<string, mixed>|null
     */
    public function fromUrl(string $url, bool $external = false): ?array
    {
        $compressed = $external ? $this->readExternal($url) : $this->readInternal($url);

        return $compressed === null ? null : $this->fromArchiveStart($compressed);
    }

    /**
     * Whether a link only points at public addresses, so the Panel and its nodes
     * may fetch it.
     */
    public function isPublicUrl(string $url): bool
    {
        return $this->externalUrlFetcher->isPublicUrl($url);
    }

    /**
     * Reads the start of a link the Panel generated itself, like a node's download
     * link, which may be on a private network.
     */
    private function readInternal(string $url): ?string
    {
        $deadline = microtime(true) + self::READ_DEADLINE;

        try {
            $response = Http::timeout(10)->connectTimeout(5)
                ->withOptions(['stream' => true, 'read_timeout' => 5, 'allow_redirects' => ['max' => 3, 'protocols' => ['http', 'https']]])
                ->get($url);

            if (!$response->successful()) {
                return null;
            }

            $body = $response->toPsrResponse()->getBody();
            $compressed = '';
            while (!$body->eof() && strlen($compressed) < self::MAX_READ_BYTES && microtime(true) < $deadline) {
                $compressed .= $body->read(min(16384, self::MAX_READ_BYTES - strlen($compressed)));
            }
            $body->close();
        } catch (Exception) {
            return null;
        }

        // Past the deadline the partial start is still read, the configuration may be in it.
        return $compressed;
    }

    /**
     * Reads the start of an administrator's link, see ExternalUrlFetcher.
     */
    private function readExternal(string $url): ?string
    {
        return $this->externalUrlFetcher->fetch(
            $url,
            self::MAX_READ_BYTES,
            self::MAX_REDIRECTS,
            ['Range' => 'bytes=0-' . (self::MAX_READ_BYTES - 1)],
            self::READ_DEADLINE,
            // Past the deadline the partial start is still read, the configuration may be in it.
            allowPartial: true,
        );
    }

    /**
     * Reads the configuration from the start of a gzipped tar archive.
     *
     * @return array<string, mixed>|null
     */
    public function fromArchiveStart(string $compressed): ?array
    {
        $inflate = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            return null;
        }

        // Inflate in small steps and stop once the header and the largest allowed
        // configuration are in, a small archive can expand to far more than that.
        $limit = 512 + self::MAX_CONFIG_BYTES;
        $tar = '';
        foreach (str_split($compressed, 256) as $chunk) {
            $output = @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
            if ($output === false) {
                break;
            }

            $tar .= $output;
            if (strlen($tar) >= $limit) {
                $tar = substr($tar, 0, $limit);
                break;
            }
        }

        if (strlen($tar) < 512) {
            return null;
        }

        $header = substr($tar, 0, 512);
        $name = rtrim(substr($header, 0, 100), "\0");
        $prefix = rtrim(substr($header, 345, 155), "\0");
        if ($prefix !== '') {
            $name = "$prefix/$name";
        }
        $type = $header[156];

        if (!in_array(preg_replace('#^\./#', '', $name), [self::CONFIG_FILE], true) || !in_array($type, ['0', "\0"], true)) {
            return null;
        }

        $size = octdec(trim(substr($header, 124, 12), "\0 "));
        if ($size <= 0 || $size > self::MAX_CONFIG_BYTES || strlen($tar) < 512 + $size) {
            return null;
        }

        $config = json_decode(substr($tar, 512, (int) $size), true);

        return is_array($config) ? $config : null;
    }
}
