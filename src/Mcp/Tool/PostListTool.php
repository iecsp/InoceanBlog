<?php declare(strict_types=1);

namespace Inocean\Blog\Mcp\Tool;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\{McpTool, Schema};
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Mcp\Attribute\{McpToolGroup, McpToolRequires};
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Uuid\Uuid;

#[McpTool(
    name: 'inocean-blog-post-list',
    title: 'List Blog Posts',
    description: 'Search and filter blog posts in InoceanBlog, including drafts and published posts. Returns post metadata, category, SEO fields, and assigned tags. Respects sw-language-id with system language fallback.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('ino_blog_post:read')]
final class PostListTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Optional free-text search matching post title, excerpt, author, or slug.')]
        ?string $query = null,
        #[Schema(description: 'Optional 32-character hex Sales Channel UUID filter.')]
        ?string $salesChannelId = null,
        #[Schema(description: 'Optional 32-character hex Blog Category UUID filter.')]
        ?string $categoryId = null,
        #[Schema(description: 'Optional 32-character hex Shopware Tag UUID filter.')]
        ?string $tagId = null,
        #[Schema(description: 'Optional exact case-insensitive tag name filter.')]
        ?string $tagName = null,
        #[Schema(description: 'Optional filter for published (true) or draft (false) posts.')]
        ?bool $active = null,
        #[Schema(description: 'Optional filter for pinned posts.')]
        ?bool $pinned = null,
        #[Schema(description: 'Maximum number of posts to return (1–100). Default: 20.')]
        int $limit = 20,
        #[Schema(description: 'Pagination offset (>= 0). Default: 0.')]
        int $offset = 0,
    ): string {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilege($context, 'ino_blog_post:read')) {
            return $error;
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            return $this->error('limit must be between 1 and 100.', McpToolError::INVALID_ARGUMENTS);
        }
        if ($offset < 0) {
            return $this->error('offset must be 0 or greater.', McpToolError::INVALID_ARGUMENTS);
        }

        $languageId = strtolower($context->getLanguageId());
        $systemLanguageId = Defaults::LANGUAGE_SYSTEM;

        $where = ['1 = 1'];
        $params = [
            'langId' => Uuid::fromHexToBytes($languageId),
            'sysLangId' => Uuid::fromHexToBytes($systemLanguageId),
        ];

        $cleanQuery = self::normalizeOptionalText($query);
        if ($cleanQuery !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQuery);
            $params['queryLike'] = '%' . $escaped . '%';
            $where[] = '(COALESCE(pt.title, pt_sys.title) LIKE :queryLike OR COALESCE(pt.excerpt, pt_sys.excerpt) LIKE :queryLike OR p.author LIKE :queryLike OR COALESCE(pt.slug, pt_sys.slug) LIKE :queryLike)';
        }

        foreach ([
            'salesChannelId' => [$salesChannelId, 'p.sales_channel_id = UNHEX(:salesChannelId)'],
            'categoryId' => [$categoryId, 'p.category_id = UNHEX(:categoryId)'],
        ] as $paramName => [$raw, $condition]) {
            $clean = self::normalizeOptionalText($raw);
            if ($clean !== null) {
                $clean = strtolower($clean);
                if (!Uuid::isValid($clean)) {
                    return $this->error(sprintf('%s must be a valid 32-character hex UUID.', $paramName), McpToolError::INVALID_ARGUMENTS);
                }
                $where[] = $condition;
                $params[$paramName] = $clean;
            }
        }

        $cleanTagId = self::normalizeOptionalText($tagId);
        if ($cleanTagId !== null) {
            $cleanTagId = strtolower($cleanTagId);
            if (!Uuid::isValid($cleanTagId)) {
                return $this->error('tagId must be a valid 32-character hex UUID.', McpToolError::INVALID_ARGUMENTS);
            }
            $where[] = 'EXISTS (SELECT 1 FROM ino_blog_post_tag ptg WHERE ptg.post_id = p.id AND ptg.tag_id = UNHEX(:tagId))';
            $params['tagId'] = $cleanTagId;
        }

        $cleanTagName = self::normalizeOptionalText($tagName);
        if ($cleanTagName !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM ino_blog_post_tag ptg JOIN tag t ON t.id = ptg.tag_id WHERE ptg.post_id = p.id AND LOWER(t.name) = LOWER(:tagName))';
            $params['tagName'] = $cleanTagName;
        }

        if ($active !== null) {
            $where[] = 'p.active = :active';
            $params['active'] = $active ? 1 : 0;
        }

        if ($pinned !== null) {
            $where[] = 'p.pinned = :pinned';
            $params['pinned'] = $pinned ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);
        $baseJoins = <<<'SQL'
            FROM ino_blog_post p
            LEFT JOIN ino_blog_post_translation pt ON pt.ino_blog_post_id = p.id AND pt.language_id = :langId
            LEFT JOIN ino_blog_post_translation pt_sys ON pt_sys.ino_blog_post_id = p.id AND pt_sys.language_id = :sysLangId
            LEFT JOIN ino_blog_category_translation ct ON ct.ino_blog_category_id = p.category_id AND ct.language_id = :langId
            LEFT JOIN ino_blog_category_translation ct_sys ON ct_sys.ino_blog_category_id = p.category_id AND ct_sys.language_id = :sysLangId
            SQL;

        $total = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) $baseJoins WHERE $whereSql",
            $params,
        );

        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(p.id)) AS id,
                    COALESCE(pt.title, pt_sys.title) AS title,
                    COALESCE(pt.excerpt, pt_sys.excerpt) AS excerpt,
                    p.author,
                    LOWER(HEX(p.sales_channel_id)) AS salesChannelId,
                    LOWER(HEX(p.category_id)) AS categoryId,
                    COALESCE(ct.name, ct_sys.name) AS categoryName,
                    LOWER(HEX(p.cover_id)) AS coverId,
                    LOWER(HEX(p.video_id)) AS videoId,
                    p.active,
                    p.pinned,
                    p.indexable,
                    p.published_at AS publishedAt,
                    COALESCE(pt.slug, pt_sys.slug) AS slug,
                    COALESCE(pt.meta_title, pt_sys.meta_title) AS metaTitle,
                    COALESCE(pt.meta_description, pt_sys.meta_description) AS metaDescription,
                    p.created_at AS createdAt,
                    p.updated_at AS updatedAt
             $baseJoins
             WHERE $whereSql
             ORDER BY p.pinned DESC, p.created_at DESC, p.id DESC
             LIMIT $limit OFFSET $offset",
            $params,
        );

        $postIds = array_values(array_map(static fn (array $row): string => (string) $row['id'], $rows));
        $tagsByPost = $this->fetchTagsForPosts($postIds);

        $items = array_map(static function (array $row) use ($tagsByPost): array {
            $id = (string) $row['id'];

            return [
                'id' => $id,
                'title' => $row['title'] !== null ? (string) $row['title'] : '',
                'excerpt' => $row['excerpt'] !== null ? (string) $row['excerpt'] : null,
                'author' => (string) $row['author'],
                'salesChannelId' => (string) $row['salesChannelId'],
                'categoryId' => $row['categoryId'] !== null ? (string) $row['categoryId'] : null,
                'categoryName' => $row['categoryName'] !== null ? (string) $row['categoryName'] : null,
                'coverId' => $row['coverId'] !== null ? (string) $row['coverId'] : null,
                'videoId' => $row['videoId'] !== null ? (string) $row['videoId'] : null,
                'active' => (bool) $row['active'],
                'pinned' => (bool) $row['pinned'],
                'indexable' => (bool) $row['indexable'],
                'publishedAt' => $row['publishedAt'] !== null ? (string) $row['publishedAt'] : null,
                'slug' => $row['slug'] !== null ? (string) $row['slug'] : null,
                'metaTitle' => $row['metaTitle'] !== null ? (string) $row['metaTitle'] : null,
                'metaDescription' => $row['metaDescription'] !== null ? (string) $row['metaDescription'] : null,
                'tags' => $tagsByPost[$id] ?? [],
                'createdAt' => $row['createdAt'] !== null ? (string) $row['createdAt'] : null,
                'updatedAt' => $row['updatedAt'] !== null ? (string) $row['updatedAt'] : null,
            ];
        }, $rows);

        return $this->success($items, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * @param list<string> $postIds
     * @return array<string, list<array{id: string, name: string}>>
     */
    private function fetchTagsForPosts(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(ptg.post_id)) AS postId, LOWER(HEX(t.id)) AS tagId, t.name
             FROM ino_blog_post_tag ptg
             JOIN tag t ON t.id = ptg.tag_id
             WHERE ptg.post_id IN (:ids)
             ORDER BY t.name ASC',
            ['ids' => Uuid::fromHexToBytesList($postIds)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['postId']][] = [
                'id' => (string) $row['tagId'],
                'name' => (string) $row['name'],
            ];
        }

        return $grouped;
    }

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
