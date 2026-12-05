<?php

namespace App\Domain\Notifications\Contracts;

/** Powiadomienia operacyjne kierowane do dzwonków w panelu administratora i panelu sklepu. */
interface PanelAlerts
{
    public function shopApplicationSubmitted(int $applicationId, string $companyName): void;

    public function recordSpecsDisabledAfterBatch(int $batchId, int $disabledCount): void;

    public function orderSubmitted(int $shopId, int $orderId): void;

    /**
     * @param  array<string, int>  $counts
     */
    public function offerImportFinished(int $shopId, int $batchId, string $state, array $counts): void;

    public function shopPhotoApproved(int $shopId, int $photoId, string $recordLabel): void;

    public function shopPhotoRejected(int $shopId, int $photoId, string $recordLabel, string $reason): void;

    public function shopArchiveReady(int $shopId, int $archiveId, string $downloadUrl): void;
}
