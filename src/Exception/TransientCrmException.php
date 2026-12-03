<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Exception;

/**
 * A CRM call failed for a reason that is not about the record and is expected
 * to clear by itself: a rate or quota limit, a 5xx after the adapter's own
 * retries, an outage. It aborts the batch sync step instead of failing the
 * record, so the step's watermark is held. See AbortsSyncStepInterface for when
 * (and when not) to throw it.
 *
 * The constructor has the usual (message, code, previous) shape, so a subclass
 * or a `new TransientCrmException($m, $e->getCode(), $e)` works as expected.
 * until() adds the retry time to the message.
 *
 * Deliberately not an AdapterException. AdapterException's named constructors
 * build with `new self`, so TransientCrmException::queryFailed() would return a
 * plain AdapterException without the marker, which fails only the record.
 */
class TransientCrmException extends SyncException implements AbortsSyncStepInterface
{
    /**
     * @param ?\DateTimeImmutable $retryAfter when the CRM said the fault clears,
     *        if it said (a quota reset, a Retry-After header). The engine does
     *        not schedule anything from it; the next run is whenever the
     *        scheduler runs.
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?\DateTimeImmutable $retryAfter = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The reason, with the retry time named in the message. The message is what
     * reaches the log and FullSyncResult::$stepFailures.
     */
    public static function until(string $reason, ?\DateTimeImmutable $retryAfter, ?\Throwable $previous = null): self
    {
        $message = $retryAfter === null
            ? $reason
            : sprintf('%s (retry after %s)', $reason, $retryAfter->format(\DateTimeInterface::ATOM));

        return new self($message, 0, $previous, $retryAfter);
    }

    public function getRetryAfter(): ?\DateTimeImmutable
    {
        return $this->retryAfter;
    }
}
