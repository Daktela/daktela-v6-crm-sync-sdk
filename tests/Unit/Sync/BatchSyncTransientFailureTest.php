<?php

declare(strict_types=1);

namespace Daktela\CrmSync\Tests\Unit\Sync;

use Daktela\CrmSync\Adapter\ContactCentreAdapterInterface;
use Daktela\CrmSync\Adapter\CrmAdapterInterface;
use Daktela\CrmSync\Adapter\UpsertResult;
use Daktela\CrmSync\Config\AutoCreateContactConfig;
use Daktela\CrmSync\Config\EntitySyncConfig;
use Daktela\CrmSync\Config\SyncConfiguration;
use Daktela\CrmSync\Entity\Account;
use Daktela\CrmSync\Entity\Activity;
use Daktela\CrmSync\Entity\ActivityType;
use Daktela\CrmSync\Entity\Contact;
use Daktela\CrmSync\Exception\AbortsSyncStepInterface;
use Daktela\CrmSync\Exception\AdapterException;
use Daktela\CrmSync\Exception\ConfigurationException;
use Daktela\CrmSync\Exception\TransientCrmException;
use Daktela\CrmSync\Mapping\FieldMapper;
use Daktela\CrmSync\Mapping\FieldMapping;
use Daktela\CrmSync\Mapping\MappingCollection;
use Daktela\CrmSync\Mapping\RelationConfig;
use Daktela\CrmSync\Mapping\Transformer\TransformerRegistry;
use Daktela\CrmSync\Sync\BatchSync;
use Daktela\CrmSync\Sync\Result\SyncStatus;
use Daktela\CrmSync\Sync\SyncDirection;
use Daktela\CrmSync\Tests\Support\CapturingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * An exception marked AbortsSyncStepInterface leaves the batch instead of
 * becoming one Failed record.
 *
 * A Failed record in a batch where other records succeeded is a PARTIAL
 * failure, and saveState() advances the watermark on partial failure. For a
 * fault that says nothing about the record (a rate limit, a quota, an outage)
 * that puts the record outside every future window although nothing was wrong
 * with it. Leaving the batch lets the engine fail the step and hold the
 * watermark instead; SyncEngineTransientFailureTest covers that half.
 */
final class BatchSyncTransientFailureTest extends TestCase
{
    public function testATransientFailureOnActivityExportAbortsTheBatch(): void
    {
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('iterateActivities')->willReturn($this->gen([
            $this->activity('call-1'),
            $this->activity('call-2'),
            $this->activity('call-3'),
        ]));

        $exported = [];
        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willReturnCallback(
            function (string $lookupField, Activity $activity) use (&$exported): Activity {
                if ($activity->get('external_id') === 'ref-call-2') {
                    throw new TransientCrmException('daily request limit reached');
                }
                $exported[] = $activity->get('external_id');

                return Activity::fromArray(['id' => 'crm-' . count($exported)]);
            },
        );

        try {
            $this->batchSync($ccAdapter, $crmAdapter, $this->activityConfig())->syncActivities([ActivityType::Call]);
            self::fail('a transient CRM failure must abort the batch, not fail one record');
        } catch (TransientCrmException $e) {
            self::assertStringContainsString('daily request limit reached', $e->getMessage());
        }

        self::assertSame(['ref-call-1'], $exported, 'the batch stops at the transient failure');
    }

    public function testAnyExceptionCarryingTheMarkerAbortsTheBatch(): void
    {
        // The marker is an interface so an adapter can keep its own exception
        // hierarchy (and its own catch blocks) and still opt in.
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('iterateActivities')->willReturn($this->gen([$this->activity('call-1')]));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willThrowException(new AdapterOwnRateLimitException('429'));

        $this->expectException(AdapterOwnRateLimitException::class);
        $this->batchSync($ccAdapter, $crmAdapter, $this->activityConfig())->syncActivities([ActivityType::Call]);
    }

    public function testATransientFailureWrappedByTheAdapterStillAbortsTheBatch(): void
    {
        // Adapters routinely wrap whatever their HTTP client threw. A marker
        // raised in the client layer must survive that, or it is a per-record
        // failure again. The marked exception is what propagates.
        $transient = new TransientCrmException('daily request limit reached');

        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('iterateActivities')->willReturn($this->gen([$this->activity('call-1')]));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willThrowException(
            AdapterException::createFailed('activity', $transient, $transient->getMessage()),
        );

        $logger = new CapturingLogger();

        try {
            $this->batchSync($ccAdapter, $crmAdapter, $this->activityConfig(), $logger)->syncActivities([ActivityType::Call]);
            self::fail('a wrapped transient failure must abort the batch');
        } catch (TransientCrmException $e) {
            self::assertSame($transient, $e);
        }

        // The rethrown exception has lost the wrapper and names no record, so
        // the record the step stopped at is logged.
        self::assertSame(
            ['Aborting the activity step at record call-1: Failed to create activity: daily request limit reached'],
            $logger->messagesAt('warning'),
        );
    }

    public function testAConfigurationExceptionOnImportStillFailsOnlyTheRecord(): void
    {
        // ConfigurationException does not carry the marker, so the import paths
        // treat it exactly as before. Only the activity export aborts on it.
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('upsertContact')->willThrowException(new ConfigurationException('bad credentials'));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturn($this->gen([
            Contact::fromArray(['id' => 'crm-1', 'full_name' => 'John', 'email' => 'john@test.com']),
        ]));

        $result = $this->batchSync($ccAdapter, $crmAdapter, $this->contactConfigWithRelation())->syncContacts();

        self::assertSame(1, $result->getFailedCount());
    }

    public function testATransientFailureWritingAReferencedAccountAbortsAndLeavesNothingBehind(): void
    {
        // The relation resolver writes the referenced account through a nested
        // syncEntityToCc(), under a re-entrancy guard. An abort there must
        // propagate, and must release the guard and leave no cached failure, so
        // the next run links the contact normally.
        $accountWrites = 0;
        $writtenContacts = [];

        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('upsertAccount')->willReturnCallback(
            function (string $lookup, Account $account) use (&$accountWrites): UpsertResult {
                if (++$accountWrites === 1) {
                    throw new TransientCrmException('Daktela API busy');
                }

                return new UpsertResult(Account::fromArray(array_merge($account->toArray(), ['id' => 'acme'])), created: true);
            },
        );
        $ccAdapter->method('upsertContact')->willReturnCallback(
            function (string $lookup, Contact $contact) use (&$writtenContacts): UpsertResult {
                $writtenContacts[] = $contact->get('account');

                return new UpsertResult(Contact::fromArray(array_merge($contact->toArray(), ['id' => 'cc-1'])), created: true);
            },
        );

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturnCallback(fn () => $this->gen([
            Contact::fromArray(['id' => 'crm-1', 'full_name' => 'John', 'email' => 'john@test.com', 'company_id' => 'acc-1']),
        ]));
        $crmAdapter->method('findAccount')->willReturn(
            Account::fromArray(['id' => 'acc-1', 'company_name' => 'Acme', 'external_id' => 'acme']),
        );

        $batchSync = $this->batchSync($ccAdapter, $crmAdapter, $this->contactConfigWithRelation());

        try {
            $batchSync->syncContacts();
            self::fail('a transient failure writing the referenced account must abort the batch');
        } catch (TransientCrmException) {
            self::assertSame([], $writtenContacts);
        }

        $result = $batchSync->syncContacts();

        self::assertSame(0, $result->getFailedCount());
        self::assertSame(['acme'], $writtenContacts, 'the next run resolves the relation and links the contact');
    }

    public function testAnOrdinaryExceptionStillFailsOnlyThatRecord(): void
    {
        // The boundary of the change. A fault that IS about the record (a
        // validation error, a field the CRM rejects) must stay a per-record
        // failure: aborting on it would stop the whole step on every run, for
        // as long as that one record exists.
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('iterateActivities')->willReturn($this->gen([
            $this->activity('call-1'),
            $this->activity('call-2'),
        ]));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('upsertActivity')->willReturnCallback(
            function (string $lookupField, Activity $activity): Activity {
                if ($activity->get('external_id') === 'ref-call-2') {
                    throw new \RuntimeException('422 subject is too long');
                }

                return Activity::fromArray(['id' => 'crm-1']);
            },
        );

        $result = $this->batchSync($ccAdapter, $crmAdapter, $this->activityConfig())->syncActivities([ActivityType::Call]);

        self::assertSame(2, $result->getTotalCount());
        self::assertSame(1, $result->getFailedCount());
        self::assertSame(SyncStatus::Failed, $result->getRecords()[1]->status);
    }

    public function testATransientFailureResolvingARelationAbortsTheContactBatch(): void
    {
        // The contact import reads the CRM per record only to resolve a
        // relation it has not seen yet. A transient fault there used to fail the
        // contact, and the contacts around it advanced the watermark past it.
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->expects(self::never())->method('upsertContact');

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturn($this->gen([
            Contact::fromArray(['id' => 'crm-1', 'full_name' => 'John', 'email' => 'john@test.com', 'company_id' => 'acc-1']),
        ]));
        $crmAdapter->method('findAccount')->willThrowException(new TransientCrmException('503 from the CRM'));

        $this->expectException(TransientCrmException::class);
        $this->batchSync($ccAdapter, $crmAdapter, $this->contactConfigWithRelation())->syncContacts();
    }

    public function testATransientFailureOnTheContactCentreWriteAbortsTheContactBatch(): void
    {
        // The marker is not CRM-specific: a contact-centre adapter that knows a
        // write failed transiently can say so the same way.
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('upsertContact')->willThrowException(new AdapterOwnRateLimitException('429'));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateContacts')->willReturn($this->gen([
            Contact::fromArray(['id' => 'crm-1', 'full_name' => 'John', 'email' => 'john@test.com']),
        ]));

        $this->expectException(AdapterOwnRateLimitException::class);
        $this->batchSync($ccAdapter, $crmAdapter, $this->contactConfigWithRelation())->syncContacts();
    }

    public function testATransientFailureAutoCreatingAContactAbortsTheAccountBatch(): void
    {
        $ccAdapter = $this->createMock(ContactCentreAdapterInterface::class);
        $ccAdapter->method('upsertAccount')->willReturnCallback(
            fn (string $lookup, Account $account) => new UpsertResult(
                Account::fromArray(array_merge($account->toArray(), ['id' => 'cc-acc-1'])),
                created: true,
            ),
        );
        $ccAdapter->method('upsertContact')->willThrowException(new TransientCrmException('quota'));

        $crmAdapter = $this->createMock(CrmAdapterInterface::class);
        $crmAdapter->method('iterateAccounts')->willReturn($this->gen([
            Account::fromArray(['id' => 'acc-1', 'company_name' => 'Acme', 'external_id' => 'acme', 'email' => 'info@acme.com']),
        ]));

        $this->expectException(TransientCrmException::class);
        $this->batchSync($ccAdapter, $crmAdapter, $this->accountConfigWithAutoContact())->syncAccounts();
    }

    private function activity(string $id): Activity
    {
        $activity = Activity::fromArray(['id' => $id, 'name' => 'ref-' . $id, 'title' => 'Call ' . $id]);
        $activity->setActivityType(ActivityType::Call);

        return $activity;
    }

    /** @param array<int, mixed> $items */
    private function gen(array $items): \Generator
    {
        yield from $items;
    }

    private function batchSync(
        ContactCentreAdapterInterface $ccAdapter,
        CrmAdapterInterface $crmAdapter,
        SyncConfiguration $config,
        ?LoggerInterface $logger = null,
    ): BatchSync {
        return new BatchSync(
            $ccAdapter,
            $crmAdapter,
            new FieldMapper(TransformerRegistry::withDefaults()),
            $config,
            $logger ?? new NullLogger(),
        );
    }

    private function activityConfig(): SyncConfiguration
    {
        return new SyncConfiguration(
            instanceUrl: 'https://test.daktela.com',
            accessToken: 'test-token',
            database: 'test-db',
            batchSize: 100,
            entities: [
                'activity' => new EntitySyncConfig(true, SyncDirection::CcToCrm, 'activities.yaml', [ActivityType::Call]),
            ],
            mappings: [
                'activity' => new MappingCollection('activity', 'external_id', [
                    new FieldMapping('name', 'external_id'),
                    new FieldMapping('title', 'subject'),
                ]),
            ],
        );
    }

    private function contactConfigWithRelation(): SyncConfiguration
    {
        return new SyncConfiguration(
            instanceUrl: 'https://test.daktela.com',
            accessToken: 'test-token',
            database: 'test-db',
            batchSize: 100,
            entities: [
                'contact' => new EntitySyncConfig(true, SyncDirection::CrmToCc, 'contacts.yaml'),
                'account' => new EntitySyncConfig(true, SyncDirection::CrmToCc, 'accounts.yaml'),
            ],
            mappings: [
                'contact' => new MappingCollection('contact', 'email', [
                    new FieldMapping('title', 'full_name'),
                    new FieldMapping('email', 'email'),
                    new FieldMapping(
                        ccField: 'account',
                        crmField: 'company_id',
                        relation: new RelationConfig('account', 'id', 'name'),
                    ),
                ]),
                'account' => new MappingCollection('account', 'name', [
                    new FieldMapping('title', 'company_name'),
                    new FieldMapping('name', 'external_id'),
                ]),
            ],
        );
    }

    private function accountConfigWithAutoContact(): SyncConfiguration
    {
        return new SyncConfiguration(
            instanceUrl: 'https://test.daktela.com',
            accessToken: 'test-token',
            database: 'test-db',
            batchSize: 100,
            entities: [
                'account' => new EntitySyncConfig(
                    enabled: true,
                    direction: SyncDirection::CrmToCc,
                    mappingFile: 'accounts.yaml',
                    autoCreateContact: new AutoCreateContactConfig(mappingFile: 'account-contact.yaml'),
                ),
            ],
            mappings: [
                'account' => new MappingCollection('account', 'name', [
                    new FieldMapping('title', 'company_name'),
                    new FieldMapping('name', 'external_id'),
                ]),
            ],
            autoCreateContactMappings: [
                'account' => new MappingCollection('contact', 'name', [
                    new FieldMapping('title', 'company_name'),
                    new FieldMapping('name', 'external_id'),
                    new FieldMapping('email', 'email'),
                ]),
            ],
        );
    }
}

/**
 * An adapter's own exception that opts in through the interface alone, the way
 * an adapter with an existing hierarchy would.
 */
final class AdapterOwnRateLimitException extends \RuntimeException implements AbortsSyncStepInterface
{
}
