<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Infrastructure;

use Flowpack\JobQueue\Common\Job\JobManager;
use Flowpack\JobQueue\Common\Queue\Message;
use Flowpack\JobQueue\Common\Queue\QueueManager;
use NEOSidekick\LinkChecker\Job\CrawlLinksJob;
use Neos\Cache\Frontend\VariableFrontend;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cache\CacheManager;

/**
 * @Flow\Scope("singleton")
 */
class CrawlQueueService
{
    private const DELAY_THRESHOLD = 300;

    /** @Flow\InjectConfiguration(path="backend.enableManualChecks") */
    protected bool $enableManualChecks = true;

    /** @Flow\Inject */
    protected JobManager $jobManager;

    /** @Flow\Inject */
    protected QueueManager $queueManager;

    /** @Flow\Inject */
    protected CacheManager $cacheManager;

    protected VariableFrontend $cache;

    public function initializeObject(): void
    {
        $this->cache = $this->cacheManager->getCache('NEOSidekick_LinkChecker_CrawlState');
    }

    public function queueCrawl(): bool
    {
        if (!$this->getStatus()['canQueue']) {
            return false;
        }

        // A new job can fail in the worker before the crawler gets to record its result.
        $this->cache->remove('lastCheckFailed');
        try {
            $this->jobManager->queue(CrawlLinksJob::QUEUE_NAME, new CrawlLinksJob());
        } catch (\Exception $exception) {
            return false;
        }

        // Start measuring immediately, even if the editor leaves before the next page load.
        $this->getStatus();
        return true;
    }

    public function recordStart(): void
    {
        $this->cache->set('startedAt', time(), [], 0);
    }

    public function recordResult(bool $success): void
    {
        $this->cache->remove('startedAt');
        if ($success) {
            $this->cache->set('lastSuccess', time(), [], 0);
        }
        $this->cache->set('lastCheckFailed', (int)!$success, [], 0);
    }

    public function getStatus(): array
    {
        $lastSuccess = $this->cache->get('lastSuccess');
        $lastCheck = is_int($lastSuccess) ? (new \DateTimeImmutable())->setTimestamp($lastSuccess) : null;
        if (!$this->enableManualChecks) {
            return [
                'state' => 'disabled',
                'active' => false,
                'canQueue' => false,
                'minutes' => 0,
                'lastSuccess' => $lastCheck,
                'startedAt' => null,
            ];
        }

        $minutes = 0;
        try {
            $queue = $this->queueManager->getQueue(CrawlLinksJob::QUEUE_NAME);
            $ready = $queue->countReady();
            if ($queue->countReserved() > 0) {
                $state = 'running';
            } elseif ($ready > 0) {
                // Doctrine counts scheduled retries as ready, but peek only exposes eligible jobs.
                $message = $queue->peek(1)[0] ?? null;
                if ($message === null) {
                    $state = 'retrying';
                } else {
                    $seconds = $this->eligibleSeconds($message);
                    $minutes = intdiv($seconds, 60);
                    $state = $seconds >= self::DELAY_THRESHOLD ? 'delayed' : 'waiting';
                }
            } else {
                // Failed messages are retained even after a later check succeeds.
                $failed = $this->cache->get('lastCheckFailed');
                if ($failed === false) {
                    $failed = $queue->countFailed() > 0;
                }
                $state = $failed ? 'failed' : 'ready';
            }
        } catch (\Exception $exception) {
            // Missing queue infrastructure must not make the stored findings inaccessible.
            $state = 'unavailable';
        }

        $startedAt = $state === 'running' ? $this->cache->get('startedAt') : null;

        return [
            'state' => $state,
            'active' => in_array($state, ['waiting', 'running', 'retrying', 'delayed'], true),
            'canQueue' => in_array($state, ['ready', 'failed'], true),
            'minutes' => $minutes,
            'lastSuccess' => $lastCheck,
            'startedAt' => is_int($startedAt) ? (new \DateTimeImmutable())->setTimestamp($startedAt) : null,
        ];
    }

    private function eligibleSeconds(Message $message): int
    {
        $key = $message->getIdentifier() . ':' . $message->getNumberOfReleases();
        $wait = $this->cache->get('eligibleJob');
        if (($wait['key'] ?? null) !== $key) {
            $this->cache->set('eligibleJob', ['key' => $key, 'since' => time()], [], 0);
            return 0;
        }

        return max(0, time() - $wait['since']);
    }
}
