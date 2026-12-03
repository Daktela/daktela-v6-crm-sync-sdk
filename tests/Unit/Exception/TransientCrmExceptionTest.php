<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Tests\Unit\Exception;

use Daktela\CrmSync\Exception\AbortsSyncStepInterface;
use Daktela\CrmSync\Exception\AdapterException;
use Daktela\CrmSync\Exception\SyncException;
use Daktela\CrmSync\Exception\TransientCrmException;
use PHPUnit\Framework\TestCase;

final class TransientCrmExceptionTest extends TestCase
{
    public function testItAbortsTheStepAndIsAnSdkException(): void
    {
        $e = new TransientCrmException('503 from the CRM');

        self::assertInstanceOf(AbortsSyncStepInterface::class, $e);
        self::assertInstanceOf(SyncException::class, $e);
        self::assertStringContainsString('503 from the CRM', $e->getMessage());
        self::assertNull($e->getRetryAfter());
    }

    public function testItIsNotAnAdapterException(): void
    {
        // AdapterException's named constructors build with `new self`, so
        // TransientCrmException::queryFailed() would return a plain
        // AdapterException: an adapter would believe it threw a transient fault
        // and the record would fail on its own. Not inheriting them rules that
        // out.
        self::assertNotInstanceOf(AdapterException::class, new TransientCrmException('x'));
    }

    public function testTheRetryTimeIsKeptAndNamedInTheMessage(): void
    {
        // The message is what reaches FullSyncResult::$stepFailures and the log.
        $until = new \DateTimeImmutable('2026-12-04T00:00:00+00:00');
        $previous = new \RuntimeException('HTTP 429');

        $e = new TransientCrmException('daily request limit reached', $until, $previous);

        self::assertSame($until, $e->getRetryAfter());
        self::assertSame($previous, $e->getPrevious());
        self::assertStringContainsString('daily request limit reached', $e->getMessage());
        self::assertStringContainsString('2026-12-04T00:00:00+00:00', $e->getMessage());
    }
}
