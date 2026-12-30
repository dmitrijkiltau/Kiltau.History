<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Kiltau\History\Domain\Change;
use Kiltau\History\Domain\ChangeType;
use Kiltau\History\ViewModel\ChangeItem;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\Diff\Diff;
use Neos\Diff\Renderer\Html\HtmlArrayRenderer;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Model\ImageInterface;

/**
 * Renders recorded values for editors. Values come from the past: what they refer to may no longer exist.
 */
#[Flow\Scope('singleton')]
class ChangeRenderer
{
    private const int MAX_LENGTH_COMPARED_AS_A_WHOLE = 30;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\Inject]
    protected Labels $labels;

    public function render(Change $change, ?string $nodeTypeName, ContentRepository $contentRepository, LiveNodes $liveNodes): ChangeItem
    {
        $nodeType = $nodeTypeName === null ? null : $contentRepository->getNodeTypeManager()->getNodeType($nodeTypeName);
        $label = $this->label($change, $nodeType, $contentRepository);

        if ($change->type === ChangeType::Property) {
            $before = $this->findAsset($change->before);
            $after = $this->findAsset($change->after);
            if ($before instanceof ImageInterface || $after instanceof ImageInterface) {
                return new ChangeItem(
                    $label,
                    [],
                    $before instanceof ImageInterface ? $before : null,
                    $after instanceof ImageInterface ? $after : null,
                    isImageBeforeDeleted: $this->isDeletedAsset($change->before),
                    isImageAfterDeleted: $this->isDeletedAsset($change->after),
                );
            }
        }

        $format = fn (mixed $value): string => match ($change->type) {
            ChangeType::Property => $value === null ? '' : $this->formatProperty(
                $value['value'],
                $nodeType?->getConfiguration('properties.' . $change->name . '.ui.inspector.editorOptions.values'),
                $liveNodes
            ),
            ChangeType::Reference => implode("\n", array_map(fn (string $id) => $this->formatNode($id, $liveNodes), $value ?? [])),
            ChangeType::Parent => $value === null ? '' : $this->formatParent($value, $liveNodes),
            ChangeType::NodeType => $this->labels->nodeType($contentRepository, $value),
            ChangeType::Name, ChangeType::Tag => (string)$value,
        };
        $before = $format($change->before);
        $after = $format($change->after);
        return new ChangeItem(
            $label,
            $this->isText($change, $before, $after) ? $this->diff($before, $after) : $this->compare($before, $after)
        );
    }

    /**
     * What was changed, without its values
     */
    public function label(Change $change, ?NodeType $nodeType, ContentRepository $contentRepository): string
    {
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        return match ($change->type) {
            ChangeType::Property => $this->labels->property($nodeTypeManager, $nodeType, 'properties', $change->name),
            ChangeType::Reference => $this->labels->property($nodeTypeManager, $nodeType, 'references', $change->name),
            default => $this->labels->translate('change.' . $change->type->value),
        };
    }

    private function formatProperty(mixed $value, mixed $options, LiveNodes $liveNodes): string
    {
        if (is_bool($value)) {
            return $this->labels->translate($value ? 'value.yes' : 'value.no');
        }
        // options shown as icons only have a description
        $optionLabel = is_string($value) && is_array($options)
            ? $options[$value]['label'] ?? $options[$value]['description'] ?? null
            : null;
        if (is_string($optionLabel)) {
            return $this->labels->translateConfigured($optionLabel);
        }
        if (is_string($value)) {
            return $this->formatText($value, $liveNodes);
        }
        if (!is_array($value)) {
            return (string)$value;
        }
        if (isset($value['__identifier'])) {
            return $this->formatObject($value);
        }
        if (array_is_list($value)) {
            return implode("\n", array_map(fn (mixed $item) => $this->formatProperty($item, $options, $liveNodes), $value));
        }
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Plain text without the markup of the original, with readable link targets and dates
     */
    private function formatText(string $text, LiveNodes $liveNodes): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}:\d{2}|Z)$/', $text) === 1) {
            return (new \DateTimeImmutable($text))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->format('Y-m-d H:i');
        }
        // links would be lost with the markup, although a new target is a change
        $text = preg_replace('/<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)<\/a>/is', '$2 [$1]', $text) ?? $text;
        $text = preg_replace('/<br[^>]*>|<\/(p|li|h[1-6]|div|tr)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace_callback(
            '~node://([a-zA-Z0-9-]{1,64})~',
            fn (array $matches) => $this->formatNode($matches[1], $liveNodes),
            $text
        ) ?? $text;
        return trim(preg_replace(['/[ \t\x{00A0}]+/u', '/\s*\n\s*/u'], [' ', "\n"], $text) ?? $text);
    }

    private function formatNode(string $nodeAggregateId, LiveNodes $liveNodes): string
    {
        $node = $liveNodes->findReadable($nodeAggregateId);
        return $node === null ? $this->labels->translate('value.unavailableNode') : $liveNodes->label($node);
    }

    /**
     * @param array{id: string, label: string|null} $parent
     */
    private function formatParent(array $parent, LiveNodes $liveNodes): string
    {
        return $liveNodes->visibility($parent['id']) === NodeVisibility::Nothing
            ? $this->labels->translate('value.unavailableNode')
            : $parent['label'] ?? $this->formatNode($parent['id'], $liveNodes);
    }

    /**
     * @param array<string,mixed> $value
     */
    private function formatObject(array $value): string
    {
        $asset = $this->findAsset(['value' => $value]);
        if ($asset === null) {
            return $this->labels->translate('value.deletedAsset');
        }
        return $asset->getTitle() ?: $asset->getResource()->getFilename();
    }

    /**
     * Whether a property value refers to a file that no longer exists, also as one of several
     *
     * @param array{value: mixed, type: string}|null $property
     */
    public function isDeletedAsset(?array $property): bool
    {
        $value = $property['value'] ?? null;
        if (!is_array($value)) {
            return false;
        }
        if (isset($value['__identifier'])) {
            $className = $value['__flow_object_type'] ?? null;
            return is_string($className) && is_a($className, AssetInterface::class, true) && $this->findAsset($property) === null;
        }
        foreach ($value as $item) {
            if ($this->isDeletedAsset(['value' => $item, 'type' => $property['type'] ?? ''])) {
                return true;
            }
        }
        return false;
    }

    private function findAsset(mixed $property): ?AssetInterface
    {
        $identifier = $property['value']['__identifier'] ?? null;
        $className = $property['value']['__flow_object_type'] ?? null;
        if (!is_string($identifier) || !is_string($className) || !is_a($className, AssetInterface::class, true)) {
            return null;
        }
        $asset = $this->persistenceManager->getObjectByIdentifier($identifier, $className);
        return $asset instanceof AssetInterface ? $asset : null;
    }

    /**
     * Only in longer texts it helps to mark the difference. A date or an option is easier to read as a whole.
     */
    private function isText(Change $change, string $before, string $after): bool
    {
        return $change->type === ChangeType::Property
            && is_string($change->before['value'] ?? null)
            && is_string($change->after['value'] ?? null)
            && max(mb_strlen($before), mb_strlen($after)) > self::MAX_LENGTH_COMPARED_AS_A_WHOLE
            && $before !== ''
            && $after !== '';
    }

    /**
     * @return list<array{before: string, after: string}>
     */
    private function compare(string $before, string $after): array
    {
        return [['before' => $this->mark('del', $before), 'after' => $this->mark('ins', $after)]];
    }

    /**
     * @return list<array{before: string, after: string}>
     */
    private function diff(string $before, string $after): array
    {
        $blocks = [];
        foreach ((new Diff(explode("\n", $before), explode("\n", $after), ['context' => 1]))->render(new HtmlArrayRenderer()) as $group) {
            foreach ($group as $block) {
                $isChanged = $block['tag'] !== 'equal';
                $blocks[] = [
                    'before' => $this->joinLines($block['base']['lines'], $isChanged ? 'del' : null),
                    'after' => $this->joinLines($block['changed']['lines'], $isChanged ? 'ins' : null),
                ];
            }
        }
        return $blocks;
    }

    /**
     * The diff renderer escapes the lines, but does not mark lines that were added, removed or replaced entirely
     *
     * @param array<string> $lines
     */
    private function joinLines(array $lines, ?string $tag): string
    {
        return implode('<br/>', array_map(
            static fn (string $line) => $tag === null || $line === '' || str_contains($line, "<$tag>") ? $line : "<$tag>$line</$tag>",
            $lines
        ));
    }

    private function mark(string $tag, string $text): string
    {
        return $text === '' ? '' : sprintf('<%1$s>%2$s</%1$s>', $tag, nl2br(htmlspecialchars($text)));
    }
}
