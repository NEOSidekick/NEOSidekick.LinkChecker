<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Tests\Unit\Infrastructure;

use NEOSidekick\LinkChecker\Infrastructure\DomainService;
use NEOSidekick\LinkChecker\Infrastructure\SitePageCountService;
use Neos\ContentRepository\Domain\Model\Node;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Repository\NodeDataRepository;
use Neos\ContentRepository\Domain\Service\Cache\FirstLevelNodeCache;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Service\ContentContext;

class SitePageCountServiceTest extends UnitTestCase
{
    public function testCountsOnlyReachableDocumentsWithOneLookupPerSite(): void
    {
        $domain = $this->createMock(Domain::class);
        $domains = $this->createMock(DomainService::class);
        $domains->method('findAllSitesPrimaryDomain')->willReturn([$domain]);

        $document = $this->createMock(NodeType::class);
        $document->method('isOfType')->with('Neos.Neos:Document')->willReturn(true);
        $page = function (string $path) use ($document): Node {
            $node = $this->getMockBuilder(Node::class)->disableOriginalConstructor()
                ->onlyMethods(['getPath', 'getNodeType', 'getChildNodes'])->getMock();
            $node->method('getPath')->willReturn($path);
            $node->method('getNodeType')->willReturn($document);
            $node->expects(self::never())->method('getChildNodes');
            return $node;
        };
        $context = $this->createMock(ContentContext::class);
        $context->method('getCurrentSiteNode')->willReturn($page('/sites/example'));
        $context->method('getFirstLevelNodeCache')->willReturn(new FirstLevelNodeCache());
        $factory = $this->createMock(ContextFactoryInterface::class);
        $factory->method('create')->willReturn($context);
        $repository = $this->createMock(NodeDataRepository::class);
        $repository->expects(self::once())->method('findByParentAndNodeTypeInContext')
            ->with('/sites/example', 'Neos.Neos:Document', $context, true)
            ->willReturn([
                $page('/sites/example/news/article'),
                $page('/sites/example/hidden/child'),
                $page('/sites/example/hidden/child/grandchild'),
                $page('/sites/example/news'),
            ]);

        $service = new SitePageCountService();
        $this->inject($service, 'domainService', $domains);
        $this->inject($service, 'contextFactory', $factory);
        $this->inject($service, 'nodeDataRepository', $repository);

        self::assertSame(3, $service->countTotalVisibleDocumentPages());
    }

    /** @test */
    public function countTotalVisibleDocumentPagesCreatesContextWithoutHiddenOrInaccessibleContent(): void
    {
        $site = $this->createMock(Site::class);

        $domain = $this->createMock(Domain::class);
        $domain->method('getSite')->willReturn($site);

        $domainService = $this->createMock(DomainService::class);
        $domainService->method('findAllSitesPrimaryDomain')->willReturn([$domain]);

        $context = $this->getMockBuilder(ContentContext::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCurrentSiteNode'])
            ->getMock();
        $context->method('getCurrentSiteNode')->willReturn(null);

        $contextFactory = $this->createMock(ContextFactoryInterface::class);
        $contextFactory
            ->expects(self::once())
            ->method('create')
            ->with(self::callback(static function (array $configuration) use ($site, $domain): bool {
                return $configuration['workspaceName'] === 'live'
                    && $configuration['currentSite'] === $site
                    && $configuration['currentDomain'] === $domain
                    && $configuration['invisibleContentShown'] === false
                    && $configuration['inaccessibleContentShown'] === false
                    && $configuration['removedContentShown'] === false;
            }))
            ->willReturn($context);

        $service = new SitePageCountService();
        $this->inject($service, 'domainService', $domainService);
        $this->inject($service, 'contextFactory', $contextFactory);

        self::assertSame(0, $service->countTotalVisibleDocumentPages());
    }
}
