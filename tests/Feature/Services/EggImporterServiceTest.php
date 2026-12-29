<?php

use App\Enums\EggFormat;
use App\Exceptions\Service\InvalidFileUploadException;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Services\Eggs\Sharing\EggImporterService;

it('imports a legacy egg when the variables key is omitted', function () {
    $payload = json_encode([
        'meta' => [
            'version' => 'PTDL_v1',
        ],
        'name' => 'Legacy Egg Without Variables',
        'author' => 'test@example.com',
        'description' => 'Old egg without a variables key',
        'image' => 'ghcr.io/pelican-eggs/yolks:debian',
        'startup' => './start.sh',
        'config' => [
            'files' => '{}',
            'startup' => '{}',
            'logs' => '{}',
            'stop' => '^C',
        ],
        'scripts' => [
            'installation' => [
                'script' => '#!/bin/bash',
                'container' => 'ghcr.io/pelican-eggs/installers:debian',
                'entrypoint' => 'bash',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $egg = app(EggImporterService::class)->fromContent($payload, EggFormat::JSON);

    expect($egg->exists)->toBeTrue()
        ->and($egg->name)->toBe('Legacy Egg Without Variables')
        ->and($egg->variables)->toHaveCount(0);
});

it('imports an egg when variables is null', function () {
    $payload = json_encode([
        'meta' => [
            'version' => 'PTDL_v2',
        ],
        'name' => 'Legacy Egg With Null Variables',
        'author' => 'test@example.com',
        'description' => 'Old egg with null variables',
        'docker_images' => [
            'Debian' => 'ghcr.io/pelican-eggs/yolks:debian',
        ],
        'startup' => './start.sh',
        'config' => [
            'files' => '{}',
            'startup' => '{}',
            'logs' => '{}',
            'stop' => '^C',
        ],
        'scripts' => [
            'installation' => [
                'script' => '#!/bin/bash',
                'container' => 'ghcr.io/pelican-eggs/installers:debian',
                'entrypoint' => 'bash',
            ],
        ],
        'variables' => null,
    ], JSON_THROW_ON_ERROR);

    $egg = app(EggImporterService::class)->fromContent($payload, EggFormat::JSON);

    expect($egg->exists)->toBeTrue()
        ->and($egg->name)->toBe('Legacy Egg With Null Variables')
        ->and($egg->variables)->toHaveCount(0);
});

it('rejects malformed non-array variables during import', function () {
    $payload = json_encode([
        'meta' => [
            'version' => 'PTDL_v2',
        ],
        'name' => 'Malformed Egg Variables',
        'author' => 'test@example.com',
        'description' => 'Egg with malformed variables',
        'docker_images' => [
            'Debian' => 'ghcr.io/pelican-eggs/yolks:debian',
        ],
        'startup' => './start.sh',
        'config' => [
            'files' => '{}',
            'startup' => '{}',
            'logs' => '{}',
            'stop' => '^C',
        ],
        'scripts' => [
            'installation' => [
                'script' => '#!/bin/bash',
                'container' => 'ghcr.io/pelican-eggs/installers:debian',
                'entrypoint' => 'bash',
            ],
        ],
        'variables' => 'invalid',
    ], JSON_THROW_ON_ERROR);

    expect(fn () => app(EggImporterService::class)->fromContent($payload, EggFormat::JSON))
        ->toThrow(InvalidFileUploadException::class);
});

it('preserves existing variables when updating an egg from a file with omitted or null variables', function () {
    $egg = Egg::factory()->create();
    $variable = EggVariable::factory()->create([
        'egg_id' => $egg->id,
        'env_variable' => 'CUSTOM_VAR',
    ]);

    $payload = json_encode([
        'meta' => [
            'version' => 'PTDL_v2',
        ],
        'uuid' => $egg->uuid,
        'name' => 'Updated Legacy Egg',
        'author' => 'test@example.com',
        'description' => 'Updated description without variables key',
        'docker_images' => [
            'Debian' => 'ghcr.io/pelican-eggs/yolks:debian',
        ],
        'startup' => './start.sh',
        'config' => [
            'files' => '{}',
            'startup' => '{}',
            'logs' => '{}',
            'stop' => '^C',
        ],
        'scripts' => [
            'installation' => [
                'script' => '#!/bin/bash',
                'container' => 'ghcr.io/pelican-eggs/installers:debian',
                'entrypoint' => 'bash',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $updated = app(EggImporterService::class)->fromContent($payload, EggFormat::JSON, $egg);

    expect($updated->name)->toBe('Updated Legacy Egg')
        ->and($updated->variables->pluck('id')->all())->toBe([$variable->id]);
});
