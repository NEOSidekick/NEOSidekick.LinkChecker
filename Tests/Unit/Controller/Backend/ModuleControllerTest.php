<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Tests\Unit\Controller\Backend;

use NEOSidekick\LinkChecker\Controller\Backend\ModuleController;
use NEOSidekick\LinkChecker\Domain\Model\ResultItem;
use NEOSidekick\LinkChecker\Domain\Model\ResultItemRepositoryInterface;
use NEOSidekick\LinkChecker\Infrastructure\BackendStatisticsService;
use NEOSidekick\LinkChecker\Infrastructure\CrawlQueueService;
use NEOSidekick\LinkChecker\Infrastructure\SitePageCountService;
use Neos\Error\Messages\Message;
use Neos\Flow\I18n\Configuration;
use Neos\Flow\I18n\Formatter\NumberFormatter;
use Neos\Flow\I18n\Service as LocalizationService;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Mvc\Controller\ControllerContext;
use Neos\Flow\Mvc\FlashMessage\FlashMessageContainer;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Persistence\PersistenceManagerInterface;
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

    public function testActionOnAFindingThatIsGoneWarnsAndReturnsToTheSameList(): void
    {
        $this->expectMessage('flash.outdated', null, Message::SEVERITY_WARNING, null)
            ->deleteAction('gone', ['statusCode' => '404', 'submissionFailed' => '1']);
    }

    public function testGroupActionReportsHowManyFindingsChanged(): void
    {
        $repository = $this->createMock(ResultItemRepositoryInterface::class);
        $repository->expects(self::exactly(2))->method('ignore');

        $this->expectMessage('flash.ignored', 2, null, $repository)
            ->ignoreGroupAction('a,b', ['statusCode' => '404']);
    }

    private function expectMessage(
        string $translationId,
        ?int $quantity,
        ?string $severity,
        ?ResultItemRepositoryInterface $repository
    ): ModuleController {
        $controller = $this->getMockBuilder(ModuleController::class)
            ->onlyMethods(['addFlashMessage', 'redirect'])
            ->getMock();
        $translator = $this->createMock(Translator::class);
        $translator->expects(self::once())->method('translateById')
            ->with($translationId, self::anything(), $quantity)->willReturn('Message');
        $controller->expects(self::once())->method('addFlashMessage')
            ->with(...($severity === null ? ['Message'] : ['Message', '', $severity]));
        $controller->expects(self::once())->method('redirect')->with('index', null, null, ['statusCode' => '404']);
        $persistence = $this->createMock(PersistenceManagerInterface::class);
        $persistence->method('getObjectByIdentifier')->willReturn($repository === null ? null : new ResultItem());
        $localization = $this->createMock(LocalizationService::class);
        $localization->method('getConfiguration')->willReturn(new Configuration('en'));
        $numbers = $this->createMock(NumberFormatter::class);
        $numbers->method('formatDecimalNumber')->willReturnCallback(static fn (int $number): string => (string)$number);
        $this->inject($controller, 'translator', $translator);
        $this->inject($controller, 'persistenceManager', $persistence);
        $this->inject($controller, 'resultItemRepository', $repository ?? $this->createMock(ResultItemRepositoryInterface::class));
        $this->inject($controller, '_localizationService', $localization);
        $this->inject($controller, 'numberFormatter', $numbers);

        return $controller;
    }
}
