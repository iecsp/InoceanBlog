<?php declare(strict_types=1);

namespace Inocean\Blog\Mcp\Tool;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\{McpTool, Schema};
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Mcp\Attribute\{McpToolGroup, McpToolRequires};
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;

#[McpTool(
    name: 'inocean-blog-post-write',
    title: 'Create or Update Blog Post',
    description: 'Create a new blog post draft or update an existing blog post in InoceanBlog, including title, author, content, category, SEO metadata, publication schedule, and Shopware tags (by tagIds or tagNames). Set sw-language-id header to edit a specific translation. Defaults to dryRun=true to validate before saving.',
)]
#[McpToolGroup('inocean-blog')]
#[McpToolRequires('ino_blog_post:create')]
#[McpToolRequires('ino_blog_post:update')]
#[McpToolRequires('ino_blog_post_tag:create')]
#[McpToolRequires('ino_blog_post_tag:delete')]
#[McpToolRequires('tag:read')]
#[McpToolRequires('tag:create')]
final class PostWriteTool extends McpToolResponse
{
    private const MAX_TEXT_LENGTH = 255;
    private const MAX_SLUG_LENGTH = 100;
    private const MAX_TAGS = 50;

    public function __construct(
        private readonly EntityRepository $posts,
        private readonly EntityRepository $postTags,
        private readonly EntityRepository $tags,
        private readonly Connection $connection,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Optional 32-character hex UUID of an existing blog post to update. Omit to create a new blog post.')]
        ?string $id = null,
        #[Schema(description: 'Post title (required when creating, max 255 characters).')]
        ?string $title = null,
        #[Schema(description: 'Author display name (required when creating, max 255 characters).')]
        ?string $author = null,
        #[Schema(description: '32-character hex Sales Channel UUID. Optional when creating if exactly one active headless sales channel exists; otherwise required.')]
        ?string $salesChannelId = null,
        #[Schema(description: 'Optional short summary / excerpt.')]
        ?string $excerpt = null,
        #[Schema(description: 'Optional article body in HTML.')]
        ?string $content = null,
        #[Schema(description: 'Optional 32-character hex Blog Category UUID. Pass empty string "" on update to clear.')]
        ?string $categoryId = null,
        #[Schema(description: 'Optional 32-character hex Shopware Media UUID for cover image. Pass empty string "" on update to clear.')]
        ?string $coverId = null,
        #[Schema(description: 'Optional 32-character hex Shopware Media UUID for video. Pass empty string "" on update to clear.')]
        ?string $videoId = null,
        #[Schema(description: 'Whether the post is published (defaults to false draft on create).')]
        ?bool $active = null,
        #[Schema(description: 'Whether the post is pinned to the top (defaults to false on create).')]
        ?bool $pinned = null,
        #[Schema(description: 'Whether search engines may index the post (defaults to true on create).')]
        ?bool $indexable = null,
        #[Schema(description: 'Optional UTC ISO 8601 publication timestamp (e.g. 2026-12-03T12:00:00Z). Pass empty string "" on update to clear.')]
        ?string $publishedAt = null,
        #[Schema(description: 'Optional SEO meta title (max 255 characters). Pass empty string "" on update to clear.')]
        ?string $metaTitle = null,
        #[Schema(description: 'Optional SEO meta description (max 255 characters). Pass empty string "" on update to clear.')]
        ?string $metaDescription = null,
        #[Schema(description: 'Optional URL slug (max 100 characters). Pass empty string "" on update to clear.')]
        ?string $slug = null,
        #[Schema(description: 'Optional JSON array of 32-character hex Shopware tag UUIDs to assign (replaces existing tags on update; pass "[]" to clear tags). Example: ["0190..."]')]
        ?string $tagIds = null,
        #[Schema(description: 'Optional JSON array of tag names to assign (replaces existing tags on update; existing tags are matched case-insensitively and missing tags are created automatically). Example: ["Coffee","Wholesale"]')]
        ?string $tagNames = null,
        #[Schema(description: 'Validate and roll back when true (default). Set false to save changes.')]
        bool $dryRun = true,
    ): string {
        $context = $this->contextProvider->getContext();

        $cleanId = self::normalizeOptionalText($id);
        $isUpdate = $cleanId !== null;
        $action = $isUpdate ? 'update' : 'create';

        if ($error = $this->requirePrivilege($context, "ino_blog_post:$action")) {
            return $error;
        }

        if ($isUpdate) {
            $cleanId = strtolower($cleanId);
            if (!Uuid::isValid($cleanId)) {
                return $this->error('id must be a valid 32-character hex UUID.', McpToolError::INVALID_ARGUMENTS);
            }
            if (!$this->connection->fetchOne('SELECT 1 FROM ino_blog_post WHERE id = UNHEX(?)', [$cleanId])) {
                return $this->error(sprintf('Blog post "%s" not found.', $cleanId), McpToolError::NOT_FOUND);
            }
            $postId = $cleanId;
        } else {
            $postId = Uuid::randomHex();
        }

        $postData = [];

        if ($title !== null) {
            $cleanTitle = trim($title);
            if ($cleanTitle === '' || mb_strlen($cleanTitle) > self::MAX_TEXT_LENGTH) {
                return $this->error('title must be between 1 and 255 characters.', McpToolError::INVALID_ARGUMENTS);
            }
            $postData['title'] = $cleanTitle;
        } elseif (!$isUpdate) {
            return $this->error('title is required when creating a blog post.', McpToolError::INVALID_ARGUMENTS);
        }

        if ($author !== null) {
            $cleanAuthor = trim($author);
            if ($cleanAuthor === '' || mb_strlen($cleanAuthor) > self::MAX_TEXT_LENGTH) {
                return $this->error('author must be between 1 and 255 characters.', McpToolError::INVALID_ARGUMENTS);
            }
            $postData['author'] = $cleanAuthor;
        } elseif (!$isUpdate) {
            return $this->error('author is required when creating a blog post.', McpToolError::INVALID_ARGUMENTS);
        }

        if ($salesChannelId !== null) {
            $cleanChannelId = strtolower(trim($salesChannelId));
            if (!Uuid::isValid($cleanChannelId)) {
                return $this->error('salesChannelId must be a valid 32-character hex UUID.', McpToolError::INVALID_ARGUMENTS);
            }
            if (!$this->connection->fetchOne('SELECT 1 FROM sales_channel WHERE id = UNHEX(?)', [$cleanChannelId])) {
                return $this->error(sprintf('Sales channel "%s" not found.', $cleanChannelId), McpToolError::NOT_FOUND);
            }
            $postData['salesChannelId'] = $cleanChannelId;
        } elseif (!$isUpdate) {
            $resolvedChannel = $this->resolveSingleHeadlessSalesChannel();
            if ($resolvedChannel === null) {
                return $this->error(
                    'salesChannelId is required when creating a blog post (no single default active headless sales channel could be inferred).',
                    McpToolError::INVALID_ARGUMENTS,
                );
            }
            $postData['salesChannelId'] = $resolvedChannel;
        }

        foreach ([
            'categoryId' => [$categoryId, 'ino_blog_category', 'Blog category'],
            'coverId' => [$coverId, 'media', 'Cover media'],
            'videoId' => [$videoId, 'media', 'Video media'],
        ] as $field => [$raw, $table, $label]) {
            if ($raw === null) {
                continue;
            }
            $trimmed = trim($raw);
            if ($trimmed === '') {
                $postData[$field] = null;
                continue;
            }
            $candidate = strtolower($trimmed);
            if (!Uuid::isValid($candidate)) {
                return $this->error(sprintf('%s must be a valid 32-character hex UUID.', $field), McpToolError::INVALID_ARGUMENTS);
            }
            if (!$this->connection->fetchOne("SELECT 1 FROM `$table` WHERE id = UNHEX(?)", [$candidate])) {
                return $this->error(sprintf('%s "%s" not found.', $label, $candidate), McpToolError::NOT_FOUND);
            }
            $postData[$field] = $candidate;
        }

        if ($excerpt !== null) {
            $postData['excerpt'] = self::normalizeOptionalText($excerpt);
        }
        if ($content !== null) {
            $postData['content'] = self::normalizeOptionalText($content);
        }
        if ($active !== null) {
            $postData['active'] = $active;
        }
        if ($pinned !== null) {
            $postData['pinned'] = $pinned;
        }
        if ($indexable !== null) {
            $postData['indexable'] = $indexable;
        }

        if ($publishedAt !== null) {
            $trimmed = trim($publishedAt);
            if ($trimmed === '') {
                $postData['publishedAt'] = null;
            } else {
                $parsed = self::parseIsoDateTime($trimmed);
                if ($parsed === null) {
                    return $this->error('publishedAt must be a valid ISO 8601 timestamp (e.g. 2026-12-03T12:00:00Z).', McpToolError::INVALID_ARGUMENTS);
                }
                $postData['publishedAt'] = $parsed;
            }
        }

        foreach ([
            'metaTitle' => [$metaTitle, self::MAX_TEXT_LENGTH],
            'metaDescription' => [$metaDescription, self::MAX_TEXT_LENGTH],
            'slug' => [$slug, self::MAX_SLUG_LENGTH],
        ] as $field => [$raw, $maxLength]) {
            if ($raw === null) {
                continue;
            }
            $normalized = self::normalizeOptionalText($raw);
            if ($normalized !== null && mb_strlen($normalized) > $maxLength) {
                return $this->error(sprintf('%s must be at most %d characters.', $field, $maxLength), McpToolError::INVALID_ARGUMENTS);
            }
            $postData[$field] = $normalized;
        }

        $hasTagUpdate = $tagIds !== null || $tagNames !== null;
        if ($postData === [] && !$hasTagUpdate) {
            return $this->error('Provide at least one field or tag parameter to update.', McpToolError::INVALID_ARGUMENTS);
        }

        $resolvedTags = [];
        $tagsToCreate = [];
        $tagLinksToAdd = [];
        $tagLinksToRemove = [];

        if ($hasTagUpdate) {
            $tagResolution = $this->resolveTags($tagIds, $tagNames, $context);
            if (\is_string($tagResolution)) {
                return $tagResolution;
            }
            $resolvedTags = $tagResolution['resolved'];
            $tagsToCreate = $tagResolution['toCreate'];

            $desiredTagIds = array_column($resolvedTags, 'id');
            $existingTagIds = $isUpdate ? $this->fetchPostTagIds($postId) : [];

            $tagLinksToAdd = array_values(array_diff($desiredTagIds, $existingTagIds));
            $tagLinksToRemove = array_values(array_diff($existingTagIds, $desiredTagIds));

            if ($tagLinksToAdd !== [] && ($error = $this->requirePrivilege($context, 'ino_blog_post_tag:create'))) {
                return $error;
            }
            if ($tagLinksToRemove !== [] && ($error = $this->requirePrivilege($context, 'ino_blog_post_tag:delete'))) {
                return $error;
            }
        }

        $operation = function () use (
            $action,
            $postId,
            $postData,
            $hasTagUpdate,
            $resolvedTags,
            $tagsToCreate,
            $tagLinksToAdd,
            $tagLinksToRemove,
            $context,
            $dryRun,
        ): string {
            if ($tagsToCreate !== []) {
                $this->tags->create($tagsToCreate, $context);
            }

            if ($postData !== []) {
                $payload = $postData;
                $payload['id'] = $postId;
                $this->posts->{$action}([$payload], $context);
            }

            if ($tagLinksToRemove !== []) {
                $this->postTags->delete(
                    array_map(static fn (string $tagId): array => ['postId' => $postId, 'tagId' => $tagId], $tagLinksToRemove),
                    $context,
                );
            }

            if ($tagLinksToAdd !== []) {
                $this->postTags->create(
                    array_map(static fn (string $tagId): array => ['postId' => $postId, 'tagId' => $tagId], $tagLinksToAdd),
                    $context,
                );
            }

            $result = array_merge(['id' => $postId, 'operation' => $action], $postData);
            if ($hasTagUpdate) {
                $result['tags'] = $resolvedTags;
            }

            $meta = ['dryRun' => $dryRun];
            if ($tagsToCreate !== []) {
                $meta['createdTags'] = $tagsToCreate;
            }

            return $this->success($result, $meta);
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

    /**
     * @return array{resolved: list<array{id: string, name: string}>, toCreate: list<array{id: string, name: string}>}|string
     */
    private function resolveTags(?string $tagIdsJson, ?string $tagNamesJson, \Shopware\Core\Framework\Context $context): array|string
    {
        $requestedIds = [];
        if ($tagIdsJson !== null) {
            $decoded = $this->decodeJsonOrError($tagIdsJson, 'tagIds');
            if (\is_string($decoded)) {
                return $decoded;
            }
            if (!array_is_list($decoded) || \count($decoded) > self::MAX_TAGS) {
                return $this->error(sprintf('tagIds must be a JSON array with at most %d items.', self::MAX_TAGS), McpToolError::INVALID_ARGUMENTS);
            }
            foreach ($decoded as $index => $rawId) {
                if (!\is_string($rawId)) {
                    return $this->error(sprintf('tagIds[%d] must be a 32-character hex UUID string.', $index), McpToolError::INVALID_ARGUMENTS);
                }
                $candidate = strtolower(trim($rawId));
                if (!Uuid::isValid($candidate)) {
                    return $this->error(sprintf('tagIds[%d] must be a valid 32-character hex UUID.', $index), McpToolError::INVALID_ARGUMENTS);
                }
                $requestedIds[$candidate] = $candidate;
            }
        }

        $requestedNames = [];
        if ($tagNamesJson !== null) {
            $decoded = $this->decodeJsonOrError($tagNamesJson, 'tagNames');
            if (\is_string($decoded)) {
                return $decoded;
            }
            if (!array_is_list($decoded) || \count($decoded) > self::MAX_TAGS) {
                return $this->error(sprintf('tagNames must be a JSON array with at most %d items.', self::MAX_TAGS), McpToolError::INVALID_ARGUMENTS);
            }
            foreach ($decoded as $index => $rawName) {
                if (!\is_string($rawName)) {
                    return $this->error(sprintf('tagNames[%d] must be a non-empty string.', $index), McpToolError::INVALID_ARGUMENTS);
                }
                $cleanName = trim($rawName);
                if ($cleanName === '' || mb_strlen($cleanName) > self::MAX_TEXT_LENGTH) {
                    return $this->error(sprintf('tagNames[%d] must be between 1 and 255 characters.', $index), McpToolError::INVALID_ARGUMENTS);
                }
                $key = mb_strtolower($cleanName);
                if (!isset($requestedNames[$key])) {
                    $requestedNames[$key] = $cleanName;
                }
            }
        }

        if ($requestedIds === [] && $requestedNames === []) {
            return ['resolved' => [], 'toCreate' => []];
        }

        if ($error = $this->requirePrivilege($context, 'tag:read')) {
            return $error;
        }

        $resolvedById = [];

        if ($requestedIds !== []) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(id)) AS id, name FROM tag WHERE id IN (:ids)',
                ['ids' => Uuid::fromHexToBytesList(array_values($requestedIds))],
                ['ids' => ArrayParameterType::BINARY],
            );
            foreach ($rows as $row) {
                $id = strtolower((string) $row['id']);
                $resolvedById[$id] = ['id' => $id, 'name' => (string) $row['name']];
            }
            foreach ($requestedIds as $id) {
                if (!isset($resolvedById[$id])) {
                    return $this->error(sprintf('Tag "%s" not found.', $id), McpToolError::NOT_FOUND);
                }
            }
        }

        $toCreate = [];
        if ($requestedNames !== []) {
            $lowerNames = array_keys($requestedNames);
            $rows = $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(id)) AS id, name FROM tag WHERE LOWER(name) IN (:names)',
                ['names' => $lowerNames],
                ['names' => ArrayParameterType::STRING],
            );
            $foundByLower = [];
            foreach ($rows as $row) {
                $lower = mb_strtolower((string) $row['name']);
                if (!isset($foundByLower[$lower])) {
                    $foundByLower[$lower] = ['id' => strtolower((string) $row['id']), 'name' => (string) $row['name']];
                }
            }

            foreach ($requestedNames as $lower => $displayName) {
                if (isset($foundByLower[$lower])) {
                    $tag = $foundByLower[$lower];
                    $resolvedById[$tag['id']] = $tag;
                } else {
                    $newId = Uuid::randomHex();
                    $tag = ['id' => $newId, 'name' => $displayName];
                    $toCreate[] = $tag;
                    $resolvedById[$newId] = $tag;
                }
            }

            if ($toCreate !== [] && ($error = $this->requirePrivilege($context, 'tag:create'))) {
                return $error;
            }
        }

        if (\count($resolvedById) > self::MAX_TAGS) {
            return $this->error(sprintf('A post can be assigned at most %d tags in a single call.', self::MAX_TAGS), McpToolError::INVALID_ARGUMENTS);
        }

        return [
            'resolved' => array_values($resolvedById),
            'toCreate' => $toCreate,
        ];
    }

    /**
     * @return list<string>
     */
    private function fetchPostTagIds(string $postId): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(tag_id)) FROM ino_blog_post_tag WHERE post_id = UNHEX(?)',
            [$postId],
        );

        return array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), $ids));
    }

    private function resolveSingleHeadlessSalesChannel(): ?string
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id = UNHEX(?) AND active = 1 LIMIT 2',
            [Defaults::SALES_CHANNEL_TYPE_API],
        );

        return \count($ids) === 1 ? strtolower((string) $ids[0]) : null;
    }

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function parseIsoDateTime(string $value): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $value)) {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
