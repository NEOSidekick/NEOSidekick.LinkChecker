<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Controller\Backend;

use NEOSidekick\LinkChecker\Domain\Model\ResultItem;
use NEOSidekick\LinkChecker\Domain\Model\ResultItemRepositoryInterface;
use NEOSidekick\LinkChecker\Infrastructure\BackendStatisticsService;
use NEOSidekick\LinkChecker\Infrastructure\CrawlQueueService;
use NEOSidekick\LinkChecker\Infrastructure\SitePageCountService;
use NEOSidekick\LinkChecker\Presentation\AssistantBatch;
use NEOSidekick\LinkChecker\Presentation\GroupedResultItemListView;
use NEOSidekick\LinkChecker\Presentation\LinkHealthScoreService;
use NEOSidekick\LinkChecker\Presentation\ResultItemFilterOptionView;
use NEOSidekick\LinkChecker\Presentation\ResultItemGroupChildView;
use NEOSidekick\LinkChecker\Presentation\ResultItemGroupView;
use NEOSidekick\LinkChecker\Presentation\ResultItemGroupingService;
use NEOSidekick\LinkChecker\Presentation\ResultItemView;
use NEOSidekick\LinkChecker\Presentation\ResultItemViewFactory;
use Neos\Error\Messages\Message;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Formatter\NumberFormatter;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Package\PackageManager;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;

/**
 * @Flow\Scope("singleton")
 */
class ModuleController extends AbstractModuleController
{
    private const LIST_ARGUMENTS = ['showResults', 'groupBy', 'targetType', 'domain', 'statusCode', 'impact', 'limit'];

    protected $defaultViewObjectName = FusionView::class;

    /**
     * @Flow\Inject
     */
    protected PackageManager $packageManager;

    /**
     * @var ResultItemRepositoryInterface
     * @Flow\Inject
     */
    protected $resultItemRepository;

    /**
     * @var ResultItemViewFactory
     * @Flow\Inject
     */
    protected $resultItemViewFactory;

    /**
     * @var ResultItemGroupingService
     * @Flow\Inject
     */
    protected $resultItemGroupingService;

    /**
     * @var LinkHealthScoreService
     * @Flow\Inject
     */
    protected $linkHealthScoreService;

    /**
     * @var CrawlQueueService
     * @Flow\Inject
     */
    protected $crawlQueueService;

    /**
     * @var SitePageCountService
     * @Flow\Inject
     */
    protected $sitePageCountService;

    /**
     * @var BackendStatisticsService
     * @Flow\Inject
     */
    protected $backendStatisticsService;

    /**
     * @var Translator
     * @Flow\Inject
     */
    protected $translator;

    /**
     * @var NumberFormatter
     * @Flow\Inject
     */
    protected $numberFormatter;

    /**
     * @Flow\InjectConfiguration(path="backend.resultLimit")
     */
    protected int $resultLimit = 200;

    public function indexAction(
        string $groupBy = ResultItemGroupingService::MODE_TARGET,
        string $targetType = 'all',
        string $domain = 'all',
        string $statusCode = 'all',
        string $impact = ResultItemGroupingService::IMPACT_ALL,
        int $limit = 0,
        bool $highImpactOnly = false,
        bool $showResults = false,
        bool $submissionFailed = false
    ): void
    {
        $status = $this->crawlQueueService->getStatus();
        if ($submissionFailed && $status['canQueue']) {
            $status['state'] = 'unavailable';
            $status['canQueue'] = false;
        }
        $this->view->assign('queueStatus', $status);
        $flashMessages = $this->controllerContext->getFlashMessageContainer()->getMessagesAndFlush();
        if ($status['active']) {
            $totalRows = $this->backendStatisticsService->create()['totalRows'];
            $hasPreviousResults = $status['state'] !== 'running' && $totalRows > 0;
            if (!$showResults || !$hasPreviousResults) {
                $this->view->assignMultiple([
                    'progress' => true,
                    'hasPreviousResults' => $hasPreviousResults,
                    'foundSoFar' => $status['state'] === 'running' && $status['startedAt'] !== null
                        ? $this->translate('check.running.progress', [$this->formatNumber($totalRows)], $totalRows)
                        : null,
                    'flashMessages' => $flashMessages,
                ]);
                return;
            }
        }

        $statistics = $this->backendStatisticsService->create();
        if ($statistics['totalRows'] === 0) {
            $this->view->assignMultiple([
                'links' => [],
                'groupedLinks' => ['hasStoredResults' => false],
                'flashMessages' => $flashMessages,
            ]);
            return;
        }

        $limit = $this->normalizeResultLimit($limit);
        $activeImpact = $highImpactOnly && $impact === ResultItemGroupingService::IMPACT_ALL
            ? ResultItemGroupingService::IMPACT_3_PLUS
            : $impact;
        $hasAssistant = $this->packageManager->isPackageAvailable('NEOSidekick.AiAssistant');
        $fetchLimit = $hasAssistant ? max($limit, AssistantBatch::MAX_FINDINGS) : $limit;
        $resultItems = $this->resultItemRepository->findFilteredNonIgnored($fetchLimit, $targetType, $domain, $statusCode, $activeImpact);
        $totalListResultCount = $this->resultItemRepository->countFilteredNonIgnored($targetType, $domain, $statusCode, $activeImpact);

        $fetchedLinks = array_map(
            fn (ResultItem $resultItem) => $this->resultItemViewFactory->create($resultItem, $this->controllerContext),
            $resultItems->toArray()
        );

        $group = fn (array $rows) => $this->resultItemGroupingService->group(
            $rows,
            $groupBy,
            $targetType,
            $domain,
            $statusCode,
            $activeImpact,
            $activeImpact === ResultItemGroupingService::IMPACT_ALL
        );
        $links = array_slice($fetchedLinks, 0, $limit);
        $groupedLinks = $group($links);
        $assistantBatch = null;
        if ($hasAssistant && $groupedLinks->hasResults()) {
            $batchList = count($fetchedLinks) > $limit ? $group($fetchedLinks) : $groupedLinks;
            $assistantBatch = AssistantBatch::create($batchList, $totalListResultCount);
        }

        $this->view->assignMultiple([
            'links' => $links,
            'groupedLinks' => $this->serializeGroupedLinks(
                $groupedLinks,
                $this->linkHealthScoreService->createFromAffectedSourcePageCount(
                    $statistics['affectedBrokenSourcePageCount'],
                    $this->sitePageCountService->countTotalVisibleDocumentPages()
                ),
                $limit,
                $statistics,
                $totalListResultCount,
                $assistantBatch
            ),
            'flashMessages' => $flashMessages,
        ]);
    }

    private function normalizeResultLimit(int $limit): int
    {
        if ($limit <= 0) {
            return max(1, $this->resultLimit);
        }

        return $limit;
    }

    private function serializeGroupedLinks(
        GroupedResultItemListView $groupedLinks,
        array $healthScore,
        int $limit,
        array $statistics,
        int $totalListResultCount,
        ?array $assistantBatch
    ): array
    {
        $groups = $groupedLinks->getGroups();
        $totalResultCount = $totalListResultCount;
        $loadedResultCount = min($groupedLinks->getRawCount(), $totalResultCount);
        $nextLimit = min($limit + max(1, $this->resultLimit), $totalResultCount);
        $hasMoreResults = $totalResultCount > $loadedResultCount && $nextLimit > $limit;

        $listArguments = array_filter([
            'showResults' => $this->request->hasArgument('showResults') ? 1 : null,
            'groupBy' => $groupedLinks->getActiveMode(),
            'targetType' => $groupedLinks->getActiveTargetType(),
            'domain' => $groupedLinks->getActiveDomain(),
            'statusCode' => $groupedLinks->getActiveStatusCode(),
            'impact' => $groupedLinks->getActiveImpact(),
            'limit' => $limit,
        ], static fn ($value) => $value !== null);
        $groupTotals = $hasMoreResults ? $this->resultItemRepository->countFilteredNonIgnoredByGroup(
            $groupedLinks->getActiveMode(),
            $groupedLinks->getActiveTargetType(),
            $groupedLinks->getActiveDomain(),
            $groupedLinks->getActiveStatusCode(),
            $groupedLinks->getActiveImpact()
        ) : [];

        return [
            'groups' => $this->serializeGroups($groups, $groupedLinks->getActiveMode(), $groupTotals),
            'listArguments' => $listArguments,
            'activeFilters' => $this->createActiveFilters($groupedLinks, $statistics),
            'assistantBatch' => $assistantBatch,
            'modeOptions' => array_map(
                fn (ResultItemFilterOptionView $option) => $this->serializeOption($option, [
                    'groupBy' => $option->getIdentifier(),
                    'targetType' => $groupedLinks->getActiveTargetType(),
                    'domain' => $groupedLinks->getActiveDomain(),
                    'statusCode' => $groupedLinks->getActiveStatusCode(),
                    'impact' => $groupedLinks->getActiveImpact(),
                ], false),
                $groupedLinks->getModeOptions()
            ),
            'targetTypeOptions' => array_map(
                fn (ResultItemFilterOptionView $option) => $this->serializeOption($option, [
                    'groupBy' => $groupedLinks->getActiveMode(),
                    'targetType' => $option->getIdentifier(),
                    'domain' => $groupedLinks->getActiveDomain(),
                    'statusCode' => $groupedLinks->getActiveStatusCode(),
                    'impact' => $groupedLinks->getActiveImpact(),
                ], true),
                $this->createTargetTypeOptionsFromStatistics($statistics)
            ),
            'domainOptions' => array_map(
                fn (ResultItemFilterOptionView $option) => $this->serializeOption($option, [
                    'groupBy' => $groupedLinks->getActiveMode(),
                    'targetType' => $groupedLinks->getActiveTargetType(),
                    'domain' => $option->getIdentifier(),
                    'statusCode' => $groupedLinks->getActiveStatusCode(),
                    'impact' => $groupedLinks->getActiveImpact(),
                ], true),
                $this->createDomainOptionsFromStatistics($statistics)
            ),
            'statusOptions' => array_map(
                fn (ResultItemFilterOptionView $option) => $this->serializeOption($option, [
                    'groupBy' => $groupedLinks->getActiveMode(),
                    'targetType' => $groupedLinks->getActiveTargetType(),
                    'domain' => $groupedLinks->getActiveDomain(),
                    'statusCode' => $option->getIdentifier(),
                    'impact' => $groupedLinks->getActiveImpact(),
                ], true),
                $this->createStatusOptionsFromStatistics($statistics)
            ),
            'impactOptions' => array_map(
                fn (ResultItemFilterOptionView $option) => $this->serializeOption($option, [
                    'groupBy' => $groupedLinks->getActiveMode(),
                    'targetType' => $groupedLinks->getActiveTargetType(),
                    'domain' => $groupedLinks->getActiveDomain(),
                    'statusCode' => $groupedLinks->getActiveStatusCode(),
                    'impact' => $option->getIdentifier(),
                ], true),
                $this->createImpactOptionsFromStatistics($statistics)
            ),
            'resetUri' => $this->createModuleIndexUri([]),
            'loadMoreUri' => $hasMoreResults ? $this->createModuleIndexUri([
                'groupBy' => $groupedLinks->getActiveMode(),
                'targetType' => $groupedLinks->getActiveTargetType(),
                'domain' => $groupedLinks->getActiveDomain(),
                'statusCode' => $groupedLinks->getActiveStatusCode(),
                'impact' => $groupedLinks->getActiveImpact(),
                'limit' => $nextLimit,
            ]) : null,
            'healthScore' => $healthScore,
            'summaryItems' => $this->createSummaryItemsFromStatistics($statistics),
            'activeMode' => $groupedLinks->getActiveMode(),
            'activeTargetType' => $groupedLinks->getActiveTargetType(),
            'activeDomain' => $groupedLinks->getActiveDomain(),
            'activeStatusCode' => $groupedLinks->getActiveStatusCode(),
            'activeImpact' => $groupedLinks->getActiveImpact(),
            'rawCount' => $groupedLinks->getRawCount(),
            'loadedResultCount' => $this->formatNumber($loadedResultCount),
            'totalResultCount' => $totalResultCount,
            'totalResultLabel' => $this->formatNumber($totalResultCount),
            'resultLimit' => $limit,
            'resultLimitIncrement' => $this->formatNumber(max(0, $nextLimit - $loadedResultCount)),
            'hasMoreResults' => $hasMoreResults,
            'groupCount' => $groupedLinks->getGroupCount(),
            'hasResults' => $groupedLinks->hasResults(),
            'hasStoredResults' => $statistics['totalRows'] > 0,
            'hasActiveFilters' => $groupedLinks->hasActiveFilters(),
            'hasMultipleDomains' => \count($statistics['domainIssueCounts']) > 1,
        ];
    }

    /**
     * @param array<ResultItemGroupView> $groups
     * @param array<string, int> $groupTotals Row counts in the database, only needed while rows are still missing
     */
    private function serializeGroups(array $groups, string $mode, array $groupTotals): array
    {
        $serializedGroups = [];

        foreach ($groups as $group) {
            $serializedGroups[] = $this->serializeGroup($group, $mode, $groupTotals);
        }

        return $serializedGroups;
    }

    /**
     * @return array<array{translationId: string, valueTranslationId: string|null, value: string}>
     */
    private function createActiveFilters(GroupedResultItemListView $groupedLinks, array $statistics): array
    {
        $activeFilters = [];
        $statusCode = $groupedLinks->getActiveStatusCode();
        // A status without any finding is missing in the statistics, but can still be filtered by through the URL.
        $statusOption = new ResultItemFilterOptionView(
            $statusCode,
            $this->statusFallbackLabel((int)$statusCode),
            $this->statusFilterTranslationId($statusCode),
            0
        );
        foreach ([
            ['filter.targetType', $groupedLinks->getActiveTargetType(), $this->createTargetTypeOptionsFromStatistics($statistics)],
            ['filter.domain', $groupedLinks->getActiveDomain(), []],
            ['filter.status', $statusCode, [$statusOption]],
            ['filter.impact', $groupedLinks->getActiveImpact(), $this->createImpactOptionsFromStatistics($statistics)],
        ] as [$translationId, $value, $options]) {
            if ($value === 'all') {
                continue;
            }
            $option = current(array_filter(
                $options,
                static fn (ResultItemFilterOptionView $option) => $option->getIdentifier() === $value
            )) ?: null;
            $activeFilters[] = [
                'translationId' => $translationId,
                'valueTranslationId' => $option?->getTranslationId(),
                'value' => $option?->getLabel() ?? $value,
            ];
        }

        return $activeFilters;
    }

    private function createSummaryItemsFromStatistics(array $statistics): array
    {
        $summaryItems = [
            [
                'label' => 'Groups',
                'translationId' => 'summary.groups',
                'value' => $statistics['totalIssues'],
                'icon' => 'fas fa-link',
            ],
            [
                'label' => 'Rows',
                'translationId' => 'summary.rows',
                'value' => $statistics['totalRows'],
                'icon' => 'fas fa-unlink',
            ],
        ];

        foreach ($this->createTargetTypeOptionsFromStatistics($statistics) as $option) {
            if ($option->getIdentifier() === 'all' || $option->getCount() === 0) {
                continue;
            }

            $summaryItems[] = [
                'label' => $option->getLabel(),
                'translationId' => $option->getTranslationId(),
                'value' => $option->getCount(),
                'icon' => $this->summaryIconForTargetType($option->getIdentifier()),
            ];
        }

        return array_map(
            fn (array $item) => $item + ['valueLabel' => $this->formatNumber($item['value'])],
            $summaryItems
        );
    }

    /**
     * @return array<ResultItemFilterOptionView>
     */
    private function createTargetTypeOptionsFromStatistics(array $statistics): array
    {
        $counts = $statistics['targetTypeIssueCounts'];

        return [
            new ResultItemFilterOptionView('all', 'All target types', 'filter.allTargetTypes', $statistics['totalIssues']),
            new ResultItemFilterOptionView('internalNode', 'Internal node', 'targetType.internalNode', $counts['internalNode'] ?? 0),
            new ResultItemFilterOptionView('externalUrl', 'External URL', 'targetType.externalUrl', $counts['externalUrl'] ?? 0),
            new ResultItemFilterOptionView('otherProtocol', 'Other protocol', 'targetType.otherProtocol', $counts['otherProtocol'] ?? 0),
        ];
    }

    /**
     * @return array<ResultItemFilterOptionView>
     */
    private function createDomainOptionsFromStatistics(array $statistics): array
    {
        $options = [new ResultItemFilterOptionView('all', 'All domains', 'filter.allDomains', $statistics['totalIssues'])];
        foreach ($statistics['domainIssueCounts'] as $domain => $count) {
            $options[] = new ResultItemFilterOptionView((string)$domain, (string)$domain, null, $count);
        }

        return $options;
    }

    /**
     * @return array<ResultItemFilterOptionView>
     */
    private function createStatusOptionsFromStatistics(array $statistics): array
    {
        $options = [new ResultItemFilterOptionView('all', 'All statuses', 'filter.allStatuses', $statistics['totalIssues'])];
        foreach ($statistics['statusIssueCounts'] as $statusCode => $count) {
            $options[] = new ResultItemFilterOptionView(
                (string)$statusCode,
                $this->statusFallbackLabel((int)$statusCode),
                $this->statusFilterTranslationId((string)$statusCode),
                $count
            );
        }

        return $options;
    }

    /**
     * @return array<ResultItemFilterOptionView>
     */
    private function createImpactOptionsFromStatistics(array $statistics): array
    {
        $counts = $statistics['impactIssueCounts'];

        return [
            new ResultItemFilterOptionView(ResultItemGroupingService::IMPACT_ALL, 'All impact', 'filter.impact.all', $statistics['totalIssues']),
            new ResultItemFilterOptionView(ResultItemGroupingService::IMPACT_10_PLUS, '10+ pages', 'filter.impact.10Plus', $counts[ResultItemGroupingService::IMPACT_10_PLUS] ?? 0),
            new ResultItemFilterOptionView(ResultItemGroupingService::IMPACT_3_PLUS, '3+ pages', 'filter.impact.3Plus', $counts[ResultItemGroupingService::IMPACT_3_PLUS] ?? 0),
            new ResultItemFilterOptionView(ResultItemGroupingService::IMPACT_LOW, '1-2 pages', 'filter.impact.low', $counts[ResultItemGroupingService::IMPACT_LOW] ?? 0),
        ];
    }

    private function statusFilterTranslationId(string $statusCode): string
    {
        return match ($statusCode) {
            '490' => 'filter.status.490',
            default => 'error.' . $statusCode,
        };
    }

    private function summaryIconForTargetType(string $targetType): string
    {
        return match ($targetType) {
            'internalNode' => 'fas fa-sitemap',
            'externalUrl' => 'fas fa-external-link-alt',
            'otherProtocol' => 'fas fa-plug',
            default => 'fas fa-link',
        };
    }

    private function serializeOption(ResultItemFilterOptionView $option, array $arguments, bool $showCount): array
    {
        return [
            'identifier' => $option->getIdentifier(),
            'label' => $option->getLabel(),
            'translationId' => $option->getTranslationId(),
            'count' => $this->formatNumber($option->getCount()),
            'showCount' => $showCount,
            'uri' => $this->createModuleIndexUri($arguments),
        ];
    }

    private function createModuleIndexUri(array $arguments): string
    {
        return '?' . http_build_query([
            'moduleArguments' => [
                '@action' => 'index',
                'showResults' => $this->request->hasArgument('showResults') ? 1 : null,
                'groupBy' => $arguments['groupBy'] ?? ResultItemGroupingService::MODE_TARGET,
                'targetType' => $arguments['targetType'] ?? 'all',
                'domain' => $arguments['domain'] ?? 'all',
                'statusCode' => $arguments['statusCode'] ?? 'all',
                'impact' => $arguments['impact'] ?? ResultItemGroupingService::IMPACT_ALL,
                'limit' => $arguments['limit'] ?? max(1, $this->resultLimit),
            ],
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function serializeGroup(ResultItemGroupView $group, string $mode, array $groupTotals): array
    {
        $children = $group->getChildren();
        $loadedCount = $group->getOccurrenceCount();
        $firstItem = $children[0]->getLink()->getResultItem();
        $totalCount = $groupTotals[$this->resultItemRepository->groupTotalKey($firstItem, $mode)] ?? $loadedCount;
        $statusCode = $group->getStatusCode();
        $uri = $group->getUri();
        $uriIsValid = $uri !== null && $uri !== '' && $uri !== '#';

        $headerKind = null;
        $headerEditUri = null;
        $headerOpenUri = null;

        if ($mode === ResultItemGroupingService::MODE_TARGET) {
            if ($group->getTargetType() === 'internalNode' && $uriIsValid) {
                $headerKind = 'target';
                $headerEditUri = $uri;
            } elseif ($group->getTargetType() === 'externalUrl' && $uriIsValid) {
                $headerKind = 'target';
                $headerOpenUri = $uri;
            }
        } elseif ($mode === ResultItemGroupingService::MODE_SOURCE) {
            $headerKind = 'source';
            $firstChild = $children[0] ?? null;
            if ($firstChild instanceof ResultItemGroupChildView) {
                $sourceEditUri = $firstChild->getLink()->getSourceEditUri();
                if ($sourceEditUri !== null && $sourceEditUri !== '' && $sourceEditUri !== '#') {
                    $headerEditUri = $sourceEditUri;
                }
            }
            if ($uriIsValid) {
                $headerOpenUri = $uri;
            }
        }

        $showStatusInHeader = $statusCode !== null
            && \in_array($mode, [ResultItemGroupingService::MODE_TARGET, ResultItemGroupingService::MODE_STATUS], true);

        return [
            'key' => $group->getKey(),
            'label' => $mode === ResultItemGroupingService::MODE_SOURCE ? $this->knownSourceLabel($group->getLabel()) : $group->getLabel(),
            'uri' => $uri,
            'secondaryLabel' => $group->getSecondaryLabel(),
            'statusCode' => $statusCode,
            'statusTranslationId' => $this->statusBadgeTranslationId($statusCode),
            'statusFallbackLabel' => $statusCode !== null ? $this->statusFallbackLabel($statusCode) : null,
            'severity' => $this->groupSeverity($children, $statusCode),
            'targetType' => $group->getTargetType(),
            'mode' => $mode,
            'headerKind' => $headerKind,
            'headerEditUri' => $headerEditUri,
            'headerOpenUri' => $headerOpenUri,
            'showStatusInHeader' => $showStatusInHeader,
            'showSourceColumn' => $mode !== ResultItemGroupingService::MODE_SOURCE,
            'showTargetColumn' => $mode !== ResultItemGroupingService::MODE_TARGET,
            'showDomainPerRow' => $mode !== ResultItemGroupingService::MODE_DOMAIN,
            'children' => array_map(fn (ResultItemGroupChildView $child) => $this->serializeGroupChild($child), $children),
            'resultItemIds' => implode(',', array_filter(array_map(
                fn (ResultItemGroupChildView $child) => $this->persistenceManager->getIdentifierByObject($child->getLink()->getResultItem()),
                $children
            ))),
            'resultItemCount' => \count($children),
            'loadedCount' => $this->formatNumber($loadedCount),
            'totalCount' => $this->formatNumber($totalCount),
            'isPartial' => $totalCount > $loadedCount,
            'affectedSourceCount' => $group->getAffectedSourceCount(),
            'occurrenceCount' => $group->getOccurrenceCount(),
            'duplicateCount' => $group->getDuplicateCount(),
            'hasDuplicates' => $group->hasDuplicates(),
            'domainsLabel' => $group->getDomainsLabel(),
            'domainCount' => \count($group->domains),
            'lastCheckedAt' => $group->getLastCheckedAt(),
        ];
    }

    private function statusBadgeTranslationId(?int $statusCode): ?string
    {
        if ($statusCode === null) {
            return null;
        }

        return match ($statusCode) {
            490 => 'filter.status.490',
            default => 'error.' . $statusCode,
        };
    }

    private function statusFallbackLabel(int $statusCode): string
    {
        return $this->translate('error.unknown', [$statusCode]);
    }

    private function statusSeverity(?int $statusCode): string
    {
        if ($statusCode === null) {
            return 'neutral';
        }

        if ($statusCode === 490 || ($statusCode >= 300 && $statusCode < 400)) {
            return 'warning';
        }

        if ($statusCode === 0 || $statusCode >= 400) {
            return 'error';
        }

        return 'neutral';
    }

    /**
     * Severity follows the persisted classification so that auth walls, bot blocks, rate limits and
     * Cloudflare challenges are presented as warnings rather than hard errors.
     */
    private function severityForState(string $state): string
    {
        return $state === ResultItem::STATE_WARNING ? 'warning' : 'error';
    }

    /**
     * @param array<ResultItemGroupChildView> $children
     */
    private function groupSeverity(array $children, ?int $statusCode): string
    {
        if ($statusCode === null) {
            return $this->statusSeverity($statusCode);
        }

        $firstChild = $children[0] ?? null;
        if ($firstChild instanceof ResultItemGroupChildView) {
            return $this->severityForState($firstChild->getLink()->getState());
        }

        return $this->statusSeverity($statusCode);
    }

    private function serializeGroupChild(ResultItemGroupChildView $child): array
    {
        return [
            'link' => $this->serializeLink($child->getLink()),
            'occurrenceCount' => $child->getOccurrenceCount(),
            'duplicateCount' => $child->getDuplicateCount(),
            'hasDuplicates' => $child->hasDuplicates(),
        ];
    }

    private function serializeLink(ResultItemView $link): array
    {
        $statusCode = $link->getStatusCode();

        return [
            'resultItem' => $link->getResultItem(),
            'resultItemId' => $this->persistenceManager->getIdentifierByObject($link->getResultItem()),
            'domain' => $link->getDomain(),
            'sourceLabel' => $link->getSourceLabel(),
            'sourcePageLabel' => $this->sourcePageLabel($link),
            'sourceFrontendUri' => $link->getSourceFrontendUri() !== '#' ? $link->getSourceFrontendUri() : null,
            'sourceEditUri' => $link->getSourceEditUri(),
            'targetLabel' => $link->getTargetLabel(),
            'targetUri' => $link->getTargetUri(),
            'targetType' => $this->targetTypeForLink($link),
            'targetFallbackLabel' => $link->getTargetFallbackLabel(),
            'statusCode' => $statusCode,
            'statusTranslationId' => $this->statusBadgeTranslationId($statusCode),
            'statusFallbackLabel' => $this->statusFallbackLabel($statusCode),
            'severity' => $this->severityForState($link->getState()),
            'state' => $link->getState(),
            'checkedAt' => $link->getCheckedAt(),
        ];
    }

    private function sourcePageLabel(ResultItemView $link): string
    {
        $label = $this->knownSourceLabel($link->getSourceLabel());
        $domain = $link->getDomain();

        if ($domain !== '' && str_starts_with($label, $domain)) {
            $rest = ltrim(substr($label, \strlen($domain)), " >");
            return $rest !== '' ? $rest : '/';
        }

        return $label;
    }

    private function knownSourceLabel(string $label): string
    {
        return $label === '#' ? $this->translate('source.unknown') : $label;
    }

    private function targetTypeForLink(ResultItemView $link): string
    {
        $target = strtolower($link->getTargetFallbackLabel());

        if (str_starts_with($target, 'node://')) {
            return 'internalNode';
        }

        if (str_starts_with($target, 'http://') || str_starts_with($target, 'https://')) {
            return 'externalUrl';
        }

        return 'otherProtocol';
    }

    public function runAction(): void
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405, 'Method Not Allowed');
        }
        $submitted = $this->crawlQueueService->queueCrawl();
        $this->redirect('index', null, null, $submitted ? [] : ['submissionFailed' => true]);
    }

    /**
     * @param string $resultItem Persistence identifier. A newer check may have removed the item in the meantime.
     * @param array $list Filters and grouping of the list the editor came from
     */
    public function deleteAction(string $resultItem, array $list = []): void
    {
        $this->resolveGroupAction($resultItem, $list);
    }

    /**
     * @param string $resultItem Persistence identifier. A newer check may have removed the item in the meantime.
     * @param array $list Filters and grouping of the list the editor came from
     */
    public function ignoreAction(string $resultItem, array $list = []): void
    {
        $this->ignoreGroupAction($resultItem, $list);
    }

    /**
     * Mark every broken link in a group as fixed (removes the result items).
     *
     * @param string $resultItemIds Comma-separated persistence identifiers of the result items in the group
     * @param array $list Filters and grouping of the list the editor came from
     */
    public function resolveGroupAction(string $resultItemIds = '', array $list = []): void
    {
        $count = $this->applyToResultItems(
            $resultItemIds,
            fn (ResultItem $resultItem) => $this->resultItemRepository->remove($resultItem)
        );

        $this->addResultMessage('flash.resolved', $count);
        $this->redirectToList($list);
    }

    /**
     * Ignore every broken link in a group.
     *
     * @param string $resultItemIds Comma-separated persistence identifiers of the result items in the group
     * @param array $list Filters and grouping of the list the editor came from
     */
    public function ignoreGroupAction(string $resultItemIds = '', array $list = []): void
    {
        $count = $this->applyToResultItems(
            $resultItemIds,
            fn (ResultItem $resultItem) => $this->resultItemRepository->ignore($resultItem)
        );

        $this->addResultMessage('flash.ignored', $count);
        $this->redirectToList($list);
    }

    private function addResultMessage(string $translationId, int $count): void
    {
        if ($count === 0) {
            $this->addFlashMessage($this->translate('flash.outdated'), '', Message::SEVERITY_WARNING);
            return;
        }

        $this->addFlashMessage($this->translate($translationId, [$this->formatNumber($count)], $count));
    }

    private function redirectToList(array $list): void
    {
        $this->redirect('index', null, null, array_intersect_key($list, array_flip(self::LIST_ARGUMENTS)));
    }

    private function translate(string $id, array $arguments = [], ?int $quantity = null): string
    {
        return $this->translator->translateById($id, $arguments, $quantity, null, 'Modules', 'NEOSidekick.LinkChecker') ?? $id;
    }

    private function formatNumber(int $number): string
    {
        return $this->numberFormatter->formatDecimalNumber(
            $number,
            $this->_localizationService->getConfiguration()->getCurrentLocale()
        );
    }

    private function applyToResultItems(string $identifiers, callable $apply): int
    {
        $count = 0;

        foreach (explode(',', $identifiers) as $identifier) {
            $identifier = trim($identifier);
            if ($identifier === '') {
                continue;
            }

            $resultItem = $this->persistenceManager->getObjectByIdentifier($identifier, ResultItem::class);
            if ($resultItem instanceof ResultItem) {
                $apply($resultItem);
                $count++;
            }
        }

        return $count;
    }
}
