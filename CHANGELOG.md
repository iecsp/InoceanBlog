# Changelog

## 1.2.1

- Headless 销售渠道在索引 `ino_blog_post.seo-url` 时，会为 `sales_channel_language` 里每一种没有 External storefront 域名的语言写入 canonical `seo_url`。Store API 的 `seoPath` 和 `/store-api/ino-blog/resolve?path=blog/<slug>` 不再因为缺少该域名而为空或 404。
- 模板仍先用渠道上的 headless 模板，否则用 `sales_channel_id IS NULL` 的默认模板。空 slug 继续回退到截断后的标题加文章 ID。路径用与 Shopware `SeoUrlGenerator` 相同的 `slugifyurlencode` 转义。
- 已有 External storefront 域名的语言仍由 Shopware 核心 `SeoUrlUpdater` 生成，不会重复写入。
- 绝对 `canonicalUrl`、RSS 和 sitemap 仍然需要每种语言一个 External storefront 域名（见 `PublishedPosts::domain()`）。升级后请运行 `bin/console dal:refresh:index --only=ino_blog_post.seo-url`。
