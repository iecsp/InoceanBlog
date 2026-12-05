<?php declare(strict_types=1);

namespace Inocean\Blog\Seo;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Inocean\Blog\Content\{PostDefinition, PostTranslationDefinition};
use Shopware\Core\Content\Seo\{ConfiguredEntitySeoUrlRoute, SeoException, SeoUrlGenerator, SeoUrlPersister, SeoUrlUpdater};
use Shopware\Core\Content\Seo\SeoUrlRoute\{SeoUrlRouteConfig, SeoUrlRouteInterface};
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\{EntityIndexer, EntityIndexingMessage};
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Error\{Error, SyntaxError};
use Twig\Loader\{ArrayLoader, ChainLoader};

final class BlogSeoIndexer extends EntityIndexer
{
    private const ERROR_EMPTY_SEO_PATH_INFO = 'The SEO URL template rendered an empty path';

    private const ERROR_TEMPLATE_NOT_RENDERABLE = 'The SEO URL template could not be rendered';

    public function __construct(
        private readonly IteratorFactory $iterators,
        private readonly SeoUrlUpdater $updater,
        private readonly Connection $connection,
        private readonly BlogSeoRoute $route,
        private readonly SeoUrlGenerator $generator,
        private readonly SeoUrlPersister $persister,
        private readonly EntityRepository $salesChannels,
        private readonly EntityRepository $posts,
        private readonly Environment $seoTwig,
        private readonly RouterInterface $router,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getName(): string
    {
        return 'ino_blog_post.seo-url';
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        $iterator = $this->iterators->createIterator(PostDefinition::ENTITY_NAME, $offset);
        $iterator->getQuery()->addOrderBy('ino_blog_post.id');
        $ids = array_values($iterator->fetch());

        // handle() writes the rows, including languages with no external domain.
        return $ids === [] ? null : new EntityIndexingMessage($ids, $iterator->getOffset());
    }

    public function update(EntityWrittenContainerEvent $event): ?EntityIndexingMessage
    {
        $ids = $event->getPrimaryKeys(PostDefinition::ENTITY_NAME);
        foreach ($event->getPrimaryKeys(PostTranslationDefinition::ENTITY_NAME) as $key) {
            if (isset($key['inoBlogPostId'])) {
                $ids[] = $key['inoBlogPostId'];
            }
        }

        // Post and translation writes are indexed in handle(), same as dal:refresh:index.
        return $ids === [] ? null : new EntityIndexingMessage(array_values(array_unique($ids)), null, $event->getContext());
    }

    public function handle(EntityIndexingMessage $message): void
    {
        $ids = $message->getData();
        if (!\is_array($ids) || $ids === []) {
            return;
        }

        $ids = array_values(array_unique($ids));

        // A channel reassignment or deletion must also retire paths from previous channels.
        $this->connection->executeStatement(<<<'SQL'
            UPDATE seo_url AS url
            LEFT JOIN ino_blog_post AS post ON post.id = url.foreign_key
            SET url.is_deleted = 1
            WHERE url.route_name = :route AND url.foreign_key IN (:ids)
              AND (post.id IS NULL OR post.active = 0 OR post.published_at IS NULL
                   OR NOT (post.sales_channel_id <=> url.sales_channel_id))
            SQL, [
            'route' => BlogSeoRoute::NAME,
            'ids' => Uuid::fromHexToBytesList($ids),
        ], ['ids' => ArrayParameterType::BINARY]);

        $this->updater->update(BlogSeoRoute::NAME, $ids);
        $this->indexLanguagesWithoutExternalDomains($ids);
    }

    /**
     * Core only generates headless SEO URLs for languages that have an external
     * storefront domain. Every other language assigned on the channel still needs
     * a canonical seo_url so the Store API can return seoPath.
     *
     * SeoUrlGenerator::generate() returns nothing for an API channel unless that
     * domain is already on the entity, so this path renders the template itself
     * with the same slugify auto-escape, route mapping and persister.
     *
     * @param list<string> $ids
     */
    private function indexLanguagesWithoutExternalDomains(array $ids): void
    {
        $languages = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT LOWER(HEX(channel.id)) AS channelId, LOWER(HEX(language.id)) AS languageId,
                   LOWER(HEX(language.parent_id)) AS parentId,
                   COALESCE(custom.template, fallback.template) AS template
            FROM sales_channel channel
            JOIN sales_channel_language supported ON supported.sales_channel_id = channel.id
            JOIN language ON language.id = supported.language_id
            LEFT JOIN seo_url_template custom
                ON custom.route_name = :route AND custom.sales_channel_id = channel.id AND custom.is_headless = 1
            LEFT JOIN seo_url_template fallback
                ON fallback.route_name = :route AND fallback.sales_channel_id IS NULL AND fallback.is_headless = 1
            WHERE channel.active = 1 AND channel.type_id = :headless
              AND EXISTS (SELECT 1 FROM ino_blog_post post WHERE post.sales_channel_id = channel.id AND post.id IN (:ids))
              AND NOT EXISTS (
                  SELECT 1 FROM sales_channel_domain domain
                  WHERE domain.sales_channel_id = channel.id AND domain.language_id = language.id
                    AND domain.is_external_storefront = 1
              )
              AND COALESCE(custom.template, fallback.template) IS NOT NULL
              AND TRIM(COALESCE(custom.template, fallback.template)) <> ''
            SQL, [
            'route' => BlogSeoRoute::NAME,
            'headless' => Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_API),
            'ids' => Uuid::fromHexToBytesList($ids),
        ], ['ids' => ArrayParameterType::BINARY]);

        if ($languages === []) {
            return;
        }

        $channels = $this->salesChannels->search(
            new Criteria(array_values(array_unique(array_column($languages, 'channelId')))),
            Context::createDefaultContext(),
        )->getEntities();
        $route = new ConfiguredEntitySeoUrlRoute($this->route);
        foreach ($languages as $language) {
            $channel = $channels->get($language['channelId']);
            $template = trim((string) ($language['template'] ?? ''));
            if ($channel === null || $template === '') {
                continue;
            }

            $chain = array_values(array_unique(array_filter([
                $language['languageId'], $language['parentId'], Defaults::LANGUAGE_SYSTEM,
            ], static fn (mixed $id): bool => \is_string($id) && $id !== '')));
            $context = new Context(new SystemSource(), [], Defaults::CURRENCY, $chain);
            $context->setConsiderInheritance(true);
            $urls = $this->renderSeoUrls($ids, $template, $route, $context, $channel);
            $this->persister->updateSeoUrls($context, BlogSeoRoute::NAME, $ids, $urls, $channel);
        }
    }

    /**
     * Mirrors SeoUrlGenerator, without the external-domain guard.
     *
     * @param list<string> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function renderSeoUrls(array $ids, string $template, SeoUrlRouteInterface $route, Context $context, SalesChannelEntity $salesChannel): array
    {
        $config = $route->getConfig();
        if (!$this->loadTemplate($config, $template)) {
            return [];
        }

        $criteria = new Criteria($ids);
        $route->prepareCriteria($criteria, $salesChannel);
        $criteria->addAssociations($this->generator->getAssociations($template, $this->posts->getDefinition()));
        // ino_blog_post has no autoincrement column, so this is the same offset paging RepositoryIterator uses.
        $criteria->setLimit(50);

        $templateName = $this->templateName($template);
        $request = $this->requestStack->getMainRequest();
        $basePath = $request ? $request->getBasePath() : '';
        $urls = [];
        $offset = 0;

        do {
            $criteria->setOffset($offset);
            /** @var EntitySearchResult $result */
            $result = $context->enableInheritance(
                fn (Context $inherited): EntitySearchResult => $this->posts->search($criteria, $inherited),
            );
            $entities = $result->getEntities();
            foreach ($entities as $entity) {
                $mapping = $route->getMapping($entity, $salesChannel);
                $pathInfo = $this->removePrefix(
                    $this->router->generate($config->getTargetRouteName(), $mapping->getInfoPathContext()),
                    $basePath,
                );

                $error = $mapping->getError();
                try {
                    $seoPathInfo = trim($this->seoTwig->render($templateName, $mapping->getSeoPathInfoContext()));
                } catch (Error) {
                    if (!$config->getSkipInvalid()) {
                        throw SeoException::invalidTemplate(self::ERROR_TEMPLATE_NOT_RENDERABLE);
                    }
                    $seoPathInfo = null;
                }

                if ($seoPathInfo === null || $seoPathInfo === '') {
                    $error = $error ?? ($seoPathInfo === null ? self::ERROR_TEMPLATE_NOT_RENDERABLE : self::ERROR_EMPTY_SEO_PATH_INFO);
                    $seoPathInfo = '';
                }

                $url = [
                    'foreignKey' => $entity->getUniqueIdentifier(),
                    'routeName' => BlogSeoRoute::NAME,
                    'pathInfo' => $pathInfo,
                    'seoPathInfo' => $seoPathInfo,
                    'isCanonical' => true,
                    'isModified' => false,
                    'isDeleted' => false,
                    'salesChannelId' => $salesChannel->getId(),
                    'languageId' => $context->getLanguageId(),
                ];
                if ($error !== null && $error !== '') {
                    $url['error'] = $error;
                }
                $urls[] = $url;
            }
            $offset += 50;
        } while ($entities->count() === 50);

        return $urls;
    }

    private function loadTemplate(SeoUrlRouteConfig $config, string $template): bool
    {
        $templateName = $this->templateName($template);
        $wrapped = '{% autoescape \'' . SeoUrlGenerator::ESCAPE_SLUGIFY . "' %}" . $template . '{% endautoescape %}';
        $this->seoTwig->setLoader(new ChainLoader([
            new ArrayLoader([$templateName => $wrapped]),
            $this->seoTwig->getLoader(),
        ]));

        try {
            $this->seoTwig->load($templateName);
        } catch (SyntaxError $syntaxError) {
            if (!$config->getSkipInvalid()) {
                throw SeoException::invalidTemplate('Syntax error: ' . $syntaxError->getMessage());
            }

            return false;
        }

        return true;
    }

    private function templateName(string $template): string
    {
        return 'seo_url_template_' . Hasher::hash($template);
    }

    private function removePrefix(string $subject, string $prefix): string
    {
        if ($prefix === '' || mb_strpos($subject, $prefix) !== 0) {
            return $subject;
        }

        return mb_substr($subject, mb_strlen($prefix));
    }

    public function getTotal(): int
    {
        return $this->iterators->createIterator(PostDefinition::ENTITY_NAME)->fetchCount();
    }

    public function getDecorated(): EntityIndexer
    {
        throw new DecorationPatternException(self::class);
    }
}
