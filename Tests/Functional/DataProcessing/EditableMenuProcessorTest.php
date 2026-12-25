<?php

declare(strict_types=1);

namespace WEBcoast\EditableMenus\Tests\Functional\DataProcessing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Renders pages in the frontend with the data processor "editable-menu".
 *
 * The templates print each menu variable that is not empty as "name:[title|link(child title|child link)];".
 */
final class EditableMenuProcessorTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webcoast/editable-menus',
        __DIR__ . '/../Fixtures/Extensions/test_menus',
    ];

    private const FOOTER_MENU = 'menuFooter:[Jobs|/jobs][Imprint|/imprint][Contact|/contact];';

    protected function setUp(): void
    {
        parent::setUp();

        $siteConfigurationPath = $this->instancePath . '/typo3conf/sites/main';
        GeneralUtility::mkdir_deep($siteConfigurationPath);
        file_put_contents($siteConfigurationPath . '/config.yaml', <<<YAML
            rootPageId: 1
            base: 'https://example.com/'
            languages:
              -
                title: English
                enabled: true
                languageId: 0
                base: /
                locale: en_US.UTF-8
                navigationTitle: English
                flag: us
            YAML);

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
    }

    public static function pageObjects(): iterable
    {
        yield 'FLUIDTEMPLATE' => ['fluidtemplate', 12];
        yield 'PAGEVIEW' => ['pageview', 13];
    }

    #[Test]
    #[DataProvider('pageObjects')]
    public function menuIsRenderedInSelectedOrder(string $typoScriptFile, int $minimumTypo3Version): void
    {
        if ((new Typo3Version())->getMajorVersion() < $minimumTypo3Version) {
            self::markTestSkipped(sprintf('Requires TYPO3 %d or later.', $minimumTypo3Version));
        }

        self::assertSame(self::FOOTER_MENU, $this->render('10 = editable-menu
            10.menu = footer', typoScriptFile: $typoScriptFile));
    }

    #[Test]
    public function menuOfTheRootPageIsRenderedOnSubpages(): void
    {
        self::assertSame(self::FOOTER_MENU, $this->render('10 = editable-menu
            10.menu = footer', path: 'service/delivery'));
    }

    #[Test]
    public function menusAreNotRenderedWithoutDataProcessor(): void
    {
        self::assertSame('', $this->render(''));
    }

    #[Test]
    public function pagesHiddenInMenusCanBeExcluded(): void
    {
        self::assertSame('menuFooter:[Jobs|/jobs][Contact|/contact];', $this->render('10 = editable-menu
            10.menu = footer
            10.includeNotInMenu = 0'));
    }

    #[Test]
    public function levelsOfTheMenuConfigurationAreUsedByDefault(): void
    {
        self::assertSame('menuService:[Service|/service(Delivery|/service/delivery)];', $this->render('10 = editable-menu
            10.menu = service
            10.expandAll = 1'));
    }

    #[Test]
    public function levelsCanBeOverridden(): void
    {
        self::assertSame('menuService:[Service|/service];', $this->render('10 = editable-menu
            10.menu = service
            10.expandAll = 1
            10.levels = 1'));
    }

    #[Test]
    public function variableNameCanBeChanged(): void
    {
        self::assertSame(
            str_replace('menuFooter', 'customMenu', self::FOOTER_MENU),
            $this->render('10 = editable-menu
                10.menu = footer
                10.as = customMenu')
        );
    }

    #[Test]
    public function multipleMenusCanBeRendered(): void
    {
        self::assertSame(self::FOOTER_MENU . 'menuService:[Service|/service];', $this->render('10 = editable-menu
            10.menu = footer
            20 = editable-menu
            20.menu = service
            20.levels = 1'));
    }

    #[Test]
    public function menuIsNotRenderedIfTheConditionIsNotMet(): void
    {
        self::assertSame('', $this->render('10 = editable-menu
            10.menu = footer
            10.if.isTrue = 0'));
    }

    #[Test]
    public function menuWithoutPagesIsEmpty(): void
    {
        self::assertSame('', $this->render('10 = editable-menu
            10.menu = footer_lower'));
    }

    #[Test]
    public function disabledMenuIsEmpty(): void
    {
        self::assertSame('', $this->render('10 = editable-menu
            10.menu = disabled'));
    }

    #[Test]
    public function missingMenuOptionThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796369943);

        $this->render('10 = editable-menu');
    }

    #[Test]
    public function unknownMenuThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796369944);

        $this->render('10 = editable-menu
            10.menu = unknown');
    }

    #[Test]
    public function workspacePreviewShowsTheMenuOfTheWorkspaceVersion(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/workspace.csv');
        $dataProcessing = '10 = editable-menu
            10.menu = footer';

        self::assertSame(
            'menuFooter:[Contact|/contact];',
            $this->render($dataProcessing, context: (new InternalRequestContext())->withBackendUserId(1)->withWorkspaceId(1))
        );
        self::assertSame(self::FOOTER_MENU, $this->render($dataProcessing));
    }

    private function render(
        string $dataProcessing,
        string $path = '',
        string $typoScriptFile = 'fluidtemplate',
        ?InternalRequestContext $context = null,
    ): string {
        $this->setUpFrontendRootPage(1, ['EXT:test_menus/Configuration/TypoScript/' . $typoScriptFile . '.typoscript']);
        $this->addTypoScriptToTemplateRecord(1, "\npage.10.dataProcessing {\n" . $dataProcessing . "\n}\n");

        $response = $this->executeFrontendSubRequest(new InternalRequest('https://example.com/' . $path), $context);
        self::assertSame(200, $response->getStatusCode());

        return trim((string)$response->getBody());
    }
}
