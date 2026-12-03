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
        self::assertSame('503 from the CRM', $e->getMessage());
        self::assertNull($e->getRetryAfter());
    }

    public function testTheConstructorHasTheUsualShape(): void
    {
        // (message, code, previous), so the habitual
        // `new X($message, $e->getCode(), $e)` works. A different shape fails
        // with a TypeError only when the 429 actually arrives, and the engine
        // then reports that TypeError as one Failed record: the data loss this
        // class exists to prevent.
        $previous = new \RuntimeException('HTTP 429', 429);
        $until = new \DateTimeImmutable('2026-12-04T00:00:00+00:00');

        $e = new TransientCrmException('quota', $previous->getCode(), $previous, $until);

        self::assertSame(429, $e->getCode());
        self::assertSame($previous, $e->getPrevious());
        self::assertSame($until, $e->getRetryAfter());
        self::assertSame('quota', $e->getMessage(), 'the constructor does not rewrite the message');
    }

    public function testItIsNotAnAdapterException(): void
    {
        // AdapterException's named constructors build with `new self`, so
        // TransientCrmException::queryFailed() would return a plain
        // AdapterException without the marker, and the record would fail on its
        // own. Not inheriting them rules that out.
        self::assertNotInstanceOf(AdapterException::class, new TransientCrmException('x'));
    }

    public function testUntilNamesTheRetryTimeInTheMessage(): void
    {
        // The message is what reaches FullSyncResult::$stepFailures and the log.
        // It states the CRM's fault and nothing about what the engine will do:
        // on the webhook path, or wrapped by an adapter that the engine does not
        // see through, no retry happens.
        $until = new \DateTimeImmutable('2026-12-04T00:00:00+00:00');
        $previous = new \RuntimeException('HTTP 429');

        $e = TransientCrmException::until('daily request limit reached', $until, $previous);

        self::assertSame('daily request limit reached (retry after 2026-12-04T00:00:00+00:00)', $e->getMessage());
        self::assertSame($until, $e->getRetryAfter());
        self::assertSame($previous, $e->getPrevious());
    }

    public function testUntilWithoutATimeIsJustTheReason(): void
    {
        $e = TransientCrmException::until('503 from the CRM', null);

        self::assertSame('503 from the CRM', $e->getMessage());
        self::assertNull($e->getRetryAfter());
    }
}
