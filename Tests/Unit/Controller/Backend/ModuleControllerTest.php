<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Tests\Unit\Controller\Backend;

use NEOSidekick\LinkChecker\Controller\Backend\ModuleController;
use NEOSidekick\LinkChecker\Infrastructure\BackendStatisticsService;
use NEOSidekick\LinkChecker\Infrastructure\CrawlQueueService;
use NEOSidekick\LinkChecker\Infrastructure\SitePageCountService;
use Neos\Flow\Mvc\Controller\ControllerContext;
use Neos\Flow\Mvc\FlashMessage\FlashMessageContainer;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Tests\UnitTestCase;

class ModuleControllerTest extends UnitTestCase
{
    public function testEmptyDashboardPreservesFlashMessagesWithoutCountingPages(): void
    {
        $queue = $this->createMock(CrawlQueueService::class);
        $queue->method('getStatus')->willReturn(['active' => false]);
        $statistics = $this->createMock(BackendStatisticsService::class);
        $statistics->method('create')->willReturn(['totalRows' => 0]);
        $pages = $this->createMock(SitePageCountService::class);
        $pages->expects(self::never())->method('countTotalVisibleDocumentPages');
        $messages = $this->createMock(FlashMessageContainer::class);
        $messages->expects(self::once())->method('getMessagesAndFlush')->willReturn(['Done']);
        $context = $this->createMock(ControllerContext::class);
        $context->method('getFlashMessageContainer')->willReturn($messages);
        $view = $this->createMock(ViewInterface::class);
        $view->expects(self::once())->method('assignMultiple')->with(self::callback(
            static fn (array $values): bool => $values['groupedLinks']['hasStoredResults'] === false
                && $values['flashMessages'] === ['Done']
        ));

        $controller = new ModuleController();
        $packages = $this->createMock(PackageManager::class);
        $packages->expects(self::never())->method('isPackageAvailable');
        $this->inject($controller, 'packageManager', $packages);
        $this->inject($controller, 'crawlQueueService', $queue);
        $this->inject($controller, 'backendStatisticsService', $statistics);
        $this->inject($controller, 'sitePageCountService', $pages);
        $this->inject($controller, 'controllerContext', $context);
        $this->inject($controller, 'view', $view);
        $controller->indexAction();
    }
}
