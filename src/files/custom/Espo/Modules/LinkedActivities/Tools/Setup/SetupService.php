<?php
/************************************************************************
 * This file is part of Linked Activities for EspoCRM.
 *
 * Copyright (C) 2026 Alexis SANTIN
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 ************************************************************************/


namespace Espo\Modules\LinkedActivities\Tools\Setup;

use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Modules\LinkedActivities\Tools\Options;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\Tools\EntityManager\NameUtil;
use Espo\Tools\LinkManager\Hook\HookProcessor as LinkHookProcessor;
use Espo\Tools\LinkManager\LinkManager;
use Espo\Tools\LinkManager\Params as LinkParams;
use Espo\Tools\LinkManager\Type as LinkType;
use ReflectionClass;
use Throwable;

/**
 * Creates and removes the many-to-many relationships between the activities (meetings, calls,
 * tasks, cases) and the records they can be linked to, as the Entity Manager would.
 *
 * A relationship created here is marked with the `linkedActivities` parameter on both of its
 * links. Only those are ever removed: a relationship created in the Entity Manager is shown,
 * but left alone. Removing a relationship keeps its table, so the links entered come back
 * when the same relationship is created again.
 *
 * The instance is rebuilt once, at the end, for the entity types involved. A failing step stops
 * the others with an error that names it; the fields and labels are tidied up on a best-effort
 * basis, with a warning in the log when that fails.
 */
class SetupService
{
    public const FLAG = 'linkedActivities';

    /** Activities that can be linked to several records. */
    public const SOURCE_LIST = ['Meeting', 'Call', 'Task', 'Case'];

    public const STATUS_NONE = 'none';
    public const STATUS_MANAGED = 'managed';
    public const STATUS_MANUAL = 'manual';
    public const STATUS_UNAVAILABLE = 'unavailable';

    /** Side panels in which the activities of each type are shown; null: shown as a relationship panel. */
    private const PANEL_MAP = [
        'Meeting' => ['activities', 'history'],
        'Call' => ['activities', 'history'],
        'Task' => ['tasks'],
        'Case' => null,
    ];

    private const ANCHOR_MAP = [
        'Meeting' => ['parent'],
        'Call' => ['parent'],
        'Task' => ['parent'],
        'Case' => ['contacts', 'account'],
    ];

    private const FORM_LAYOUT_LIST = ['detail', 'detailSmall'];

    private const LANGUAGE_PATH = 'custom/Espo/Custom/Resources/i18n';
    private const METADATA_PATH = 'custom/Espo/Custom/Resources/metadata';
    private const CONFIG_HIDDEN = 'linkedActivitiesHiddenList';

    private ?LinkManager $linkManager = null;
    private ?DeferredDataManager $deferredDataManager = null;

    public function __construct(
        private Metadata $metadata,
        private InjectableFactory $injectableFactory,
        private LayoutEditor $layoutEditor,
        private NameUtil $nameUtil,
        private DataManager $dataManager,
        private LanguageFactory $languageFactory,
        private Language $language,
        private Config $config,
        private FileManager $fileManager,
        private Log $log,
    ) {}

    /**
     * @return array{
     *     sourceList: string[],
     *     targetList: array<int, array{
     *         entityType: string,
     *         cells: array<string, array{status: string, link?: string, reason?: string}>
     *     }>,
     *     hiddenList: string[],
     *     enabled: bool,
     * }
     */
    public function getState(): array
    {
        $sourceList = $this->getSourceList();
        $targetList = [];

        foreach ($this->getTargetList() as $entityType) {
            $cells = [];

            foreach ($sourceList as $sourceType) {
                $cells[$sourceType] = $this->getCell($sourceType, $entityType);
            }

            $targetList[] = [
                'entityType' => $entityType,
                'cells' => $cells,
            ];
        }

        return [
            'sourceList' => $sourceList,
            'targetList' => $targetList,
            'hiddenList' => array_values(array_filter(
                $this->getConfiguredHiddenList(),
                fn ($entityType) => in_array($entityType, $this->getTargetList(), true) &&
                    $this->isHideable($entityType)
            )),
            'enabled' => $this->config->get(Options::ENABLED) !== false,
        ];
    }

    /**
     * @param mixed[] $list
     * @throws BadRequest
     */
    public function validateHiddenList(array $list): void
    {
        $targetList = $this->getTargetList();

        foreach ($list as $entityType) {
            if (!is_string($entityType) || !in_array($entityType, $targetList, true)) {
                throw new BadRequest("Bad entity type.");
            }
        }
    }

    /**
     * Rows the administrator does not want to see on the page. A row with a relationship stays
     * shown. Entity types no longer on the page (disabled, for instance) stay hidden.
     *
     * @param string[] $list
     * @throws BadRequest
     */
    public function setHiddenList(array $list): void
    {
        $this->validateHiddenList($list);

        $targetList = $this->getTargetList();
        $current = $this->getConfiguredHiddenList();

        $new = array_values(array_unique(array_merge(
            array_filter($current, fn ($entityType) => !in_array($entityType, $targetList, true)),
            array_filter($list, fn ($entityType) => $this->isHideable($entityType))
        )));

        sort($new);

        if ($new === $current) {
            return;
        }

        $configWriter = $this->injectableFactory->create(ConfigWriter::class);

        $new === [] ?
            $configWriter->remove(self::CONFIG_HIDDEN) :
            $configWriter->set(self::CONFIG_HIDDEN, $new);

        $configWriter->save();
    }

    /**
     * @return string[]
     */
    private function getConfiguredHiddenList(): array
    {
        $list = array_values(array_filter((array) ($this->config->get(self::CONFIG_HIDDEN) ?? []), 'is_string'));

        sort($list);

        return $list;
    }

    private function isHideable(string $entityType): bool
    {
        foreach ($this->getSourceList() as $sourceType) {
            $status = $this->getCell($sourceType, $entityType)['status'];

            if ($status === self::STATUS_MANAGED || $status === self::STATUS_MANUAL) {
                return false;
            }
        }

        return true;
    }

    /**
     * Makes the relationships created by the extension match the wanted ones. An activity entity
     * type left out of the list keeps its relationships.
     *
     * @param array<string, string[]> $wanted Target entity types by activity entity type.
     * @throws BadRequest
     * @throws Error
     */
    public function apply(array $wanted): void
    {
        $sourceList = $this->getSourceList();
        $targetList = $this->getTargetList();

        foreach ($wanted as $sourceType => $list) {
            if (!in_array($sourceType, $sourceList, true) || !is_array($list)) {
                throw new BadRequest("Bad activity entity type.");
            }

            foreach ($list as $entityType) {
                if (!in_array($entityType, $targetList, true)) {
                    throw new BadRequest("Bad entity type.");
                }

                if ($this->getCell($sourceType, $entityType)['status'] === self::STATUS_UNAVAILABLE) {
                    throw new BadRequest("$sourceType can't be linked to $entityType.");
                }
            }
        }

        $toRemove = [];
        $toCreate = [];

        foreach (array_keys($wanted) as $sourceType) {
            foreach ($targetList as $entityType) {
                $cell = $this->getCell($sourceType, $entityType);
                $isWanted = in_array($entityType, $wanted[$sourceType], true);

                if ($cell['status'] === self::STATUS_MANAGED && !$isWanted) {
                    $toRemove[] = [$sourceType, $cell['link'] ?? ''];
                }

                if ($cell['status'] === self::STATUS_NONE && $isWanted) {
                    $toCreate[] = [$sourceType, $entityType];
                }
            }
        }

        if ($toRemove === [] && $toCreate === []) {
            return;
        }

        $pathList = [];

        foreach ($toRemove as [$sourceType, $link]) {
            foreach ($this->getSideList($sourceType, $link) as [$itemEntityType, $name]) {
                $pathList[] = self::METADATA_PATH . "/entityDefs/$itemEntityType.json";
                $pathList[] = self::METADATA_PATH . "/clientDefs/$itemEntityType.json";

                if ($this->hasLogic($itemEntityType, $name)) {
                    $pathList[] = self::METADATA_PATH . "/logicDefs/$itemEntityType.json";
                }
            }
        }

        foreach ($toCreate as [$sourceType, $entityType]) {
            foreach ([$sourceType, $entityType] as $itemEntityType) {
                $pathList[] = self::METADATA_PATH . "/entityDefs/$itemEntityType.json";
                $pathList[] = self::METADATA_PATH . "/clientDefs/$itemEntityType.json";
            }
        }

        $this->checkWritable(array_values(array_unique($pathList)));

        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }

        $rebuildEntityTypeList = [];

        try {
            foreach ($toRemove as [$sourceType, $link]) {
                $this->runStep("removing $sourceType.$link", fn () => $this->removeLink($sourceType, $link));
            }

            foreach ($toCreate as [$sourceType, $entityType]) {
                $rebuildEntityTypeList[] = $sourceType;
                $rebuildEntityTypeList[] = $entityType;

                $this->runStep(
                    "linking $sourceType to $entityType",
                    fn () => $this->createLink($sourceType, $entityType)
                );
            }
        } finally {
            // Also after a failure: the relationships created so far need their tables.
            if ($this->deferredDataManager?->isRebuildRequested()) {
                $list = array_values(array_unique($rebuildEntityTypeList));

                $this->runStep('rebuilding (' . implode(', ', $list) . ')', fn () => $this->dataManager->rebuild($list));
            }

            $this->dataManager->clearCache();
        }
    }

    /**
     * Checks, before changing anything, that EspoCRM can write the metadata files involved: a
     * relationship whose two sides could not both be written would break the entities.
     *
     * @param string[] $pathList
     * @throws Error
     */
    private function checkWritable(array $pathList): void
    {
        $deniedList = [];

        foreach ($pathList as $path) {
            try {
                // An existing file: as EspoCRM does before writing, which may fix the
                // permissions of its own files. A missing one: its folder, or the nearest
                // existing parent, must be writable. Nothing is created here: an empty
                // metadata file would break the instance.
                $isWritable = $this->fileManager->isFile($path) ?
                    $this->fileManager->checkCreateFile($path) && $this->fileManager->isWritable($path) :
                    $this->fileManager->isWritable($path);
            } catch (Throwable) {
                $isWritable = false;
            }

            if (!$isWritable) {
                $deniedList[] = $path;
            }
        }

        if ($deniedList !== []) {
            throw new Error(
                'Linked Activities: EspoCRM cannot write ' . implode(', ', $deniedList) .
                '. Give these files and their folder to the user the web server runs as; nothing was changed.'
            );
        }
    }

    /**
     * Runs a step; an error names the step and its cause, so that the administrator sees it.
     *
     * @throws Error
     */
    private function runStep(string $label, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $this->log->error("Linked Activities: $label failed. " . $e->getMessage(), ['exception' => $e]);

            $cause = $e instanceof Error || $e instanceof BadRequest ?
                $e->getMessage() :
                get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';

            throw new Error("Linked Activities: $label failed. " . mb_substr($cause, 0, 400));
        }
    }

    /**
     * The Link Manager, with the rebuild it does after each relationship deferred, when possible.
     */
    private function getLinkManager(): LinkManager
    {
        if ($this->linkManager) {
            return $this->linkManager;
        }

        if ((new ReflectionClass(DataManager::class))->isFinal()) {
            /** @var LinkManager */
            return $this->linkManager = $this->injectableFactory->create(LinkManager::class);
        }

        $this->deferredDataManager = $this->injectableFactory->create(DeferredDataManager::class);

        $binding = BindingContainerBuilder::create()
            ->bindInstance(DataManager::class, $this->deferredDataManager)
            ->build();

        /** @var LinkManager */
        return $this->linkManager = $this->injectableFactory->createWithBinding(LinkManager::class, $binding);
    }

    /**
     * Removes every relationship created by the extension.
     *
     * @throws BadRequest
     * @throws Error
     */
    public function removeAll(): void
    {
        foreach (self::SOURCE_LIST as $sourceType) {
            foreach ($this->getManagedLinkList($sourceType) as $link) {
                $this->runStep("removing $sourceType.$link", fn () => $this->removeLink($sourceType, $link));
            }
        }

        $this->dataManager->clearCache();
    }

    /**
     * @return string[]
     */
    private function getSourceList(): array
    {
        return array_values(array_filter(
            self::SOURCE_LIST,
            fn ($entityType) =>
                $this->metadata->get(['scopes', $entityType, 'entity']) &&
                !$this->metadata->get(['scopes', $entityType, 'disabled'])
        ));
    }

    /**
     * Entity types whose records show activities: those with an Activities, History or Tasks panel.
     *
     * @return string[]
     */
    private function getTargetList(): array
    {
        /** @var array<string, array<string, mixed>> $scopes */
        $scopes = $this->metadata->get(['scopes']) ?? [];

        $list = [];

        foreach ($scopes as $entityType => $defs) {
            if (
                !is_string($entityType) ||
                $entityType === 'User' ||
                empty($defs['entity']) ||
                empty($defs['customizable']) ||
                !empty($defs['disabled'])
            ) {
                continue;
            }

            if ($this->getSidePanelList($entityType) === []) {
                continue;
            }

            $list[] = $entityType;
        }

        sort($list);

        return $list;
    }

    /**
     * @return string[]
     */
    private function getSidePanelList(string $entityType): array
    {
        $panels = $this->metadata->get(['clientDefs', $entityType, 'sidePanels', 'detail']) ?? [];

        $list = [];

        foreach (is_array($panels) ? $panels : [] as $panel) {
            $name = is_array($panel) ? ($panel['name'] ?? null) : $panel;

            if (in_array($name, ['activities', 'history', 'tasks'], true)) {
                $list[] = $name;
            }
        }

        return $list;
    }

    /**
     * @return array{status: string, link?: string, reason?: string}
     */
    private function getCell(string $sourceType, string $entityType): array
    {
        if ($sourceType === $entityType) {
            return ['status' => self::STATUS_UNAVAILABLE, 'reason' => 'same'];
        }

        /** @var array<string, string> $attendeeLinkMap */
        $attendeeLinkMap = $this->metadata->get(['scopes', $sourceType, 'attendeeLinkMap']) ?? [];

        if (array_key_exists($entityType, $attendeeLinkMap)) {
            return ['status' => self::STATUS_UNAVAILABLE, 'reason' => 'attendees'];
        }

        $panelList = self::PANEL_MAP[$sourceType] ?? null;

        if (
            $panelList !== null &&
            array_intersect($panelList, $this->getSidePanelList($entityType)) === []
        ) {
            return ['status' => self::STATUS_UNAVAILABLE, 'reason' => 'noPanel'];
        }

        $manualLink = null;

        foreach ($this->getLinkList($sourceType, $entityType) as $link => $isManaged) {
            if ($isManaged) {
                return ['status' => self::STATUS_MANAGED, 'link' => $link];
            }

            $manualLink ??= $link;
        }

        if ($manualLink !== null) {
            return ['status' => self::STATUS_MANUAL, 'link' => $manualLink];
        }

        return ['status' => self::STATUS_NONE];
    }

    /**
     * Custom many-to-many links from the activity entity type to the entity type.
     *
     * @return array<string, bool> Whether each link was created by the extension.
     */
    private function getLinkList(string $sourceType, string $entityType): array
    {
        /** @var array<string, array<string, mixed>> $links */
        $links = $this->metadata->get(['entityDefs', $sourceType, 'links']) ?? [];

        $list = [];

        foreach ($links as $link => $defs) {
            if (
                !is_string($link) ||
                ($defs['type'] ?? null) !== Entity::HAS_MANY ||
                empty($defs['relationName']) ||
                empty($defs['isCustom']) ||
                ($defs['entity'] ?? null) !== $entityType
            ) {
                continue;
            }

            $list[$link] = !empty($defs[self::FLAG]);
        }

        return $list;
    }

    /**
     * @return string[]
     */
    private function getManagedLinkList(string $sourceType): array
    {
        /** @var array<string, array<string, mixed>> $links */
        $links = $this->metadata->get(['entityDefs', $sourceType, 'links']) ?? [];

        $list = [];

        foreach ($links as $link => $defs) {
            if (is_string($link) && !empty($defs[self::FLAG]) && !empty($defs['isCustom'])) {
                $list[] = $link;
            }
        }

        return $list;
    }

    private function createLink(string $sourceType, string $entityType): void
    {
        $baseName = $this->getBaseName($entityType);

        $link = $this->findFreeLinkName($sourceType, lcfirst($this->plural($baseName)));
        $foreignLink = $this->findFreeLinkName($entityType, 'linked' . $this->plural($sourceType));
        $relationName = $this->findFreeRelationName('c' . $sourceType . $baseName);

        $finalLink = $this->getFinalLinkName($sourceType, $link);
        $finalForeignLink = $this->getFinalLinkName($entityType, $foreignLink);

        try {
            $this->getLinkManager()->create([
                'linkType' => 'manyToMany',
                'entity' => $sourceType,
                'link' => $link,
                'entityForeign' => $entityType,
                'linkForeign' => $foreignLink,
                'label' => $this->language->translateLabel($entityType, 'scopeNamesPlural'),
                'labelForeign' => $this->language->translateLabel($sourceType, 'linkLabels', 'LinkedActivities'),
                'relationName' => $relationName,
                'linkMultipleField' => true,
                'linkMultipleFieldForeign' => false,
                'audited' => false,
                'auditedForeign' => false,
            ]);

            if (
                $this->metadata->get(['entityDefs', $sourceType, 'links', $finalLink, 'entity']) !== $entityType ||
                $this->metadata->get(['entityDefs', $entityType, 'links', $finalForeignLink, 'foreign']) !== $finalLink
            ) {
                throw new Error("the link $sourceType.$finalLink was not created as expected.");
            }
        } catch (Throwable $e) {
            $this->undoPartialLink($sourceType, $finalLink, $entityType, $finalForeignLink);

            throw $e;
        }

        $this->metadata->set('entityDefs', $sourceType, [
            'links' => [
                $finalLink => [self::FLAG => true],
            ],
        ]);

        $this->metadata->set('entityDefs', $entityType, [
            'links' => [
                $finalForeignLink => [
                    self::FLAG => true,
                    'layoutRelationshipsDisabled' => self::PANEL_MAP[$sourceType] !== null,
                ],
            ],
        ]);

        // The Link Manager also records panel parameters under the names without the prefix.
        foreach ([[$sourceType, $link, $finalLink], [$entityType, $foreignLink, $finalForeignLink]] as $item) {
            [$itemEntityType, $name, $finalName] = $item;

            if (
                $name !== $finalName &&
                !$this->metadata->get(['entityDefs', $itemEntityType, 'links', $name]) &&
                $this->metadata->get(['clientDefs', $itemEntityType, 'relationshipPanels', $name]) !== null
            ) {
                $this->metadata->delete('clientDefs', $itemEntityType, ["relationshipPanels.$name"]);
            }
        }

        $this->metadata->save();

        $this->tryStep(
            "labels of $sourceType.$finalLink",
            fn () => $this->writeLabels($sourceType, $finalLink, $entityType, $finalForeignLink)
        );

        $ownFieldList = $this->getManagedLinkList($sourceType);

        foreach (self::FORM_LAYOUT_LIST as $layoutName) {
            $this->tryStep(
                "adding $sourceType.$finalLink to the $layoutName layout",
                fn () => $this->layoutEditor->addField(
                    $sourceType,
                    $layoutName,
                    $finalLink,
                    self::ANCHOR_MAP[$sourceType] ?? [],
                    $ownFieldList
                )
            );
        }

        if (self::PANEL_MAP[$sourceType] === null) {
            $this->tryStep(
                "adding the $entityType.$finalForeignLink panel",
                fn () => $this->layoutEditor->addRelationshipPanel($entityType, $finalForeignLink)
            );
        }
    }

    /**
     * After a failed creation, removes the side or sides of the relationship already written: a
     * link whose other side is missing breaks the queries of its entity. The names were free
     * before the attempt, so whatever is found under them comes from it.
     */
    private function undoPartialLink(string $sourceType, string $link, string $entityType, string $foreignLink): void
    {
        $changed = false;

        foreach ([[$sourceType, $link, $entityType], [$entityType, $foreignLink, $sourceType]] as $item) {
            [$itemEntityType, $name, $otherEntityType] = $item;

            $defs = $this->metadata->get(['entityDefs', $itemEntityType, 'links', $name]);

            if (!is_array($defs) || empty($defs['isCustom']) || ($defs['entity'] ?? null) !== $otherEntityType) {
                continue;
            }

            $this->metadata->delete('entityDefs', $itemEntityType, ["fields.$name", "links.$name"]);
            $this->metadata->delete('clientDefs', $itemEntityType, ["relationshipPanels.$name"]);
            $changed = true;
        }

        if (!$changed) {
            return;
        }

        try {
            $this->metadata->save();
        } catch (Throwable $e) {
            $this->log->error(
                "Linked Activities: could not undo the partial link $sourceType.$link. " . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Runs a tidying step; a failure is logged as a warning and does not stop the others.
     */
    private function tryStep(string $label, callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $this->log->warning("Linked Activities: $label failed. " . $e->getMessage(), ['exception' => $e]);
        }
    }

    private function removeLink(string $sourceType, string $link): void
    {
        /** @var ?array<string, mixed> $defs */
        $defs = $this->metadata->get(['entityDefs', $sourceType, 'links', $link]);

        if (!$defs || empty($defs[self::FLAG]) || empty($defs['isCustom'])) {
            return;
        }

        $entityType = $defs['entity'] ?? null;
        $foreignLink = $defs['foreign'] ?? null;
        $sideList = $this->getSideList($sourceType, $link);

        foreach ($sideList as [$itemEntityType, $name]) {
            $this->layoutEditor->removeEverywhere($itemEntityType, $name);
        }

        // Not with the Link Manager: it rewrites the logicDefs files of both entity types even
        // when they hold nothing for the link, and fails when one of them cannot be written.
        foreach ($sideList as [$itemEntityType, $name]) {
            if ($this->hasLogic($itemEntityType, $name)) {
                $this->metadata->delete('logicDefs', $itemEntityType, ["fields.$name", "cascadingFields.$name"]);
            }

            $this->metadata->delete('entityDefs', $itemEntityType, ["fields.$name", "links.$name"]);
            $this->metadata->delete('clientDefs', $itemEntityType, ["relationshipPanels.$name"]);
        }

        $this->metadata->save();

        if (count($sideList) === 2 && is_string($entityType) && is_string($foreignLink)) {
            $relationName = $defs['relationName'] ?? null;

            $this->tryStep(
                "running the link removal hooks of $sourceType.$link",
                fn () => $this->injectableFactory->create(LinkHookProcessor::class)->processDelete(
                    LinkParams::createBuilder()
                        ->setType(LinkType::MANY_TO_MANY)
                        ->setName(is_string($relationName) ? $relationName : null)
                        ->setEntityType($sourceType)
                        ->setForeignEntityType($entityType)
                        ->setLink($link)
                        ->setForeignLink($foreignLink)
                        ->build()
                )
            );
        }

        $this->tryStep(
            "removing the labels of $sourceType.$link",
            fn () => $this->removeLabels($sourceType, $link, $entityType, $foreignLink)
        );
    }

    /**
     * The two sides of a relationship created by the extension; the foreign side only when it
     * is still the matching link, so that nothing else is ever removed.
     *
     * @return array<int, array{string, string}>
     */
    private function getSideList(string $sourceType, string $link): array
    {
        $sideList = [[$sourceType, $link]];

        $entityType = $this->metadata->get(['entityDefs', $sourceType, 'links', $link, 'entity']);
        $foreignLink = $this->metadata->get(['entityDefs', $sourceType, 'links', $link, 'foreign']);

        if (!is_string($entityType) || !is_string($foreignLink)) {
            return $sideList;
        }

        /** @var mixed $foreignDefs */
        $foreignDefs = $this->metadata->get(['entityDefs', $entityType, 'links', $foreignLink]);

        if (
            is_array($foreignDefs) &&
            !empty($foreignDefs['isCustom']) &&
            ($foreignDefs['entity'] ?? null) === $sourceType &&
            ($foreignDefs['foreign'] ?? null) === $link
        ) {
            $sideList[] = [$entityType, $foreignLink];
        }

        return $sideList;
    }

    /**
     * Whether the custom dynamic logic of the entity type mentions the field. A file that cannot
     * be read counts as mentioning it, so that it is checked rather than skipped.
     */
    private function hasLogic(string $entityType, string $name): bool
    {
        $path = self::METADATA_PATH . "/logicDefs/$entityType.json";

        if (!$this->fileManager->isFile($path)) {
            return false;
        }

        try {
            $data = Json::decode($this->fileManager->getContents($path), true);
        } catch (Throwable) {
            return true;
        }

        if (!is_array($data)) {
            return false;
        }

        foreach (['fields', 'cascadingFields'] as $key) {
            if (is_array($data[$key] ?? null) && array_key_exists($name, $data[$key])) {
                return true;
            }
        }

        return false;
    }

    private function removeLabels(string $sourceType, string $link, mixed $entityType, mixed $foreignLink): void
    {
        foreach ($this->getLanguageList() as $languageCode) {
            $language = $this->languageFactory->create($languageCode);
            $changed = false;

            foreach ([[$sourceType, $link], [$entityType, $foreignLink]] as [$itemEntityType, $name]) {
                if (
                    !is_string($itemEntityType) ||
                    !is_string($name) ||
                    !$this->fileManager->isFile(self::LANGUAGE_PATH . "/$languageCode/$itemEntityType.json")
                ) {
                    continue;
                }

                $language->delete($itemEntityType, 'fields', $name);
                $language->delete($itemEntityType, 'links', $name);
                $changed = true;
            }

            if ($changed) {
                $language->save();
            }
        }
    }

    /**
     * Labels in English, in the administrator's language and in the default language, each in
     * its own language.
     */
    private function writeLabels(
        string $sourceType,
        string $link,
        string $entityType,
        string $foreignLink
    ): void {

        foreach ($this->getLanguageList() as $languageCode) {
            $language = $this->languageFactory->create($languageCode);

            $label = $language->translateLabel($entityType, 'scopeNamesPlural');
            $foreignLabel = $language->translateLabel($sourceType, 'linkLabels', 'LinkedActivities');

            $language->set($sourceType, 'fields', $link, $label);
            $language->set($sourceType, 'links', $link, $label);
            $language->set($entityType, 'fields', $foreignLink, $foreignLabel);
            $language->set($entityType, 'links', $foreignLink, $foreignLabel);

            $language->save();
        }
    }

    /**
     * @return string[]
     */
    private function getLanguageList(): array
    {
        $list = ['en_US', $this->language->getLanguage()];

        $default = $this->config->get('language');

        if (is_string($default)) {
            $list[] = $default;
        }

        $list = array_filter($list, fn ($code) => preg_match('/^[a-z]{2}_[A-Z]{2}$/', $code) === 1);

        return array_values(array_unique($list));
    }

    /**
     * COrganisation: Organisation.
     */
    private function getBaseName(string $entityType): string
    {
        if (
            $this->metadata->get(['scopes', $entityType, 'isCustom']) &&
            preg_match('/^C[A-Z]/', $entityType)
        ) {
            return substr($entityType, 1);
        }

        return $entityType;
    }

    private function plural(string $word): string
    {
        if (preg_match('/[^aeiou]y$/i', $word)) {
            return substr($word, 0, -1) . 'ies';
        }

        if (preg_match('/(s|x|z|ch|sh)$/i', $word)) {
            return $word . 'es';
        }

        return $word . 's';
    }

    /**
     * The name as the Link Manager stores it: with the custom prefix on a built-in entity type.
     */
    private function getFinalLinkName(string $entityType, string $link): string
    {
        if ($this->metadata->get(['scopes', $entityType, 'isCustom'])) {
            return $link;
        }

        return $this->nameUtil->addCustomPrefix($link);
    }

    /**
     * @throws Error
     */
    private function findFreeLinkName(string $entityType, string $name): string
    {
        for ($i = 1; $i < 100; $i++) {
            $candidate = $i === 1 ? $name : $name . $i;
            $final = $this->getFinalLinkName($entityType, $candidate);

            if (
                !$this->metadata->get(['entityDefs', $entityType, 'fields', $final]) &&
                !$this->metadata->get(['entityDefs', $entityType, 'links', $final]) &&
                !in_array($final, NameUtil::LINK_FORBIDDEN_NAME_LIST, true)
            ) {
                return $candidate;
            }
        }

        throw new Error("Linked Activities: no free link name for $entityType.");
    }

    /**
     * @throws Error
     */
    private function findFreeRelationName(string $name): string
    {
        for ($i = 1; $i < 100; $i++) {
            $candidate = $i === 1 ? $name : $name . $i;

            if (
                !$this->nameUtil->relationshipExists($candidate) &&
                !$this->metadata->get(['scopes', ucfirst($candidate)])
            ) {
                return $candidate;
            }
        }

        throw new Error("Linked Activities: no free relationship name.");
    }
}
