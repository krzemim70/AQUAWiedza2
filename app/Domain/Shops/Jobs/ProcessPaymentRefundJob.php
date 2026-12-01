<?php

namespace App\Domain\Shops\Jobs;

use App\Domain\Shops\Actions\ProcessPaymentRefund;
use App\Domain\Shops\Models\PaymentRefund;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/** Asynchroniczne wykonanie zleconego zwrotu online po zatwierdzeniu transakcji domenowej. */
class ProcessPaymentRefundJob implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $refundId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ProcessPaymentRefund $action): void
    {
        $refund = PaymentRefund::find($this->refundId);
        if ($refund === null) {
            return;
        }

        $action->handle($refund);
    }
}
