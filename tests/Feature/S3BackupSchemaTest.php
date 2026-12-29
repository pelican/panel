<?php

use App\Extensions\BackupAdapter\Schemas\S3BackupSchema;
use App\Models\Backup;
use App\Models\BackupHost;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Log;

/**
 * Stands in for the bucket: every S3 client the schema creates answers from $responses
 * in order, and the names of the commands it sent are collected in $sent.
 *
 * @param  array<int, Result|callable>  $responses
 * @param  string[]  $sent
 */
function fakeS3Bucket(array $responses, array &$sent): void
{
    $mock = new MockHandler($responses, function (): void {}, function (): void {});

    app()->bind(S3Client::class, function ($app, array $parameters) use ($mock, &$sent) {
        $client = new S3Client($parameters['args']);
        $client->getHandlerList()->setHandler(function (CommandInterface $command, $request) use ($mock, &$sent) {
            $sent[] = $command->getName();

            return $mock($command, $request);
        });

        return $client;
    });
}

function s3Backup(array $attributes): Backup
{
    $host = BackupHost::factory()->create(['schema' => 's3', 'configuration' => [
        'region' => 'us-east-1',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'bucket' => 'test-bucket',
        'endpoint' => 'https://s3.example.com',
    ]]);

    $server = test()->createServerModel();

    return Backup::factory()->create(array_merge([
        'server_id' => $server->id,
        'backup_host_id' => $host->id,
    ], $attributes));
}

function noSuchUpload(): callable
{
    return fn (CommandInterface $command) => new S3Exception('The specified upload does not exist.', $command, ['code' => 'NoSuchUpload']);
}

it('aborts the multipart upload when deleting a backup that did not complete', function (): void {
    $sent = [];
    fakeS3Bucket([new Result(), new Result()], $sent);

    $backup = s3Backup(['is_successful' => false, 'completed_at' => null, 'upload_id' => 'upload-1']);

    app(S3BackupSchema::class)->deleteBackup($backup);

    expect($sent)->toBe(['AbortMultipartUpload', 'DeleteObject']);
});

it('treats an upload that no longer exists as aborted when deleting a backup', function (): void {
    $sent = [];
    fakeS3Bucket([noSuchUpload(), new Result()], $sent);

    $backup = s3Backup(['is_successful' => false, 'completed_at' => null, 'upload_id' => 'upload-1']);

    app(S3BackupSchema::class)->deleteBackup($backup);

    expect($sent)->toBe(['AbortMultipartUpload', 'DeleteObject']);
});

it('only deletes the object of a completed backup', function (): void {
    $sent = [];
    fakeS3Bucket([new Result()], $sent);

    $backup = s3Backup(['is_successful' => true, 'upload_id' => 'upload-1']);

    app(S3BackupSchema::class)->deleteBackup($backup);

    expect($sent)->toBe(['DeleteObject']);
});

it('aborts the earlier upload before starting a new one for the same backup', function (): void {
    $sent = [];
    fakeS3Bucket([new Result(), new Result(['UploadId' => 'upload-2'])], $sent);

    $backup = s3Backup(['is_successful' => false, 'completed_at' => null, 'upload_id' => 'upload-1']);

    app(S3BackupSchema::class)->getUploadParts($backup, 1024);

    expect($sent)->toBe(['AbortMultipartUpload', 'CreateMultipartUpload']);
});

it('does not fail a backup report for an upload that was already aborted', function (): void {
    $sent = [];
    fakeS3Bucket([noSuchUpload()], $sent);

    $backup = s3Backup(['is_successful' => false, 'completed_at' => null, 'upload_id' => 'upload-1']);

    app(S3BackupSchema::class)->completeMultipartUpload($backup, false, null);

    expect($sent)->toBe(['AbortMultipartUpload']);
});

it('logs the upload of a backup it could not abort and still deletes the backup', function (): void {
    $sent = [];
    fakeS3Bucket([
        fn (CommandInterface $command) => new S3Exception('Access Denied', $command, ['code' => 'AccessDenied']),
        new Result(),
    ], $sent);
    Log::spy();

    $backup = s3Backup(['is_successful' => false, 'completed_at' => null, 'upload_id' => 'upload-1']);

    // The backup's record is deleted afterwards, so the log is the only place left that names the upload.
    app(S3BackupSchema::class)->deleteBackup($backup);

    expect($sent)->toBe(['AbortMultipartUpload', 'DeleteObject']);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['upload_id'] === 'upload-1'
        && $context['key'] === app(S3BackupSchema::class)->objectKey($backup)
        && $context['error'] === 'AccessDenied');
});
