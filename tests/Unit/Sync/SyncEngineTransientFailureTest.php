<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Tests\Unit\Sync;

use Daktela\CrmSync\Adapter\ContactCentreAdapterInterface;
use Daktela\CrmSync\Adapter\CrmAdapterInterface;
use Daktela\CrmSync\Adapter\UpsertResult;
use Daktela\CrmSync\Config\EntitySyncConfig;
use Daktela\CrmSync\Config\SyncConfiguration;
use Daktela\CrmSync\Entity\Activity;
use Daktela\CrmSync\Entity\ActivityType;
use Daktela\CrmSync\Entity\Contact;
use Daktela\CrmSync\Exception\TransientCrmException;
use Daktela\CrmSync\Mapping\FieldMapping;
use Daktela\CrmSync\Mapping\MappingCollection;
use Daktela\CrmSync\State\FileSyncStateStore;
use Daktela\CrmSync\Sync\SyncDirection;
use Daktela\CrmSync\Sync\SyncEngine;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The engine half of BatchSyncTransientFailureTest: a step that a transient
 * fault aborted is reported, keeps its watermark, and does not stop the others.
 */
final class SyncEngineTransientFailureTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        $this->stateFile = sys_get_temp_dir() . '/transient-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
    }

    public function testATransientActivityFailureHoldsTheWatermarkInAMixedBatch(): void
    {
        // call-1 is exported, call-2 hits the CRM's rate limit. As a Failed
        // record, call-2 would make this a partial failure and the watermark
        // would move past it: it has not changed in Daktela, so no later window
        // would offer it again.
        $before = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $store = new FileSyncStateStore($this->stateFile);
        $store->setLastSyncTime('activity', $before);
        $store->setLastSyncTime('contact', $before);

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturnCallback(fn () => $this->gen([
            Contact::fromArray(['id' => 'crm-1', 'full_name' => 'John', 'email' => 'john@test.com']),
        ]));
        $crmAdapter->method('upsertActivity')->willReturnCallback(
            function (string $lookupField, Activity $activity): Activity {
                if ($activity->get('external_id') === 'call-2') {
                    throw TransientCrmException::until(
                        'daily request limit reached',
                        new \DateTimeImmutable('2026-01-02T00:00:00+00:00'),
                    );
                }

                return Activity::fromArray(['id' => 'crm-' . $activity->get('external_id')]);
            },
        );

        $engine = new SyncEngine($this->ccAdapterWith(['call-1', 'call-2']), $crmAdapter, $this->config(), new NullLogger(), null, $store);
        $results = $engine->fullSync([ActivityType::Call]);

        self::assertArrayHasKey('activity', $results->stepFailures);
        self::assertStringContainsString('daily request limit reached', $results->stepFailures['activity']);
        self::assertStringContainsString('2026-01-02T00:00:00+00:00', $results->stepFailures['activity']);
        self::assertEquals($before, $store->getLastSyncTime('activity'), 'the watermark must not pass call-2');

        // Step isolation is unchanged: the contact step ran and advanced.
        self::assertArrayNotHasKey('contact', $results->stepFailures);
        self::assertSame(1, $results->contact?->getCreatedCount());
        self::assertGreaterThan($before, $store->getLastSyncTime('contact'));
    }

    public function testASingleStepMethodPropagatesItAndKeepsTheWatermark(): void
    {
        $before = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $store = new FileSyncStateStore($this->stateFile);
        $store->setLastSyncTime('activity', $before);

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willReturnCallback(
            function (string $lookupField, Activity $activity): Activity {
                if ($activity->get('external_id') === 'call-2') {
                    throw new TransientCrmException('daily request limit reached');
                }

                return Activity::fromArray(['id' => 'crm-1']);
            },
        );

        $engine = new SyncEngine($this->ccAdapterWith(['call-1', 'call-2']), $crmAdapter, $this->config(), new NullLogger(), null, $store);

        try {
            $engine->syncActivitiesBatch([ActivityType::Call]);
            self::fail('the single-step method must let the transient failure propagate');
        } catch (TransientCrmException) {
            $this->addToAssertionCount(1);
        }

        self::assertEquals($before, $store->getLastSyncTime('activity'));
    }

    public function testAnOrdinaryActivityFailureIsStillAPerRecordFailure(): void
    {
        // The contrast: without the marker nothing changes. The record fails on
        // its own and the step is not reported as failed.
        $before = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $store = new FileSyncStateStore($this->stateFile);
        $store->setLastSyncTime('activity', $before);

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturnCallback(fn () => $this->gen([]));
        $crmAdapter->method('upsertActivity')->willReturnCallback(
            function (string $lookupField, Activity $activity): Activity {
                if ($activity->get('external_id') === 'call-2') {
                    throw new \RuntimeException('422 subject is too long');
                }

                return Activity::fromArray(['id' => 'crm-1']);
            },
        );

        $engine = new SyncEngine($this->ccAdapterWith(['call-1', 'call-2']), $crmAdapter, $this->config(), new NullLogger(), null, $store);
        $results = $engine->fullSync([ActivityType::Call]);

        self::assertArrayNotHasKey('activity', $results->stepFailures);
        self::assertSame(1, $results->activity?->getFailedCount());
    }

    public function testTheWebhookPathReportsATransientFailureAsAFailedRecord(): void
    {
        // One event, no watermark: there is nothing to hold, and the caller
        // needs the failure in the result. Unchanged by the marker.
        $activity = Activity::fromArray(['id' => 'call-1', 'name' => 'call-1', 'title' => 'T']);
        $activity->setActivityType(ActivityType::Call);

        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('findActivity')->willReturn($activity);

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willThrowException(new TransientCrmException('daily request limit reached'));

        $engine = new SyncEngine($ccAdapter, $crmAdapter, $this->config(), new NullLogger());
        $result = $engine->syncActivity('call-1', ActivityType::Call);

        self::assertSame(1, $result->getFailedCount());
    }

    /** @param string[] $ids */
    private function ccAdapterWith(array $ids): ContactCentreAdapterInterface
    {
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('iterateActivities')->willReturnCallback(fn () => $this->gen(array_map(
            static function (string $id): Activity {
                $activity = Activity::fromArray(['id' => $id, 'name' => $id, 'title' => 'T']);
                $activity->setActivityType(ActivityType::Call);

                return $activity;
            },
            $ids,
        )));
        $ccAdapter->method('upsertContact')->willReturnCallback(
            fn (string $lookup, Contact $contact) => new UpsertResult(
                Contact::fromArray(array_merge($contact->toArray(), ['id' => 'cc-1'])),
                created: true,
            ),
        );

        return $ccAdapter;
    }

    private function config(): SyncConfiguration
    {
        return new SyncConfiguration(
            instanceUrl: 'https://test.daktela.com',
            accessToken: 't',
            database: 'd',
            batchSize: 100,
            entities: [
                'contact' => new EntitySyncConfig(true, SyncDirection::CrmToCc, 'contacts.yaml'),
                'activity' => new EntitySyncConfig(true, SyncDirection::CcToCrm, 'activities.yaml', [ActivityType::Call]),
            ],
            mappings: [
                'contact' => new MappingCollection('contact', 'email', [
                    new FieldMapping('title', 'full_name'),
                    new FieldMapping('email', 'email'),
                ]),
                'activity' => new MappingCollection('activity', 'external_id', [
                    new FieldMapping('name', 'external_id'),
                    new FieldMapping('title', 'subject'),
                ]),
            ],
        );
    }

    /** @param array<int, mixed> $items */
    private function gen(array $items): \Generator
    {
        yield from $items;
    }
}
