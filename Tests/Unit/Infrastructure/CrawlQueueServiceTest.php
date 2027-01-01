<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Tests\Unit\Infrastructure;

use Flowpack\JobQueue\Common\Job\JobManager;
use Flowpack\JobQueue\Common\Queue\Message;
use Flowpack\JobQueue\Common\Queue\QueueInterface;
use Flowpack\JobQueue\Common\Queue\QueueManager;
use NEOSidekick\LinkChecker\Infrastructure\CrawlQueueService;
use NEOSidekick\LinkChecker\Infrastructure\LinkCheckRunner;
use NEOSidekick\LinkChecker\Job\CrawlLinksJob;
use Neos\Cache\Backend\TransientMemoryBackend;
use Neos\Cache\Frontend\VariableFrontend;
use Neos\Flow\Tests\UnitTestCase;

class CrawlQueueServiceTest extends UnitTestCase
{
    private CrawlQueueService $service;
    private QueueInterface $queue;
    private JobManager $jobs;
    private VariableFrontend $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CrawlQueueService();
        $this->queue = $this->createMock(QueueInterface::class);
        $this->jobs = $this->createMock(JobManager::class);
        $backend = new TransientMemoryBackend();
        $this->cache = new VariableFrontend('CrawlState', $backend);
        $backend->setCache($this->cache);
        $manager = $this->createMock(QueueManager::class);
        $manager->method('getQueue')->willReturn($this->queue);
        $this->inject($this->service, 'cache', $this->cache);
        $this->inject($this->service, 'queueManager', $manager);
        $this->inject($this->service, 'jobManager', $this->jobs);
    }

    public function testDisabledManualChecksKeepTheLastSuccessfulCheckWithoutAccessingTheQueue(): void
    {
        $manager = $this->createMock(QueueManager::class);
        $manager->expects(self::never())->method('getQueue');
        $this->inject($this->service, 'queueManager', $manager);
        $this->inject($this->service, 'enableManualChecks', false);
        $this->jobs->expects(self::never())->method('queue');

        self::assertNull($this->service->getStatus()['lastSuccess']);
        $this->service->recordResult(true);
        $this->service->recordResult(false);
        $status = $this->service->getStatus();

        self::assertSame('disabled', $status['state']);
        self::assertFalse($status['active']);
        self::assertFalse($status['canQueue']);
        self::assertNotNull($status['lastSuccess']);
        self::assertFalse($this->service->queueCrawl());
    }

    public function testMissingQueueDoesNotPreventReadingPreviousResults(): void
    {
        $this->queue->method('countReady')->willThrowException(new \RuntimeException('Missing table'));
        $this->jobs->expects(self::never())->method('queue');

        $this->service->queueCrawl();

        self::assertSame('unavailable', $this->service->getStatus()['state']);
    }

    public function testOnlyWorkerClearsPreviousResultsAndKeepsIgnoredFindings(): void
    {
        $job = null;
        $this->jobs->expects(self::once())->method('queue')->willReturnCallback(
            static function (string $name, CrawlLinksJob $submitted) use (&$job): void {
                $job = $submitted;
            }
        );
        $this->service->queueCrawl();

        $runner = $this->createMock(LinkCheckRunner::class);
        $runner->expects(self::once())->method('clearResults')->with(true);
        $runner->expects(self::once())->method('crawl');
        $this->inject($job, 'linkCheckRunner', $runner);
        $job->execute($this->queue, new Message('1', ''));
    }

    public function testEligibleTimeIsSpecificToOneAttemptAndExcludesScheduledBackoff(): void
    {
        $this->queue->method('countReady')->willReturn(1);
        $this->queue->method('peek')->willReturnOnConsecutiveCalls(
            [], [new Message('7', '', 0)], [new Message('7', '', 0)], [new Message('7', '', 1)], []
        );
        $this->jobs->expects(self::never())->method('queue');

        self::assertSame('retrying', $this->service->getStatus()['state']);
        self::assertSame('waiting', $this->service->getStatus()['state']);
        $wait = $this->cache->get('eligibleJob');
        $wait['since'] = time() - 300;
        $this->cache->set('eligibleJob', $wait);

        $status = $this->service->getStatus();
        self::assertSame('delayed', $status['state']);
        self::assertSame(5, $status['minutes']);
        self::assertSame('waiting', $this->service->getStatus()['state']);
        $this->service->queueCrawl();
    }

    public function testStartTimeIsOnlyReportedWhileACheckIsRunning(): void
    {
        $this->queue->method('countReserved')->willReturnOnConsecutiveCalls(1, 1, 0, 1);

        self::assertNull($this->service->getStatus()['startedAt']);
        $this->service->recordStart();
        self::assertNotNull($this->service->getStatus()['startedAt']);
        self::assertNull($this->service->getStatus()['startedAt']);
        $this->service->recordResult(false);
        self::assertNull($this->service->getStatus()['startedAt']);
    }

    public function testRunningJobBlocksDuplicateRequests(): void
    {
        $this->queue->method('countReserved')->willReturn(1);
        $this->jobs->expects(self::never())->method('queue');

        $this->service->queueCrawl();

        self::assertSame('running', $this->service->getStatus()['state']);
    }

    public function testFailureBeforeTheCrawlerStartsIsVisibleAfterAPreviousSuccess(): void
    {
        $this->service->recordResult(true);
        $this->queue->method('countFailed')->willReturn(1);
        $this->jobs->expects(self::once())->method('queue');

        self::assertTrue($this->service->queueCrawl());
        self::assertSame('failed', $this->service->getStatus()['state']);
    }

    public function testFailedChecksKeepTheLastSuccessfulTimestamp(): void
    {
        $this->queue->method('countFailed')->willReturn(1);
        self::assertSame('failed', $this->service->getStatus()['state']);

        $this->service->recordResult(true);
        $success = $this->service->getStatus();
        $this->service->recordResult(false);
        $failure = $this->service->getStatus();

        self::assertSame('ready', $success['state']);
        self::assertNotNull($success['lastSuccess']);
        self::assertSame('failed', $failure['state']);
        self::assertEquals($success['lastSuccess'], $failure['lastSuccess']);
    }
}
