<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Infrastructure;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Repository\NodeDataRepository;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Utility\NodePaths;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\ContentContext;

/**
 * @Flow\Scope("singleton")
 */
class SitePageCountService
{
    /** @Flow\Inject */
    protected NodeDataRepository $nodeDataRepository;

    /**
     * @Flow\Inject
     * @var DomainService
     */
    protected $domainService;

    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    private ?int $totalVisibleDocumentPageCount = null;

    public function countTotalVisibleDocumentPages(): int
    {
        if ($this->totalVisibleDocumentPageCount !== null) {
            return $this->totalVisibleDocumentPageCount;
        }

        $pageKeys = [];
        foreach ($this->domainService->findAllSitesPrimaryDomain() as $domain) {
            /** @var ContentContext $context */
            $context = $this->contextFactory->create([
                'workspaceName' => 'live',
                'currentSite' => $domain->getSite(),
                'currentDomain' => $domain,
                'invisibleContentShown' => false,
                'inaccessibleContentShown' => false,
                'removedContentShown' => false,
            ]);

            $siteNode = $context->getCurrentSiteNode();
            if ($siteNode === null) {
                continue;
            }

            $this->collectDocumentPageKeys($siteNode, $context, $pageKeys);
            $context->getFirstLevelNodeCache()->flush();
        }

        $this->totalVisibleDocumentPageCount = \count($pageKeys);
        return $this->totalVisibleDocumentPageCount;
    }

    public function countTotalLiveDocumentPages(): int
    {
        return $this->countTotalVisibleDocumentPages();
    }

    /**
     * @param array<string, true> $pageKeys
     */
    private function collectDocumentPageKeys(NodeInterface $siteNode, ContentContext $context, array &$pageKeys): void
    {
        $sitePath = $siteNode->getPath();
        if ($siteNode->getNodeType()->isOfType('Neos.Neos:Document')) {
            $pageKeys[$sitePath] = true;
        }

        $documents = $this->nodeDataRepository->findByParentAndNodeTypeInContext(
            $sitePath,
            'Neos.Neos:Document',
            $context,
            true
        );
        $paths = array_map(static fn (NodeInterface $node): string => $node->getPath(), $documents);
        // The repository filters individual nodes. Visit parents first to exclude entire hidden branches.
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $parentPath = NodePaths::getParentPath($path);
            if ($parentPath === $sitePath || isset($pageKeys[$parentPath])) {
                $pageKeys[$path] = true;
            }
        }
    }
}
