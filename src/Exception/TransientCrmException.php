<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Exception;

/**
 * A CRM call failed for a reason that is expected to clear by itself: a rate or
 * quota limit, a 5xx after the adapter's own retries, an outage. It aborts the
 * sync step instead of failing the record, and holds the step's watermark; see
 * AbortsSyncStepInterface for when (and when not) to throw it.
 *
 * Deliberately not an AdapterException. AdapterException's named constructors
 * build with `new self`, so TransientCrmException::queryFailed() would return a
 * plain AdapterException, and the "transient" fault would quietly fail just the
 * record again.
 */
class TransientCrmException extends SyncException implements AbortsSyncStepInterface
{
    /**
     * @param ?\DateTimeImmutable $retryAfter when the CRM said the fault clears,
     *        if it said (a quota reset, a Retry-After header). Named in the
     *        message, which is what reaches the log and
     *        FullSyncResult::$stepFailures. The engine does not schedule
     *        anything from it; the next run is whenever the scheduler runs.
     */
    public function __construct(
        string $reason,
        private readonly ?\DateTimeImmutable $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        $message = $reason . ' (transient: the sync step was aborted and its window will be retried on the next run';
        if ($retryAfter !== null) {
            $message .= sprintf(', not before %s', $retryAfter->format(\DateTimeInterface::ATOM));
        }

        parent::__construct($message . ')', 0, $previous);
    }

    public function getRetryAfter(): ?\DateTimeImmutable
    {
        return $this->retryAfter;
    }
}
