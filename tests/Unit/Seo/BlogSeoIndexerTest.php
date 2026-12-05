<?php declare(strict_types=1);

namespace Inocean\Blog\Tests\Unit\Seo;

use Cocur\Slugify\Slugify;
use Doctrine\DBAL\Connection;
use Inocean\Blog\Content\PostDefinition;
use Inocean\Blog\Content\PostTranslationDefinition;
use Inocean\Blog\Seo\BlogSeoIndexer;
use Inocean\Blog\Seo\BlogSeoRoute;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlGenerator;
use Shopware\Core\Content\Seo\SeoUrlPersister;
use Shopware\Core\Content\Seo\SeoUrlUpdater;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Runtime\EscaperRuntime;

final class BlogSeoIndexerTest extends TestCase
{
    public function testIterateHandleWritesCanonicalPathWithoutExternalDomain(): void
    {
        $channelId = Uuid::randomHex();
        $languageId = Uuid::randomHex();
        $publishedId = Uuid::randomHex();
        $normalizedId = Uuid::randomHex();
        $draftId = Uuid::randomHex();
        $inactiveId = Uuid::randomHex();
        $otherChannelId = Uuid::randomHex();
        $otherPostId = Uuid::randomHex();

        $posts = [
            $this->post($publishedId, $channelId, true, new \DateTimeImmutable('2024-01-01 UTC'), 'my-post', 'My post'),
            $this->post($normalizedId, $channelId, true, new \DateTimeImmutable('2024-01-02 UTC'), 'My Post/a', 'Normalized'),
            $this->post($draftId, $channelId, true, null, 'draft', 'Draft'),
            $this->post($inactiveId, $channelId, false, new \DateTimeImmutable('2024-01-03 UTC'), 'inactive', 'Inactive'),
            $this->post($otherPostId, $otherChannelId, true, new \DateTimeImmutable('2024-01-04 UTC'), 'elsewhere', 'Elsewhere'),
        ];

        $harness = $this->harness([[
            'channelId' => $channelId,
            'languageId' => $languageId,
            'parentId' => Defaults::LANGUAGE_SYSTEM,
            'template' => BlogSeoRoute::TEMPLATE,
        ]], [$channelId => $this->channel($channelId)], $posts);

        $query = $this->createMock(QueryBuilder::class);
        $query->method('addOrderBy')->willReturnSelf();
        $iterator = $this->createMock(IterableQuery::class);
        $iterator->method('getQuery')->willReturn($query);
        $iterator->method('fetch')->willReturn([
            $publishedId,
            $normalizedId,
            $draftId,
            $inactiveId,
            $otherPostId,
        ]);
        $iterator->method('getOffset')->willReturn(['offset' => null]);
        $harness['iterators']->method('createIterator')->willReturn($iterator);

        $message = $harness['indexer']->iterate(null);
        self::assertNotNull($message);
        $harness['indexer']->handle($message);

        self::assertCount(1, $harness['updates']);
        $context = $harness['updates'][0]['context'];
        self::assertSame($languageId, $context->getLanguageId());
        self::assertSame(
            [$languageId, Defaults::LANGUAGE_SYSTEM],
            $context->getLanguageIdChain(),
        );
        self::assertTrue($context->considerInheritance());
        self::assertSame(BlogSeoRoute::NAME, $harness['updates'][0]['routeName']);
        self::assertSame($channelId, $harness['updates'][0]['channel']->getId());

        $urls = $harness['updates'][0]['urls'];
        $byId = [];
        foreach ($urls as $url) {
            $byId[$url['foreignKey']] = $url;
        }

        self::assertSame([$publishedId, $normalizedId], array_keys($byId));
        self::assertSame('blog/my-post', $byId[$publishedId]['seoPathInfo']);
        self::assertSame('blog/My-Post-a', $byId[$normalizedId]['seoPathInfo']);
        self::assertArrayNotHasKey($draftId, $byId);
        self::assertArrayNotHasKey($inactiveId, $byId);
        self::assertArrayNotHasKey($otherPostId, $byId);

        self::assertSame([
            'foreignKey' => $publishedId,
            'routeName' => BlogSeoRoute::NAME,
            'pathInfo' => '/store-api/ino-blog/posts/' . $publishedId,
            'seoPathInfo' => 'blog/my-post',
            'isCanonical' => true,
            'isModified' => false,
            'isDeleted' => false,
            'salesChannelId' => $channelId,
            'languageId' => $languageId,
        ], $byId[$publishedId]);

        self::assertSame([[BlogSeoRoute::NAME, [
            $publishedId,
            $normalizedId,
            $draftId,
            $inactiveId,
            $otherPostId,
        ]]], $harness['coreUpdates']);
        self::assertStringContainsString('JOIN sales_channel_language', $harness['sql']);
        self::assertStringContainsString('is_external_storefront = 1', $harness['sql']);
        self::assertStringContainsString('COALESCE(custom.template, fallback.template)', $harness['sql']);
        self::assertStringContainsString('fallback.sales_channel_id IS NULL', $harness['sql']);
    }

    public function testUpdateFromTranslationWriteUsesTheSameIndexer(): void
    {
        $channelId = Uuid::randomHex();
        $languageId = Uuid::randomHex();
        $postId = Uuid::randomHex();
        $harness = $this->harness([[
            'channelId' => $channelId,
            'languageId' => $languageId,
            'parentId' => null,
            'template' => 'news/{{ inoBlogPost.translated.slug|trim }}',
        ]], [$channelId => $this->channel($channelId)], [
            $this->post($postId, $channelId, true, new \DateTimeImmutable('2024-05-01 UTC'), 'channel-template', 'Channel template'),
        ]);

        $event = $this->createMock(EntityWrittenContainerEvent::class);
        $event->method('getPrimaryKeys')->willReturnCallback(
            static fn (string $entity): array => match ($entity) {
                PostDefinition::ENTITY_NAME => [],
                PostTranslationDefinition::ENTITY_NAME => [['inoBlogPostId' => $postId, 'languageId' => $languageId]],
                default => [],
            },
        );
        $event->method('getContext')->willReturn(Context::createDefaultContext());

        $message = $harness['indexer']->update($event);
        self::assertNotNull($message);
        self::assertSame([$postId], $message->getData());
        $harness['indexer']->handle($message);

        self::assertSame('news/channel-template', $harness['updates'][0]['urls'][0]['seoPathInfo']);
        self::assertSame($languageId, $harness['updates'][0]['urls'][0]['languageId']);
        self::assertSame([[BlogSeoRoute::NAME, [$postId]]], $harness['coreUpdates']);
    }

    public function testExternalDomainLanguageStaysOnTheCoreUpdater(): void
    {
        $postId = Uuid::randomHex();
        $harness = $this->harness([], [], [
            $this->post($postId, Uuid::randomHex(), true, new \DateTimeImmutable('2024-01-01 UTC'), 'kept', 'Kept'),
        ]);

        $harness['indexer']->handle(new \Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage([$postId]));

        self::assertSame([], $harness['updates']);
        self::assertSame([[BlogSeoRoute::NAME, [$postId]]], $harness['coreUpdates']);
        self::assertStringContainsString('JOIN sales_channel_language supported', $harness['sql']);
        self::assertStringContainsString('domain.is_external_storefront = 1', $harness['sql']);
        self::assertStringContainsString('COALESCE(custom.template, fallback.template)', $harness['sql']);
        self::assertMatchesRegularExpression('/FROM sales_channel channel\s+JOIN sales_channel_language supported/s', $harness['sql']);
    }

    public function testEmptySlugFallsBackToTruncatedTitleAndId(): void
    {
        $channelId = Uuid::randomHex();
        $languageId = Uuid::randomHex();
        $nullSlug = Uuid::randomHex();
        $blankSlug = Uuid::randomHex();
        $whitespaceSlug = Uuid::randomHex();
        $longTitle = Uuid::randomHex();
        $title = str_repeat('A', 110);

        $harness = $this->harness([[
            'channelId' => $channelId,
            'languageId' => $languageId,
            'parentId' => null,
            'template' => BlogSeoRoute::TEMPLATE,
        ]], [$channelId => $this->channel($channelId)], [
            $this->post($nullSlug, $channelId, true, new \DateTimeImmutable('2024-01-01 UTC'), null, 'Hello World'),
            $this->post($blankSlug, $channelId, true, new \DateTimeImmutable('2024-01-01 UTC'), '', 'Second Title'),
            $this->post($whitespaceSlug, $channelId, true, new \DateTimeImmutable('2024-01-01 UTC'), '   ', 'Third Title'),
            $this->post($longTitle, $channelId, true, new \DateTimeImmutable('2024-01-01 UTC'), null, $title),
        ]);

        $harness['indexer']->handle(new \Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage([
            $nullSlug,
            $blankSlug,
            $whitespaceSlug,
            $longTitle,
        ]));

        $paths = [];
        foreach ($harness['updates'][0]['urls'] as $url) {
            $paths[$url['foreignKey']] = $url['seoPathInfo'];
        }

        self::assertSame('blog/Hello-World-' . $nullSlug, $paths[$nullSlug]);
        self::assertSame('blog/Second-Title-' . $blankSlug, $paths[$blankSlug]);
        self::assertSame('blog/Third-Title-' . $whitespaceSlug, $paths[$whitespaceSlug]);
        self::assertSame('blog/' . str_repeat('A', 100) . '-' . $longTitle, $paths[$longTitle]);
    }

    /**
     * @param list<array{channelId: string, languageId: string, parentId: ?string, template: string}> $rows
     * @param array<string, SalesChannelEntity> $channels
     * @param list<SeoFixturePost> $posts
     *
     * @return array{
     *     indexer: BlogSeoIndexer,
     *     iterators: IteratorFactory&\PHPUnit\Framework\MockObject\MockObject,
     *     updater: SeoUrlUpdater&\PHPUnit\Framework\MockObject\MockObject,
     *     updates: list<array{context: Context, routeName: string, ids: list<string>, urls: list<array<string, mixed>>, channel: SalesChannelEntity}>,
     *     coreUpdates: list<array{0: string, 1: list<string>}>,
     *     sql: string
     * }
     */
    private function harness(array $rows, array $channels, array $posts): array
    {
        $iterators = $this->createMock(IteratorFactory::class);
        $updater = $this->createMock(SeoUrlUpdater::class);
        $coreUpdates = [];
        $updater->method('update')->willReturnCallback(static function (string $route, array $ids) use (&$coreUpdates): void {
            $coreUpdates[] = [$route, array_values($ids)];
        });

        $sql = '';
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $query, array $params = [], array $types = []) use (&$sql, $rows): array {
                $sql = $query;

                return $rows;
            },
        );

        $generator = $this->createMock(SeoUrlGenerator::class);
        $generator->expects($this->never())->method('generate');
        $generator->method('getAssociations')->willReturn([]);

        $updates = [];
        $persister = $this->createMock(SeoUrlPersister::class);
        $persister->method('updateSeoUrls')->willReturnCallback(
            static function (Context $context, string $routeName, array $ids, iterable $urls, SalesChannelEntity $channel) use (&$updates): void {
                $updates[] = [
                    'context' => $context,
                    'routeName' => $routeName,
                    'ids' => array_values($ids),
                    'urls' => array_values(is_array($urls) ? $urls : iterator_to_array($urls)),
                    'channel' => $channel,
                ];
            },
        );

        $salesChannels = $this->createMock(EntityRepository::class);
        $salesChannels->method('search')->willReturnCallback(function (Criteria $criteria, Context $context) use ($channels): EntitySearchResult {
            $found = [];
            foreach ($criteria->getIds() as $id) {
                if (isset($channels[$id])) {
                    $found[] = $channels[$id];
                }
            }
            $collection = new SalesChannelCollection($found);

            return new EntitySearchResult(
                'sales_channel',
                $collection->count(),
                $collection,
                null,
                $criteria,
                Context::createDefaultContext(),
            );
        });

        $postRepository = $this->createMock(EntityRepository::class);
        $postRepository->method('getDefinition')->willReturn(new PostDefinition());
        $postRepository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context): EntitySearchResult {
            $matched = [];
            foreach ($this->storedPosts as $post) {
                if ($this->postMatchesCriteria($post, $criteria)) {
                    $matched[] = $post;
                }
            }
            $offset = $criteria->getOffset() ?? 0;
            $slice = array_slice($matched, $offset, $criteria->getLimit() ?? 50);
            $collection = new EntityCollection($slice);
            $alias = $slice === [] ? 'seo_fixture_post' : $slice[0]->getApiAlias();

            return new EntitySearchResult($alias, \count($matched), $collection, null, $criteria, Context::createDefaultContext());
        });

        $this->storedPosts = $posts;

        $indexer = new BlogSeoIndexer(
            $iterators,
            $updater,
            $connection,
            new BlogSeoRoute(new PostDefinition()),
            $generator,
            $persister,
            $salesChannels,
            $postRepository,
            $this->seoTwig(),
            $this->router(),
            new RequestStack(),
        );

        return [
            'indexer' => $indexer,
            'iterators' => $iterators,
            'updater' => $updater,
            'updates' => &$updates,
            'coreUpdates' => &$coreUpdates,
            'sql' => &$sql,
        ];
    }

    /**
     * @var list<SeoFixturePost>
     */
    private array $storedPosts = [];

    private function postMatchesCriteria(SeoFixturePost $post, Criteria $criteria): bool
    {
        if ($criteria->getIds() !== [] && !\in_array($post->getUniqueIdentifier(), $criteria->getIds(), true)) {
            return false;
        }

        foreach ($criteria->getFilters() as $filter) {
            if (!$this->matchesFilter($post, $filter)) {
                return false;
            }
        }

        return true;
    }

    private function matchesFilter(SeoFixturePost $post, object $filter): bool
    {
        if ($filter instanceof EqualsFilter) {
            return $post->get($filter->getField()) === $filter->getValue();
        }

        if ($filter instanceof MultiFilter) {
            $results = array_map(fn (object $query): bool => $this->matchesFilter($post, $query), $filter->getQueries());
            if ($filter->getOperator() === MultiFilter::CONNECTION_OR) {
                return \in_array(true, $results, true);
            }

            $matched = !\in_array(false, $results, true);

            return $filter instanceof \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter ? !$matched : $matched;
        }

        return true;
    }

    private function channel(string $id): SalesChannelEntity
    {
        $channel = new SalesChannelEntity();
        $channel->setId($id);
        $channel->assign(['typeId' => Defaults::SALES_CHANNEL_TYPE_API]);

        return $channel;
    }

    private function post(string $id, string $channelId, bool $active, ?\DateTimeInterface $publishedAt, ?string $slug, string $title): SeoFixturePost
    {
        $post = new SeoFixturePost();
        $post->assign([
            'id' => $id,
            'salesChannelId' => $channelId,
            'active' => $active,
            'publishedAt' => $publishedAt,
            'translated' => ['slug' => $slug, 'title' => $title],
        ]);

        return $post;
    }

    private function router(): RouterInterface
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name, array $parameters = [], int $referenceType = 1): string => '/store-api/ino-blog/posts/' . $parameters['postId'],
        );

        return $router;
    }

    private function seoTwig(): Environment
    {
        $slugify = new Slugify([
            'regexp' => '/([^A-Za-z0-9\.]|-)+/',
            'lowercase' => false,
        ]);
        $twig = new Environment(new ArrayLoader());
        $twig->enableStrictVariables();
        $twig->getRuntime(EscaperRuntime::class)->setEscaper(
            SeoUrlGenerator::ESCAPE_SLUGIFY,
            static function (mixed $string) use ($slugify): string {
                if (!\is_string($string) && !$string instanceof \Stringable && !\is_scalar($string)) {
                    return '';
                }

                return rawurlencode($slugify->slugify((string) $string));
            },
        );

        return $twig;
    }
}

final class SeoFixturePost extends Entity
{
    protected string $id;

    protected bool $active = false;

    protected string $salesChannelId = '';

    protected ?\DateTimeInterface $publishedAt = null;

    public function setId(string $id): void
    {
        $this->id = $id;
        $this->setUniqueIdentifier($id);
    }
}
