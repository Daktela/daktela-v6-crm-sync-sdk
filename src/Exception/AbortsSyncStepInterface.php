<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Exception;

/**
 * Marks an exception that aborts the batch sync step it is thrown from, instead
 * of failing the one record being processed.
 *
 * Why it matters: a Failed record in a batch where other records succeeded is a
 * PARTIAL failure, and the engine advances the step's watermark on a partial
 * failure. A record that failed for a reason that says nothing about the record
 * (a rate limit, a daily quota, an outage) then falls outside every future
 * incremental window, because nothing about it changed at the source. Aborting
 * the step holds the watermark instead, and the next run retries the whole
 * window. Records already written in the aborted run are written again, so this
 * relies on the writes being upserts, which every step's are.
 *
 * Throw it from an adapter (CRM or contact-centre side) on the batch path:
 * BatchSync rethrows it from the per-record handlers, and
 * SyncEngine::fullSync() reports the step in FullSyncResult::$stepFailures
 * without moving its watermark. The other steps still run. The single-step
 * methods (syncContactsBatch() and so on) let it propagate. The webhook path
 * handles one event and keeps no watermark, so there it is a Failed record like
 * any other exception.
 *
 * Use it only for faults that are not about the record. One that is (a
 * validation error, a value the CRM rejects) would abort the step on every run
 * for as long as the record exists, stalling every record behind it. That must
 * stay an ordinary exception.
 *
 * It is an interface so an adapter can keep its own exception hierarchy and opt
 * in per class. TransientCrmException is the ready-made implementation.
 *
 * ConfigurationException does not implement it, so on the import steps it still
 * fails the record as before. The activity export step aborts on a
 * ConfigurationException as well; see BatchSync::syncActivityToCrm().
 */
interface AbortsSyncStepInterface extends \Throwable
{
}
