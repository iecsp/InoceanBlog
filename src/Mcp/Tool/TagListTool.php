<?php declare(strict_types=1);

namespace Inocean\Blog\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\{McpTool, Schema};
use Shopware\Core\Framework\Mcp\Attribute\{McpToolGroup, McpToolRequires};
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(
    name: 'inocean-blog-tag-list',
    title: 'List Blog Tags',
    description: 'List and search Shopware shared tags available for blog posts, including how many blog posts use each tag.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('tag:read')]
final class TagListTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Optional free-text search matching tag name.')]
        ?string $query = null,
        #[Schema(description: 'When true, only return tags currently assigned to at least one blog post. Default: false.')]
        bool $usedInBlogOnly = false,
        #[Schema(description: 'Maximum number of tags to return (1–100). Default: 50.')]
        int $limit = 50,
        #[Schema(description: 'Pagination offset (>= 0). Default: 0.')]
        int $offset = 0,
    ): string {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilege($context, 'tag:read')) {
            return $error;
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            return $this->error('limit must be between 1 and 100.', McpToolError::INVALID_ARGUMENTS);
        }
        if ($offset < 0) {
            return $this->error('offset must be 0 or greater.', McpToolError::INVALID_ARGUMENTS);
        }

        $where = ['1 = 1'];
        $params = [];

        $cleanQuery = self::normalizeOptionalText($query);
        if ($cleanQuery !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQuery);
            $where[] = 't.name LIKE :queryLike';
            $params['queryLike'] = '%' . $escaped . '%';
        }

        if ($usedInBlogOnly) {
            $where[] = 'EXISTS (SELECT 1 FROM ino_blog_post_tag ptg WHERE ptg.tag_id = t.id)';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM tag t WHERE $whereSql",
            $params,
        );

        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(t.id)) AS id,
                    t.name,
                    (SELECT COUNT(*) FROM ino_blog_post_tag ptg WHERE ptg.tag_id = t.id) AS postCount
             FROM tag t
             WHERE $whereSql
             ORDER BY t.name ASC, t.id ASC
             LIMIT $limit OFFSET $offset",
            $params,
        );

        $items = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'postCount' => (int) $row['postCount'],
        ], $rows);

        return $this->success($items, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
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
