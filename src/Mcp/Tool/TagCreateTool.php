<?php declare(strict_types=1);

namespace Inocean\Blog\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\{McpTool, Schema};
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Mcp\Attribute\{McpToolGroup, McpToolRequires};
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;

#[McpTool(
    name: 'inocean-blog-tag-create',
    title: 'Create Blog Tag',
    description: 'Create a Shopware shared tag for blog posts. Supports case-insensitive deduplication by name so repeated runs reuse existing tags instead of creating duplicates. Defaults to dryRun=true to validate before saving.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('tag:create')]
#[McpToolRequires('tag:read')]
final class TagCreateTool extends McpToolResponse
{
    private const MAX_NAME_LENGTH = 255;

    public function __construct(
        private readonly EntityRepository $tags,
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Tag name (required, 1–255 characters).')]
        string $name,
        #[Schema(description: 'When true (default), return an existing tag with the same case-insensitive name instead of creating a duplicate.')]
        bool $deduplicateByName = true,
        #[Schema(description: 'Validate and roll back when true (default). Set false to save changes.')]
        bool $dryRun = true,
    ): string {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilege($context, 'tag:create')) {
            return $error;
        }

        $cleanName = trim($name);
        if ($cleanName === '' || mb_strlen($cleanName) > self::MAX_NAME_LENGTH) {
            return $this->error('Tag name is required and must be at most 255 characters.', McpToolError::INVALID_ARGUMENTS);
        }

        if ($deduplicateByName) {
            if ($error = $this->requirePrivilege($context, 'tag:read')) {
                return $error;
            }
            $existing = $this->connection->fetchAssociative(
                'SELECT LOWER(HEX(id)) AS id, name FROM tag WHERE LOWER(name) = LOWER(?) LIMIT 1',
                [$cleanName],
            );
            if ($existing !== false) {
                return $this->success([
                    'id' => strtolower((string) $existing['id']),
                    'name' => (string) $existing['name'],
                ], ['created' => false, 'duplicate' => true, 'dryRun' => $dryRun]);
            }
        }

        $id = Uuid::randomHex();
        $operation = function () use ($id, $cleanName, $context, $dryRun): string {
            $this->tags->create([['id' => $id, 'name' => $cleanName]], $context);

            return $this->success([
                'id' => $id,
                'name' => $cleanName,
            ], ['created' => true, 'duplicate' => false, 'dryRun' => $dryRun]);
        };

        if ($dryRun) {
            $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
            try {
                return $this->executeWithDryRun($this->connection, $context, $operation);
            } finally {
                $context->removeState(EntityIndexerRegistry::DISABLE_INDEXING);
            }
        }

        try {
            return $operation();
        } catch (ShopwareHttpException $exception) {
            return $this->error($exception->getMessage(), McpToolError::INVALID_ARGUMENTS);
        }
    }
}
