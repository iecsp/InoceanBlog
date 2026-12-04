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
    name: 'inocean-blog-category-write',
    title: 'Create or Update Blog Category',
    description: 'Create a new blog category or update an existing blog category, including its localized name, description, and sort position. Set sw-language-id header to edit a specific translation. Defaults to dryRun=true to validate before saving.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('ino_blog_category:create')]
#[McpToolRequires('ino_blog_category:update')]
final class CategoryWriteTool extends McpToolResponse
{
    private const MAX_NAME_LENGTH = 255;

    public function __construct(
        private readonly EntityRepository $categories,
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Optional 32-character hex UUID of an existing blog category to update. Omit to create a new category.')]
        ?string $id = null,
        #[Schema(description: 'Category name (required when creating, max 255 characters).')]
        ?string $name = null,
        #[Schema(description: 'Optional category description. Pass empty string "" on update to clear.')]
        ?string $description = null,
        #[Schema(description: 'Optional integer sort position (defaults to 0 on create).')]
        ?int $position = null,
        #[Schema(description: 'Validate and roll back when true (default). Set false to save changes.')]
        bool $dryRun = true,
    ): string {
        $context = $this->contextProvider->getContext();

        $cleanId = self::normalizeOptionalText($id);
        $isUpdate = $cleanId !== null;
        $action = $isUpdate ? 'update' : 'create';

        if ($error = $this->requirePrivilege($context, "ino_blog_category:$action")) {
            return $error;
        }

        if ($isUpdate) {
            $cleanId = strtolower($cleanId);
            if (!Uuid::isValid($cleanId)) {
                return $this->error('id must be a valid 32-character hex UUID.', McpToolError::INVALID_ARGUMENTS);
            }
            if (!$this->connection->fetchOne('SELECT 1 FROM ino_blog_category WHERE id = UNHEX(?)', [$cleanId])) {
                return $this->error(sprintf('Blog category "%s" not found.', $cleanId), McpToolError::NOT_FOUND);
            }
            $categoryId = $cleanId;
        } else {
            $categoryId = Uuid::randomHex();
        }

        $data = [];

        if ($name !== null) {
            $cleanName = trim($name);
            if ($cleanName === '' || mb_strlen($cleanName) > self::MAX_NAME_LENGTH) {
                return $this->error('name must be between 1 and 255 characters.', McpToolError::INVALID_ARGUMENTS);
            }
            $data['name'] = $cleanName;
        } elseif (!$isUpdate) {
            return $this->error('name is required when creating a blog category.', McpToolError::INVALID_ARGUMENTS);
        }

        if ($description !== null) {
            $data['description'] = self::normalizeOptionalText($description);
        }

        if ($position !== null) {
            $data['position'] = $position;
        }

        if ($data === []) {
            return $this->error('Provide at least one field to update.', McpToolError::INVALID_ARGUMENTS);
        }

        $payload = $data;
        $payload['id'] = $categoryId;

        $operation = function () use ($action, $payload, $data, $categoryId, $context, $dryRun): string {
            $this->categories->{$action}([$payload], $context);

            return $this->success(
                array_merge(['id' => $categoryId, 'operation' => $action], $data),
                ['dryRun' => $dryRun],
            );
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

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
