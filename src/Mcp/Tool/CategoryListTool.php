<?php declare(strict_types=1);

namespace Inocean\Blog\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\{McpTool, Schema};
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Mcp\Attribute\{McpToolGroup, McpToolRequires};
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Uuid\Uuid;

#[McpTool(
    name: 'inocean-blog-category-list',
    title: 'List Blog Categories',
    description: 'List and search blog categories in InoceanBlog with localized names, descriptions, sort positions, and post counts. Respects sw-language-id with system language fallback.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('ino_blog_category:read')]
final class CategoryListTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Optional free-text search matching category name or description.')]
        ?string $query = null,
        #[Schema(description: 'Maximum number of categories to return (1–100). Default: 50.')]
        int $limit = 50,
        #[Schema(description: 'Pagination offset (>= 0). Default: 0.')]
        int $offset = 0,
    ): string {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilege($context, 'ino_blog_category:read')) {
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
            $where[] = '(COALESCE(ct.name, ct_sys.name) LIKE :queryLike OR COALESCE(ct.description, ct_sys.description) LIKE :queryLike)';
        }

        $whereSql = implode(' AND ', $where);
        $baseJoins = <<<'SQL'
            FROM ino_blog_category c
            LEFT JOIN ino_blog_category_translation ct ON ct.ino_blog_category_id = c.id AND ct.language_id = :langId
            LEFT JOIN ino_blog_category_translation ct_sys ON ct_sys.ino_blog_category_id = c.id AND ct_sys.language_id = :sysLangId
            SQL;

        $total = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) $baseJoins WHERE $whereSql",
            $params,
        );

        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(c.id)) AS id,
                    COALESCE(ct.name, ct_sys.name) AS name,
                    COALESCE(ct.description, ct_sys.description) AS description,
                    c.position,
                    (SELECT COUNT(*) FROM ino_blog_post p WHERE p.category_id = c.id) AS postCount,
                    c.created_at AS createdAt,
                    c.updated_at AS updatedAt
             $baseJoins
             WHERE $whereSql
             ORDER BY c.position ASC, COALESCE(ct.name, ct_sys.name) ASC, c.id ASC
             LIMIT $limit OFFSET $offset",
            $params,
        );

        $items = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => $row['name'] !== null ? (string) $row['name'] : '',
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'position' => (int) $row['position'],
            'postCount' => (int) $row['postCount'],
            'createdAt' => $row['createdAt'] !== null ? (string) $row['createdAt'] : null,
            'updatedAt' => $row['updatedAt'] !== null ? (string) $row['updatedAt'] : null,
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
