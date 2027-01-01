<?php

declare(strict_types=1);

namespace NEOSidekick\LinkChecker\Presentation;

final class AssistantBatch
{
    public const MAX_FINDINGS = 1_000;

    public static function create(GroupedResultItemListView $list, int $matchingRows): array
    {
        $sources = $targets = $issues = $statusCodes = [];
        $sourceIds = $targetIds = [];
        $partial = $list->rawCount < $matchingRows;

        foreach ($list->groups as $group) {
            foreach ($group->children as $child) {
                if (count($issues) >= self::MAX_FINDINGS) {
                    $partial = true;
                    break 2;
                }

                $link = $child->link;
                $item = $link->getResultItem();
                $source = array_filter([
                    'domain' => $link->getDomain(),
                    'nodeIdentifier' => $item->getSource(),
                    'path' => $item->getSourcePath() !== $link->getSourceFrontendUri() ? $item->getSourcePath() : null,
                    'label' => $link->getSourceLabel(),
                    'url' => $link->getSourceFrontendUri(),
                    'editUrl' => $link->getSourceEditUri(),
                ], static fn ($value) => $value !== null);
                $target = array_filter([
                    'target' => $link->getTarget(),
                    'type' => $link->getTargetType(),
                    'path' => $item->getTargetPath(),
                    'label' => $link->getTargetLabel() !== $link->getTarget() ? $link->getTargetLabel() : null,
                    'url' => $link->getTargetUri() !== $link->getTarget() ? $link->getTargetUri() : null,
                ], static fn ($value) => $value !== null);

                $sourceKey = self::encode($source);
                $targetKey = self::encode($target);
                $sourceId = $sourceIds[$sourceKey] ?? 's' . (count($sources) + 1);
                $targetId = $targetIds[$targetKey] ?? 't' . (count($targets) + 1);
                $issue = [
                    'source' => $sourceId,
                    'target' => $targetId,
                    'statusCode' => $link->getStatusCode(),
                    'state' => $link->getState(),
                    'checkedAt' => $link->getCheckedAt()->format(DATE_ATOM),
                    'occurrences' => $child->occurrenceCount,
                ];

                $sourceIds[$sourceKey] = $sourceId;
                $targetIds[$targetKey] = $targetId;
                $sources[$sourceId] = $source;
                $targets[$targetId] = $target;
                $issues[] = $issue;
                $statusCodes[$link->getStatusCode()] = $link->getStatusCode();
            }
        }

        return [
            'sources' => $sources,
            'targets' => $targets,
            'issues' => $issues,
            'statusCodes' => array_values($statusCodes),
            'isPartial' => $partial,
        ];
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
