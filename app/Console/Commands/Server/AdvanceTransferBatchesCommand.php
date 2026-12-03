<?php

namespace App\Console\Commands\Server;

use App\Enums\ServerTransferBatchStatus;
use App\Jobs\AdvanceServerTransferBatch;
use App\Models\ServerTransferBatch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('p:server:advance-transfer-batches')]
#[Description('Wake up running server transfer batches so that a missed daemon callback or an unreachable node cannot stall them.')]
class AdvanceTransferBatchesCommand extends Command
{
    public function handle(): void
    {
        ServerTransferBatch::query()
            ->where('status', ServerTransferBatchStatus::Running)
            ->each(fn (ServerTransferBatch $batch) => AdvanceServerTransferBatch::dispatch($batch));
    }
}
