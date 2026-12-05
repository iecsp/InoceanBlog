# InoceanBlog

Shopware 6.7.16.0 的无头博客插件。Composer 包为 `inocean/blog`，数据库表为 `ino_blog_*`。后台入口为 **Content → Blog**，界面提供英文、简体中文及繁体中文（`zh-TW`、`zh-HK`）。

想了解 Shopware 6 在餐饮场景中的应用？欢迎访问 [IECSP 官网 · iecsp.com](https://iecsp.com/)，了解基于 Shopware 6 的餐饮运营平台 inocean ROP。

## 安装与编辑

在 Shopware 项目根目录运行：

```bash
bin/console plugin:refresh
bin/console plugin:install --activate InoceanBlog
bin/console assets:install
bin/console cache:clear
```

插件自带基于 Shopware 6.7.16.0 构建的后台资源。修改 Vue 源码后使用项目的 `bin/build-administration.sh` 重新构建。后台用户可通过 **Settings → Users & permissions** 分配 Blog 权限。上传或管理媒体需要相应的 Shopware 媒体权限。

先创建分类和系统语言文章，再用详情页语言切换器补充译文。标题、摘要、正文、分类名称和描述、URL 别名及 SEO 元数据按语言保存，未提供的字段沿用 Shopware 语言回退。作者默认为当前后台用户姓名，可改为对外署名。每篇文章绑定一个 Headless 销售渠道，可选择一个分类。正文编辑器可从媒体库插图。头图和视频为独立媒体字段，前端可用 `cover.url` 和 `video.url` 渲染。后台发布时间按编辑者的 Shopware 时区显示，API 返回带时区的时间。启用发布且到达发布时间后，文章才会出现在公开读取接口。

## Nuxt 接入

所有接口使用 `GET`，请求携带 Shopware 的 `sw-access-key`，并按需携带 `sw-language-id`。

| 路径 | 响应 |
| --- | --- |
| `/store-api/ino-blog/posts` | 分页摘要，置顶优先，其次按发布时间排序。支持 `page`、`limit`、`q` 和 `categoryId` |
| `/store-api/ino-blog/posts/{postId}` | 文章详情，包括清理后的正文 HTML、纯文本、媒体、作者、发布时间、SEO 元数据 |
| `/store-api/ino-blog/resolve?path=blog/your-slug` | 按当前渠道和语言解析文章 SEO 路径或旧别名，返回文章详情及当前 `seoPath` |
| `/store-api/ino-blog/categories` | 该渠道下含已发布文章的分类。支持 `page`、`limit` |
| `/store-api/ino-blog/index` | 提供给站内搜索或 AI 索引任务的分页全文，按发布时间排序，支持与文章列表相同的查询参数 |
| `/store-api/ino-blog/feed.xml` | RSS 2.0，按发布时间排序，包含带 canonical URL 的可索引文章，支持与索引相同的查询参数 |

分页对象返回 `elements`、`total`、`page`、`limit`，默认每页 20 条，最多 100 条。未发布、尚未到发布时间及其他销售渠道的文章不可读取。关闭索引的文章仍可正常浏览，详情返回 `X-Robots-Tag: noindex`，并从全文索引、RSS 和 sitemap 中排除。Nuxt 渲染时也应根据 `indexable` 输出相应的 robots 指令。

### SEO 与爬虫

1. 升级到 1.2.1 后运行 `bin/console dal:refresh:index --only=ino_blog_post.seo-url`，为现有文章重建路径。后台保存文章或译文后也会走同一索引。自 1.2.1 起，Headless 渠道会按 `sales_channel_language` 为每种语言写入相对 SEO 路径，即使该语言没有 **External storefront** 域名。Store API 因此可以返回 `seoPath`，`/store-api/ino-blog/resolve?path=blog/<slug>` 也能解析。绝对 `canonicalUrl`、RSS 和 Shopware sitemap 仍由 `PublishedPosts::domain()` 取域名，需要为每种语言配置 Nuxt 域名并标记 **External storefront**。
2. 前端优先使用 API 返回的 `seoPath`。默认模板使用后台按语言填写的 URL 别名，例 `blog/inocean-intelligent-marketing`。未填写别名时使用连字符分隔的标题，并附加文章 ID 以避免同名冲突。通过 `/ino-blog/resolve` 读取文章时，历史别名仍可解析，前端应对旧别名和旧 ID 路径返回 301 到当前 SEO URL。
3. Nuxt 应服务端渲染可索引文章并输出 canonical、SEO 标题和描述。可用详情数据生成 Schema.org `BlogPosting`。在 Nuxt 域名下公开 Shopware 生成的 sitemap，代理 RSS 接口并在 HTML 中声明 feed 链接。由 Nuxt 服务端注入渠道与语言参数，便于爬虫和订阅工具访问。要构建 AI 检索索引，可遍历 `/index`，定期移除列表中已不存在的条目。

Shopware 参考：[无头 SEO URL 解析](https://developer.shopware.com/frontends/frontends-recipes/context/url-resolving.html)、[原生无头 sitemap](https://developer.shopware.com/release-notes/6.7/6.7.15.0.html)。

## 兼容性

后台使用 Shopware 自带的 Meteor 5.8.0 和 Vue SFC，使用 6.7.16.0 的 Vite 扩展构建。服务与路由由 PHP 配置。Composer 包允许 6.7.16+ 和 6.8.x。已在 6.7.16.0 验证，6.8 是预适配范围，正式版本需要重新运行安装、构建与集成测试。

## 1.1 文章预览、标签与查询

详情页的 **Preview / 预览** 使用当前表单的内容，包括尚未保存的正文、摘要、署名和媒体。预览正文与 Store API 使用同一套 HTML 清理规则。Nuxt 可以独立定义页面样式与排版。

在文章表单中可选用 Shopware 的共享标签。文章列表、详情和全文索引返回 `tags: [{ id, name }]`。文章列表、全文索引和 RSS 都支持以下参数：

| 参数 | 用途 |
| --- | --- |
| `page`, `limit` | 页码与每页条数 |
| `q` | 标题、摘要和正文关键词 |
| `categoryId`, `tagId` | 按分类或标签 UUID 筛选，可组合 |
| `publishedFrom`, `publishedTo` | 含首尾的 UTC 日期范围，格式为 `YYYY-MM-DD` |
| `sort` | `pinned` 置顶优先、`newest` 最新优先、`oldest` 最早优先。文章列表默认 `pinned`，索引和 RSS 默认 `newest` |

数据库包含销售渠道、发布日期、置顶、分类及标签关联索引。全文索引用分页读取，关键词查询使用 Shopware DAL。

## 原生 Admin MCP

连接 `/api/_mcp?toolsets=inocean-blog`，并在 Shopware 集成（Integration）的 MCP Allowlist 中授权所需工具，同时为角色分配相应的 Blog 与 Tag 权限：

| 工具名 | 用途 | 关键参数与行为 |
| --- | --- | --- |
| `inocean-blog-post-list` | 检索与筛选博客文章（含草稿与标签） | `query`、`salesChannelId`、`categoryId`、`tagId`、`tagName`、`active`、`pinned`、`limit`、`offset` |
| `inocean-blog-post-write` | 创建或更新博客文章并直接绑定标签 | 具名参数 `id`、`title`、`author`、`salesChannelId`、`excerpt`、`content`、`categoryId`、`coverId`、`videoId`、`active`、`pinned`、`indexable`、`publishedAt`、`metaTitle`、`metaDescription`、`slug`、`tagIds`、`tagNames`、`dryRun`（默认 `true`）。当 `tagNames` 包含尚不存在的标签时自动创建并关联 |
| `inocean-blog-category-list` | 列出与搜索博客分类及文章数 | `query`、`limit`、`offset` |
| `inocean-blog-category-write` | 创建或更新博客分类 | `id`、`name`、`description`、`position`、`dryRun`（默认 `true`） |
| `inocean-blog-tag-list` | 列出与搜索 Shopware 共享标签及博客使用计数 | `query`、`usedInBlogOnly`、`limit`、`offset` |
| `inocean-blog-tag-create` | 创建 Shopware 共享标签（支持按名称忽略大小写去重） | `name`、`deduplicateByName`（默认 `true`）、`dryRun`（默认 `true`） |

所有写入工具默认 `dryRun: true`（校验并回滚），确认无误后传 `dryRun: false` 保存。使用请求头 `sw-language-id` 读取或编辑指定语言的译文。也可配合 Shopware 原生 `shopware-entity-search`、`shopware-entity-read` 等实体工具使用。[Shopware MCP 文档](https://developer.shopware.com/docs/products/tools/mcp-server/intro.html)

## 卸载

卸载并取消 **Keep user data** 会清理全部五张 `ino_blog_*` 表、文章、翻译、分类、标签关联、博客 SEO URL 和模板。标签关联表先于文章表删除。Shopware 共享标签和媒体库文件继续由 Shopware 管理。使用 `--keep-user-data` 可保留博客数据用于重装。
