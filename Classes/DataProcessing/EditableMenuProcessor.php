<?php

declare(strict_types=1);

namespace WEBcoast\EditableMenus\DataProcessing;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;
use TYPO3\CMS\Frontend\DataProcessing\MenuProcessor;
use WEBcoast\EditableMenus\Configuration\MenuConfiguration;

/**
 * Renders an editable menu with the core menu processor.
 *
 * The pages selected in the menu field of the current site's root page are passed to the
 * menu processor as `special = list`, so all its options (e.g. `levels`,
 * `expandAll`, `dataProcessing`) can be used as well.
 *
 * Example:
 *
 * dataProcessing.10 = editable-menu
 * dataProcessing.10 {
 *     menu = footer
 *     # optional, defaults to "menu" + the identifier in UpperCamelCase, e.g. "menuFooter"
 *     as = footerMenu
 *     # optional, defaults to the "levels" option of the menu configuration or 1
 *     levels = 2
 *     # optional, defaults to 1: show the selected pages even if they are hidden in menus
 *     includeNotInMenu = 0
 * }
 */
class EditableMenuProcessor implements DataProcessorInterface
{
    protected const MM_TABLE = 'tx_editablemenus_menu_pages_mm';

    public function __construct(
        protected readonly MenuConfiguration $menuConfiguration,
        protected readonly MenuProcessor $menuProcessor,
        protected readonly ConnectionPool $connectionPool,
        protected readonly Context $context,
    ) {}

    public function process(ContentObjectRenderer $cObj, array $contentObjectConfiguration, array $processorConfiguration, array $processedData): array
    {
        if (isset($processorConfiguration['if.']) && !$cObj->checkIf($processorConfiguration['if.'])) {
            return $processedData;
        }

        $menu = trim((string)$cObj->stdWrapValue('menu', $processorConfiguration));
        if ($menu === '') {
            throw new \InvalidArgumentException('The "editable-menu" data processor requires the option "menu" with a menu identifier, e.g. "footer".', 1796369943);
        }

        $menus = $this->menuConfiguration->getMenus();
        if (!array_key_exists($menu, $menus)) {
            throw new \InvalidArgumentException(sprintf('The menu "%s" is not configured. Configured menus: %s', $menu, implode(', ', array_keys($menus)) ?: 'none'), 1796369944);
        }

        $as = (string)$cObj->stdWrapValue('as', $processorConfiguration, 'menu' . GeneralUtility::underscoredToUpperCamelCase($menu));
        // An empty or disabled menu results in an empty list, like the core menu processor without menu items
        $processedData[$as] = [];

        if ($menus[$menu]['disabled'] ?? false) {
            return $processedData;
        }

        $rootPageId = $this->getSiteRootPageId($cObj);
        $pageIds = $rootPageId > 0 ? $this->getMenuPageIds($menu, $this->getWorkspaceVersionId($rootPageId)) : [];
        if ($pageIds === []) {
            return $processedData;
        }

        $menuProcessorConfiguration = $processorConfiguration;
        unset(
            $menuProcessorConfiguration['if.'],
            $menuProcessorConfiguration['menu'],
            $menuProcessorConfiguration['menu.'],
            $menuProcessorConfiguration['as.'],
        );
        $menuProcessorConfiguration['as'] = $as;
        $menuProcessorConfiguration['special'] = 'list';
        $menuProcessorConfiguration['special.'] = ['value' => implode(',', $pageIds)];
        if (!isset($menuProcessorConfiguration['levels']) && !isset($menuProcessorConfiguration['levels.'])) {
            $menuProcessorConfiguration['levels'] = (int)($menus[$menu]['levels'] ?? 1);
        }
        // The editor selected the pages explicitly, so they are shown even if they are hidden in menus ("nav_hide")
        if (!isset($menuProcessorConfiguration['includeNotInMenu']) && !isset($menuProcessorConfiguration['includeNotInMenu.'])) {
            $menuProcessorConfiguration['includeNotInMenu'] = 1;
        }

        return $this->menuProcessor->process($cObj, $contentObjectConfiguration, $menuProcessorConfiguration, $processedData);
    }

    protected function getSiteRootPageId(ContentObjectRenderer $cObj): int
    {
        $site = $cObj->getRequest()->getAttribute('site');

        return $site instanceof Site ? $site->getRootPageId() : 0;
    }

    /**
     * In a workspace, the relations of a changed root page are stored for its workspace version,
     * so the menu items have to be read with the uid of that version.
     */
    protected function getWorkspaceVersionId(int $pageId): int
    {
        $workspaceId = (int)$this->context->getPropertyFromAspect('workspace', 'id', 0);
        if ($workspaceId <= 0) {
            return $pageId;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll();
        $versionId = $queryBuilder
            ->select('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('t3ver_oid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('t3ver_wsid', $queryBuilder->createNamedParameter($workspaceId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT))
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return $versionId !== false ? (int)$versionId : $pageId;
    }

    /**
     * @return int[] The uids of the pages selected in the menu field of the root page, in their sorting order
     */
    protected function getMenuPageIds(string $menu, int $rootPageId): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::MM_TABLE);

        return array_map('intval', $queryBuilder
            ->select('uid_foreign')
            ->from(self::MM_TABLE)
            ->where(
                $queryBuilder->expr()->eq('uid_local', $queryBuilder->createNamedParameter($rootPageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('field_name', $queryBuilder->createNamedParameter($menu . '_menu'))
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchFirstColumn());
    }
}
