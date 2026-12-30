<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Cldr\Reader\DatesReader;
use Neos\Flow\I18n\EelHelper\TranslationHelper;
use Neos\Flow\I18n\Formatter\DatetimeFormatter;
use Neos\Flow\I18n\Service as I18nService;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\Service\UserService;

/**
 * Turns identifiers into names an editor knows
 */
#[Flow\Scope('singleton')]
class Labels
{
    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected DatetimeFormatter $datetimeFormatter;

    #[Flow\Inject]
    protected I18nService $i18nService;

    /** @var array<string,string> */
    protected array $personNames = [];

    /**
     * @param array<int|string,string|int> $arguments
     */
    public function translate(string $id, array $arguments = []): string
    {
        return (string)(new TranslationHelper())->translate($id, null, $arguments, 'Main', 'Kiltau.History');
    }

    /**
     * Labels in the node type configuration are either plain text or a "Package:Source:id" shorthand
     */
    public function translateConfigured(string $label): string
    {
        return (string)((new TranslationHelper())->translate($label) ?: $label);
    }

    public function person(?string $userId): string
    {
        return $this->personNames[$userId ?? ''] ??= match ($userId) {
            null => $this->translate('person.unknown'),
            'system' => $this->translate('person.system'),
            default => $this->userService->findUserById(UserId::fromString($userId))?->getName()?->getFullName()
                ?? $this->translate('person.deleted'),
        };
    }

    /**
     * A date as a heading in the language of the user, "today" and "yesterday" are named
     */
    public function day(\DateTimeImmutable $date): string
    {
        $formatted = $this->datetimeFormatter->formatDate(
            $date,
            $this->i18nService->getConfiguration()->getCurrentLocale(),
            DatesReader::FORMAT_LENGTH_FULL
        );
        $today = new \DateTimeImmutable('today', $date->getTimezone());
        $relative = match ($date->format('Y-m-d')) {
            $today->format('Y-m-d') => 'list.today',
            $today->modify('-1 day')->format('Y-m-d') => 'list.yesterday',
            default => null,
        };
        return $relative === null ? $formatted : $this->translate($relative) . ' · ' . $formatted;
    }

    public function nodeType(ContentRepository $contentRepository, ?string $nodeTypeName): string
    {
        if ($nodeTypeName === null) {
            return '';
        }
        $label = $contentRepository->getNodeTypeManager()->getNodeType($nodeTypeName)?->getLabel();
        return $label ? $this->translateConfigured($label) : $nodeTypeName;
    }

    /**
     * @param 'properties'|'references' $section
     */
    public function property(NodeTypeManager $nodeTypeManager, ?NodeType $nodeType, string $section, string $name): string
    {
        $label = $this->configuredPropertyLabel($nodeType, $section, $name);
        // some page types have a property without labelling it, like "noindex" of shortcuts
        if ($label === null && $nodeType?->isOfType('Neos.Neos:Document')) {
            $label = $this->configuredPropertyLabel($nodeTypeManager->getNodeType('Neos.Neos:Document'), $section, $name);
        }
        return $label === null ? $name : $this->translateConfigured($label);
    }

    private function configuredPropertyLabel(?NodeType $nodeType, string $section, string $name): ?string
    {
        $label = $nodeType?->getConfiguration($section . '.' . $name . '.ui.label');
        return is_string($label) && $label !== '' ? $label : null;
    }

    /**
     * @param array<string,string> $coordinates
     */
    public function dimensionSpacePoint(ContentRepository $contentRepository, array $coordinates): string
    {
        $labels = [];
        foreach ($coordinates as $dimensionId => $value) {
            $label = $contentRepository->getContentDimensionSource()
                ->getDimension(new ContentDimensionId($dimensionId))
                ?->getValue($value)
                ?->configuration['label'] ?? $value;
            $labels[] = $this->translateConfigured($label);
        }
        return implode(', ', $labels);
    }
}
