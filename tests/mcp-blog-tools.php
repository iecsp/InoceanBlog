<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Inocean\Blog\Mcp\Tool\{CategoryListTool, CategoryWriteTool, PostListTool, PostWriteTool, TagCreateTool, TagListTool};
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\{Request, RequestStack};

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL . $error->getTraceAsString() . PHP_EOL);
    exit(1);
});

$root = dirname(__DIR__, 4);
$autoload = require $root . '/vendor/autoload.php';
$autoload->addPsr4('Inocean\\Blog\\', dirname(__DIR__) . '/src');

function assertTool(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

function mcpProvider(Context $context): McpContextProvider
{
    $stack = new RequestStack();
    $request = new Request();
    $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
    $stack->push($request);

    return new McpContextProvider($stack);
}

final class FakeBlogConnection extends Connection
{
    /** @var list<string> */
    public array $headlessSalesChannels = [];
    /** @var list<string> */
    public array $salesChannels = [];
    /** @var list<string> */
    public array $mediaIds = [];
    /** @var array<string, array<string, mixed>> */
    public array $categories = [];
    /** @var array<string, array<string, mixed>> */
    public array $posts = [];
    /** @var array<string, array{id: string, name: string}> */
    public array $tags = [];
    /** @var array<string, list<string>> postId => list<tagId> */
    public array $postTags = [];
    public int $transactionsStarted = 0;
    public int $transactionsRolledBack = 0;

    public function __construct()
    {
    }

    public function beginTransaction(): void
    {
        ++$this->transactionsStarted;
    }

    public function rollBack(): void
    {
        ++$this->transactionsRolledBack;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'SELECT 1 FROM ino_blog_post WHERE id = UNHEX(?)')) {
            $id = strtolower((string) ($params[0] ?? ''));

            return isset($this->posts[$id]) ? 1 : false;
        }
        if (str_contains($query, 'SELECT 1 FROM sales_channel WHERE id = UNHEX(?)')) {
            $id = strtolower((string) ($params[0] ?? ''));

            return in_array($id, $this->salesChannels, true) ? 1 : false;
        }
        if (str_contains($query, 'SELECT 1 FROM `ino_blog_category` WHERE id = UNHEX(?)') || str_contains($query, 'SELECT 1 FROM ino_blog_category WHERE id = UNHEX(?)')) {
            $id = strtolower((string) ($params[0] ?? ''));

            return isset($this->categories[$id]) ? 1 : false;
        }
        if (str_contains($query, 'SELECT 1 FROM `media` WHERE id = UNHEX(?)')) {
            $id = strtolower((string) ($params[0] ?? ''));

            return in_array($id, $this->mediaIds, true) ? 1 : false;
        }
        if (str_contains($query, 'SELECT COUNT(*)') && str_contains($query, 'FROM ino_blog_post p')) {
            return count($this->filterPosts($params));
        }
        if (str_contains($query, 'SELECT COUNT(*)') && str_contains($query, 'FROM ino_blog_category c')) {
            return count($this->filterCategories($params));
        }
        if (str_contains($query, 'SELECT COUNT(*)') && str_contains($query, 'FROM tag t')) {
            return count($this->filterTags($query, $params));
        }

        return false;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM tag WHERE LOWER(name) = LOWER(?)')) {
            $needle = mb_strtolower((string) ($params[0] ?? ''));
            foreach ($this->tags as $tag) {
                if (mb_strtolower($tag['name']) === $needle) {
                    return $tag;
                }
            }

            return false;
        }

        return false;
    }

    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM sales_channel WHERE type_id = UNHEX(?)')) {
            return $this->headlessSalesChannels;
        }
        if (str_contains($query, 'FROM ino_blog_post_tag WHERE post_id = UNHEX(?)')) {
            $postId = strtolower((string) ($params[0] ?? ''));

            return $this->postTags[$postId] ?? [];
        }

        return [];
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM tag WHERE id IN (:ids)')) {
            $ids = array_map(static fn (string $bin): string => strtolower(Uuid::fromBytesToHex($bin)), $params['ids'] ?? []);
            $rows = [];
            foreach ($ids as $id) {
                if (isset($this->tags[$id])) {
                    $rows[] = $this->tags[$id];
                }
            }

            return $rows;
        }
        if (str_contains($query, 'FROM tag WHERE LOWER(name) IN (:names)')) {
            $names = $params['names'] ?? [];
            $rows = [];
            foreach ($this->tags as $tag) {
                if (in_array(mb_strtolower($tag['name']), $names, true)) {
                    $rows[] = $tag;
                }
            }

            return $rows;
        }
        if (str_contains($query, 'FROM ino_blog_post_tag ptg') && str_contains($query, 'WHERE ptg.post_id IN (:ids)')) {
            $postIds = array_map(static fn (string $bin): string => strtolower(Uuid::fromBytesToHex($bin)), $params['ids'] ?? []);
            $rows = [];
            foreach ($postIds as $postId) {
                foreach ($this->postTags[$postId] ?? [] as $tagId) {
                    if (isset($this->tags[$tagId])) {
                        $rows[] = ['postId' => $postId, 'tagId' => $tagId, 'name' => $this->tags[$tagId]['name']];
                    }
                }
            }

            return $rows;
        }
        if (str_contains($query, 'FROM ino_blog_category c')) {
            return $this->filterCategories($params);
        }
        if (str_contains($query, 'FROM ino_blog_post p')) {
            return $this->filterPosts($params);
        }
        if (str_contains($query, 'FROM tag t')) {
            return $this->filterTags($query, $params);
        }

        return [];
    }

    /** @return list<array<string, mixed>> */
    private function filterPosts(array $params): array
    {
        $result = [];
        foreach ($this->posts as $post) {
            if (isset($params['active']) && ((int) $post['active']) !== ((int) $params['active'])) {
                continue;
            }
            if (isset($params['tagId'])) {
                $assigned = $this->postTags[$post['id']] ?? [];
                if (!in_array(strtolower((string) $params['tagId']), $assigned, true)) {
                    continue;
                }
            }
            if (isset($params['tagName'])) {
                $needle = mb_strtolower((string) $params['tagName']);
                $matched = false;
                foreach ($this->postTags[$post['id']] ?? [] as $tagId) {
                    if (isset($this->tags[$tagId]) && mb_strtolower($this->tags[$tagId]['name']) === $needle) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            }
            $result[] = $post;
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function filterCategories(array $params): array
    {
        $result = [];
        foreach ($this->categories as $cat) {
            if (isset($params['queryLike'])) {
                $needle = trim((string) $params['queryLike'], '%');
                if (!str_contains(mb_strtolower((string) $cat['name']), mb_strtolower($needle))) {
                    continue;
                }
            }
            $result[] = $cat;
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function filterTags(string $query, array $params): array
    {
        $result = [];
        foreach ($this->tags as $tag) {
            $postCount = 0;
            foreach ($this->postTags as $tagIds) {
                if (in_array($tag['id'], $tagIds, true)) {
                    ++$postCount;
                }
            }
            if (str_contains($query, 'EXISTS (SELECT 1 FROM ino_blog_post_tag') && $postCount === 0) {
                continue;
            }
            if (isset($params['queryLike'])) {
                $needle = trim((string) $params['queryLike'], '%');
                if (!str_contains(mb_strtolower($tag['name']), mb_strtolower($needle))) {
                    continue;
                }
            }
            $result[] = ['id' => $tag['id'], 'name' => $tag['name'], 'postCount' => $postCount];
        }

        return $result;
    }
}

final class FakeRepo extends EntityRepository
{
    /** @var list<array<int, array<string, mixed>>> */
    public array $created = [];
    /** @var list<array<int, array<string, mixed>>> */
    public array $updated = [];
    /** @var list<array<int, array<string, mixed>>> */
    public array $deleted = [];

    public function __construct()
    {
    }

    public function create(array $data, Context $context): EntityWrittenContainerEvent
    {
        $this->created[] = $data;

        return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
    }

    public function update(array $data, Context $context): EntityWrittenContainerEvent
    {
        $this->updated[] = $data;

        return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
    }

    public function delete(array $ids, Context $context): EntityWrittenContainerEvent
    {
        $this->deleted[] = $ids;

        return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
    }
}

$connection = new FakeBlogConnection();
$channelId = Uuid::randomHex();
$categoryId = Uuid::randomHex();
$postId = Uuid::randomHex();
$tagCoffeeId = Uuid::randomHex();
$tagUnusedId = Uuid::randomHex();

$connection->headlessSalesChannels = [$channelId];
$connection->salesChannels = [$channelId];
$connection->categories[$categoryId] = [
    'id' => $categoryId,
    'name' => 'Brewing Guides',
    'description' => 'How to brew specialty coffee',
    'position' => 1,
    'postCount' => 1,
    'createdAt' => '2026-12-03 10:00:00.000',
    'updatedAt' => null,
];
$connection->tags[$tagCoffeeId] = ['id' => $tagCoffeeId, 'name' => 'Coffee'];
$connection->tags[$tagUnusedId] = ['id' => $tagUnusedId, 'name' => 'Tea'];
$connection->posts[$postId] = [
    'id' => $postId,
    'title' => 'Pour Over Basics',
    'excerpt' => 'A short guide',
    'author' => 'Albert',
    'salesChannelId' => $channelId,
    'categoryId' => $categoryId,
    'categoryName' => 'Brewing Guides',
    'coverId' => null,
    'videoId' => null,
    'active' => 1,
    'pinned' => 0,
    'indexable' => 1,
    'publishedAt' => '2026-12-03 12:00:00.000',
    'slug' => 'pour-over-basics',
    'metaTitle' => null,
    'metaDescription' => null,
    'createdAt' => '2026-12-03 10:00:00.000',
    'updatedAt' => null,
];
$connection->postTags[$postId] = [$tagCoffeeId];

$adminSource = new AdminApiSource(null, Uuid::randomHex());
$adminSource->setIsAdmin(true);
$adminContext = new Context($adminSource);

$noPrivSource = new AdminApiSource(Uuid::randomHex());
$noPrivSource->setPermissions([]);
$noPrivContext = new Context($noPrivSource);

// === 1. TagListTool ===
$tagListDenied = new TagListTool($connection, mcpProvider($noPrivContext));
$res = json_decode($tagListDenied(), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::MISSING_PRIVILEGE, 'TagListTool rejects callers without tag:read');

$tagList = new TagListTool($connection, mcpProvider($adminContext));
$res = json_decode($tagList(usedInBlogOnly: true), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true && $res['_meta']['total'] === 1 && $res['data'][0]['id'] === $tagCoffeeId && $res['data'][0]['postCount'] === 1,
    'TagListTool filters usedInBlogOnly=true and reports postCount',
);

// === 2. TagCreateTool ===
$tagRepo = new FakeRepo();
$tagCreateDenied = new TagCreateTool($tagRepo, $connection, mcpProvider($noPrivContext));
$res = json_decode($tagCreateDenied(name: 'Wholesale'), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::MISSING_PRIVILEGE, 'TagCreateTool rejects callers without tag:create');

$tagCreate = new TagCreateTool($tagRepo, $connection, mcpProvider($adminContext));
$res = json_decode($tagCreate(name: '   '), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::INVALID_ARGUMENTS, 'TagCreateTool rejects blank tag name');

$res = json_decode($tagCreate(name: 'coffee', dryRun: false), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true && $res['_meta']['duplicate'] === true && $res['_meta']['created'] === false && $res['data']['id'] === $tagCoffeeId && $tagRepo->created === [],
    'TagCreateTool deduplicates existing tag case-insensitively',
);

$res = json_decode($tagCreate(name: 'Wholesale', dryRun: true), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true && $res['_meta']['created'] === true && $res['_meta']['dryRun'] === true && $connection->transactionsRolledBack === 1 && count($tagRepo->created) === 1,
    'TagCreateTool validates and rolls back on dryRun=true',
);

// === 3. CategoryListTool & CategoryWriteTool ===
$catList = new CategoryListTool($connection, mcpProvider($adminContext));
$res = json_decode($catList(query: 'Brewing'), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === true && $res['_meta']['total'] === 1 && $res['data'][0]['id'] === $categoryId, 'CategoryListTool searches categories');

$catRepo = new FakeRepo();
$catWrite = new CategoryWriteTool($catRepo, $connection, mcpProvider($adminContext));
$res = json_decode($catWrite(dryRun: false), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::INVALID_ARGUMENTS, 'CategoryWriteTool requires name when creating');

$res = json_decode($catWrite(name: 'News', description: 'Company news', position: 2, dryRun: false), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true && $res['data']['operation'] === 'create' && $res['data']['name'] === 'News' && $res['data']['position'] === 2 && count($catRepo->created) === 1,
    'CategoryWriteTool creates category with typed parameters',
);

// === 4. PostListTool ===
$postListDenied = new PostListTool($connection, mcpProvider($noPrivContext));
$res = json_decode($postListDenied(), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::MISSING_PRIVILEGE, 'PostListTool rejects callers without ino_blog_post:read');

$postList = new PostListTool($connection, mcpProvider($adminContext));
$res = json_decode($postList(tagName: 'coffee'), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true
    && $res['_meta']['total'] === 1
    && $res['data'][0]['id'] === $postId
    && count($res['data'][0]['tags']) === 1
    && $res['data'][0]['tags'][0]['name'] === 'Coffee',
    'PostListTool filters by tagName and hydrates assigned tags',
);

// === 5. PostWriteTool (create with auto salesChannel + tagNames auto-create + existing tag reuse) ===
$postRepo = new FakeRepo();
$postTagRepo = new FakeRepo();
$postTagCreateRepo = new FakeRepo();

$postWriteDenied = new PostWriteTool($postRepo, $postTagRepo, $postTagCreateRepo, $connection, mcpProvider($noPrivContext));
$res = json_decode($postWriteDenied(title: 'Hello', author: 'Agent'), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::MISSING_PRIVILEGE, 'PostWriteTool rejects callers without ino_blog_post:create');

$postWrite = new PostWriteTool($postRepo, $postTagRepo, $postTagCreateRepo, $connection, mcpProvider($adminContext));

$res = json_decode($postWrite(author: 'Agent', dryRun: false), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::INVALID_ARGUMENTS, 'PostWriteTool requires title on create');

$res = json_decode($postWrite(
    title: '  Autumn Roasts  ',
    author: '  Editorial Agent  ',
    content: '<p>Fresh harvest</p>',
    categoryId: $categoryId,
    publishedAt: '2026-12-03T18:00:00Z',
    tagNames: '["coffee", "Seasonal"]',
    dryRun: false,
), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true
    && $res['data']['operation'] === 'create'
    && $res['data']['title'] === 'Autumn Roasts'
    && $res['data']['salesChannelId'] === $channelId
    && count($res['data']['tags']) === 2
    && count($res['_meta']['createdTags']) === 1
    && $res['_meta']['createdTags'][0]['name'] === 'Seasonal'
    && count($postTagCreateRepo->created) === 1
    && count($postRepo->created) === 1
    && count($postTagRepo->created) === 1
    && count($postTagRepo->created[0]) === 2,
    'PostWriteTool creates post, infers single headless channel, reuses existing tag, and auto-creates missing tag',
);

// === 6. PostWriteTool update replaces tags (deletes removed, adds new) ===
$res = json_decode($postWrite(
    id: $postId,
    tagIds: json_encode([$tagUnusedId], JSON_THROW_ON_ERROR),
    dryRun: false,
), true, flags: JSON_THROW_ON_ERROR);
assertTool(
    $res['success'] === true
    && $res['data']['operation'] === 'update'
    && count($res['data']['tags']) === 1
    && $res['data']['tags'][0]['id'] === $tagUnusedId
    && count($postTagRepo->deleted) === 1
    && $postTagRepo->deleted[0][0] === ['postId' => $postId, 'tagId' => $tagCoffeeId]
    && count($postTagRepo->created) === 2
    && $postTagRepo->created[1][0] === ['postId' => $postId, 'tagId' => $tagUnusedId],
    'PostWriteTool replaces tags on update by deleting removed links and adding new links',
);

// === 7. PostWriteTool rejects creating missing tag when caller lacks tag:create ===
$noTagCreateSource = new AdminApiSource(Uuid::randomHex());
$noTagCreateSource->setPermissions(['ino_blog_post:create', 'ino_blog_post_tag:create', 'tag:read']);
$noTagCreateTool = new PostWriteTool($postRepo, $postTagRepo, $postTagCreateRepo, $connection, mcpProvider(new Context($noTagCreateSource)));
$res = json_decode($noTagCreateTool(
    title: 'Need Tag Priv',
    author: 'Agent',
    tagNames: '["BrandNewTag"]',
    dryRun: false,
), true, flags: JSON_THROW_ON_ERROR);
assertTool($res['success'] === false && $res['code'] === McpToolError::MISSING_PRIVILEGE, 'PostWriteTool enforces tag:create when auto-creating missing tag');

echo "ALL MCP BLOG TOOLS TESTS PASSED\n";
