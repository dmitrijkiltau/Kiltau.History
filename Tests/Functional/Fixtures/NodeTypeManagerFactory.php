<?php

declare(strict_types=1);

namespace Kiltau\History\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Factory\NodeTypeManager\NodeTypeManagerFactoryInterface;
use Neos\Media\Domain\Model\Asset;

/**
 * The node types of the test repository, independent of those of the installation
 */
class NodeTypeManagerFactory implements NodeTypeManagerFactoryInterface
{
    /** has a subtitle, a file and references, which the other types lack */
    public const string TEXT = 'Kiltau.History:Test.Text';
    /** has a level, which the other types lack */
    public const string HEADLINE = 'Kiltau.History:Test.Headline';
    /** has a collection as a tethered child */
    public const string TEASER = 'Kiltau.History:Test.Teaser';
    /** allows any content */
    public const string CONTAINER = 'Kiltau.History:Test.Container';
    /** allows no content */
    public const string BOX = 'Kiltau.History:Test.Box';
    /** allows headlines only */
    public const string HEADLINES = 'Kiltau.History:Test.Headlines';
    private const string COLLECTION = 'Kiltau.History:Test.Collection';

    public function build(ContentRepositoryId $contentRepositoryId, array $options): NodeTypeManager
    {
        $string = ['type' => 'string'];
        return NodeTypeManager::createFromArrayConfiguration([
            'Neos.ContentRepository:Root' => [],
            'Neos.Neos:Sites' => ['superTypes' => ['Neos.ContentRepository:Root' => true]],
            'Neos.Neos:Document' => ['properties' => ['title' => $string]],
            'Neos.Neos:Site' => ['superTypes' => ['Neos.Neos:Document' => true]],
            self::TEXT => [
                'properties' => ['text' => $string, 'subtitle' => $string, 'file' => ['type' => Asset::class]],
                'references' => ['related' => [], 'annotated' => ['properties' => ['note' => $string]]],
            ],
            self::HEADLINE => ['properties' => ['text' => $string, 'level' => $string]],
            self::TEASER => ['properties' => ['text' => $string], 'childNodes' => ['main' => ['type' => self::COLLECTION]]],
            self::COLLECTION => [],
            self::CONTAINER => [],
            self::BOX => ['constraints' => ['nodeTypes' => ['*' => false]]],
            self::HEADLINES => ['constraints' => ['nodeTypes' => ['*' => false, self::HEADLINE => true]]],
        ]);
    }
}
