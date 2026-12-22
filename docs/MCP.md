# MCP tools and workflows

Connect to the configured service origin and optional prefix followed by `/mcp` using Streamable HTTP. Send the configured bearer credential or complete the documented OAuth flow. The server publishes JSON schemas through MCP discovery; use those schemas rather than assuming every client presents inputs identically.

Keep credentials and preview/review URLs private. Test a disposable site before enabling production publishing; see [deployment hardening and verification](../INSTALL.md#production-security-hardening). An approval page loading successfully does not by itself establish that publication or rollback succeeds.

## MCP tools

StaticMate exposes exactly eleven tools:

| Tool | Purpose | Approval boundary |
| --- | --- | --- |
| `inspect_site` | List one public directory, with pagination. | Read-only |
| `read_file` | Read an allowed text file and return its SHA-256 hash. | Read-only |
| `create_preview` | Create a draft containing one new article. | Does not publish |
| `edit_article` | Open an existing article with its original HTML and SHA-256. | Does not publish |
| `update_preview` | Replace only the draft article at the same preview URL. | Review the new revision |
| `upload_image` | Transfer and privately stage one JPEG, PNG, or WebP for a draft. | Does not publish |
| `list_images` | List the images staged for one draft. | Does not publish |
| `remove_image` | Remove one privately staged image. | Does not publish |
| `request_publication` | Freeze a complete package and return its browser review URL. | Cannot publish |
| `request_rollback` | Freeze the exact reverse of an active publication. | Cannot roll back |
| `get_request_status` | Read pending, published, failed, or stale request state. | Read-only |

`inspect_site` accepts `directory`, `offset`, and `limit` (1–200). When `truncated` is true, repeat it with the same directory and limit and use `nextOffset` as the next offset. `read_file` supports HTML, CSS, JavaScript, XML, JSON, and text. Publishing may replace only configured existing HTML, XML, JSON, or text files.

`create_preview` and `update_preview` accept either standalone complete `html` with **no title/markdown**, or both `title` and `markdown` with **no html**. Full HTML must contain an explicit `<head>`. New Markdown articles require a configured template containing `{{title}}` and exactly one `{{content}}`, or the OSJ profile. Editing previews also accept the targeted mode described below. `request_publication` accepts `id`, the current `revision`, optional selected `imageIds`, and an optional `replacements` list whose entries contain `path`, `content`, and `expectedSha256`.

`upload_image` accepts exactly one source: a ChatGPT file object in `file`, or bounded canonical Base64 in `base64`. The file object uses OpenAI's documented `_meta["openai/fileParams"]` descriptor and contains `download_url`, `file_id`, optional `mime_type`, and optional `file_name`. StaticMate treats all four values as untrusted; the opaque `file_id` is provenance only. Direct file transfer depends on client support. Uploaded images work in the tested MCP flow, but generated-image transfer and other clients still need client-specific verification.

## Editing published articles

Refresh the ChatGPT connector's tools after upgrading so it discovers `edit_article` and the extended `update_preview` schema. Reconnecting is necessary only if its discovery cache does not refresh. Existing OAuth grants and tokens are retained.

Open the relative **file path**, for example:

```json
{"articlePath":"build-diary/example-article/index.html"}
```

`edit_article` returns `id`, `revision`, `operation:"edit"`, `articlePath`, `originalSha256`, the unchanged HTML in `content`, `previewUrl`, `changesUrl` and `articleUrl`. The article must satisfy the configured article policy. Generic sites need an article directory or an explicitly allowed article; OSJ also enforces its category/slug article path. An HTML article document is required; this is not an arbitrary-file editor. Opening a preview has no public side effects, and requesting publication of an unchanged edit is rejected.

Choose one `update_preview` input mode:

| Mode | Arguments alongside `id` | Intended use |
| --- | --- | --- |
| Targeted edit | `patches`, `metadata`, `featuredImage`, and/or `removeFeaturedImage` | Preserve legacy HTML, TOC, custom elements and layout. Each `{find,replace}` patch must match exactly once. |
| Full HTML | `html` only | Deliberately supply the complete revised document. |
| Markdown | `title` **and** `markdown` only | Deliberately replace the entire `entry-content` region; surrounding article layout and identity remain. This can remove custom elements inside that region. |

Targeted mode is available only on an `edit_article` preview. `metadata` supports `title` and `description`; description also supplies the existing OSJ listing excerpt. These updates synchronise the page title, social metadata and article structured data. Use exact patches for headings, links, paragraphs, related/series navigation and other existing HTML fields. For an intentional category/tag change, patch the article's `category-SLUG` / `tag-SLUG` classes and its visible taxonomy links/labels and relevant structured data together. Existing taxonomy archives are updated automatically. Owners can enable [new tag archives](#optional-tag-archives) for the OSJ profile.

For example, a typo correction:

```json
{"id":"<preview-id>","patches":[{"find":"a small typo","replace":"a small correction"}]}
```

For a featured image, first call the existing `upload_image` with that preview's `id` and the native `file` object or Base64. Then call:

```json
{"id":"<preview-id>","featuredImage":{"imageId":"<staged-image-id>","alt":"Description of the image"}}
```

This uses the OSJ theme's original `div.featured-image` immediately after the article header. It updates the visible image, dimensions, alternative text, Open Graph, Twitter/X and relevant article/WebPage structured data. `removeFeaturedImage:true` removes those references; it cannot be combined with `featuredImage`. Previously published image files are retained when replacing/removing references. Inline images use exact HTML patches with the final `url` from `upload_image`; Markdown body replacement can use that URL too. Private previews rewrite staged URLs to the protected asset route, while publication keeps final public URLs. The native file metadata and Base64 formats are unchanged; remote downloads remain subject to exact-host allowlisting, global-address validation, DNS pinning, TLS verification and fail-closed transport configuration. Hostnames remain environment-specific private configuration.

Review the latest preview, then call `request_publication` with its exact current `revision` and **all referenced staged `imageIds`**. OSJ generates listing changes automatically; omit manual `replacements`. The password-protected review explicitly labels an existing-article update, identifies destinations and staged images, and shows changed source regions plus complete before/proposed sources. Independent browser approval remains mandatory. No public file changes before approval.

Edits preserve the canonical URL, slug/path, original publication date, author, HTML post identifiers and structured-data identity. A changed preview receives a modification timestamp that is frozen with the approved revision. OSJ replaces existing homepage, category, author and tag timeline entries in place across existing pagination, updates existing RSS entries without changing GUID/publication date, updates sitemap `lastmod` and the existing search record, and omits unchanged listing files. An old article absent from RSS stays absent. Intentional taxonomy moves redistribute cards chronologically and update pagination using existing archive templates. By default, every affected existing file must appear in the owner's editable list. New pagination pages require the corresponding archive index on that list.

With the optional OSJ profile, setting `osj_manage_pagination` to `true` in private configuration also allows the planner to update and retire pages 2 through 30 of an authorised archive. For example, listing `build-diary/index.html` covers `build-diary/page/2/index.html` and leaves sibling and nested archives outside that permission. Only generated index pages qualify. Changes still appear in the same approval and rollback. Changing the setting invalidates existing preview revisions and pending publication requests.

The original article SHA-256 is checked before preparing a request and frozen before-bytes are rechecked under the publication lock at approval. A competing edit or external change causes rejection. Reopen with `edit_article` and reapply the intended changes against the current article; there is no silent overwrite or automatic rebase. Preview revisions, approval expiry, password/CSRF checks, transactional recovery and rollback concurrency checks still apply.

`request_rollback` reverses an edit by restoring its original article and affected listings, rather than deleting the article. Newly installed staged images are reversed with the same transaction. Rollback refuses files changed by later work. Existing draft/request/publication formats remain readable: new edit fields are optional, older drafts default to creation, and old publication/rollback records use the same before/after snapshots. No state migration or invalidation is required.

## Optional tag archives

The OSJ profile can add an article to existing tag archives and create missing ones. Generic sites and managed document adapters keep their existing file rules. Both archive options are off by default.

1. Copy [the example template](../examples/tag-archive.html) into the static site as `templates/tag.html`. Adapt the branding, navigation and CSS to your site. Use only public content in this file. Keep the title separator, body class, canonical link, empty timeline and pagination element in the example.
2. Add the following settings to your existing private configuration. A template path is relative to the site root. The template uses `{{tag}}` for escaped display text, `{{slug}}` for the URL segment and `{{canonical}}` for the absolute URL. Use those placeholders only in HTML text or quoted attributes.

   ```json
   {
       "site_profile": "osj",
       "osj_manage_pagination": true,
       "osj_tag_template": "templates/tag.html"
   }
   ```

3. Add the existing `wp-sitemap-taxonomies-post_tag-1.xml` to the editable list with `php bin/configure-site.php --add-editable wp-sitemap-taxonomies-post_tag-1.xml`. Review the dry run, then repeat with `--apply`. The sitemap must be a standard XML sitemap URL set. The service account needs to read the template and write to the tag and sitemap directories.
4. Use a full HTML preview with matching classes and visible footer links, or edit an existing article. Here is the relevant fragment.

   ```html
   <article class="post category-build-diary tag-php-tools">
       <div class="entry-content"><p>Article body</p></div>
       <footer>
           <div class="post-tags"><a rel="tag" href="/tag/php-tools/">PHP Tools</a></div>
       </footer>
   </article>
   ```

The planner takes tag slugs from the main article's classes. Each new tag needs one matching footer link. Use lowercase ASCII letters and digits separated by single hyphens, up to 80 characters. The visible label supplies the capitalisation. A link in the article body alone cannot create an archive.

Setting `osj_tag_template` authorises the planner to maintain the exact `tag/SLUG/index.html` files for the article's previous and proposed tags. The permission lasts for that request and the editable list stays unchanged. New directories, cards and sitemap entries appear in the same review. An occupied destination, duplicate sitemap entry or missing archive for a previously used tag stops the request. Removing the last article leaves the tag index in place. A rollback of the original creation removes the new files and empty directories if they still match the approved state.

## Generic publication example

Call `inspect_site`, then `read_file` for any existing file you intend to replace. Create a draft with `{"articlePath":"articles/example.html","html":"<!doctype html><html><head><title>Example</title></head><body><h1>Example</h1></body></html>"}`. Use the returned `id` and current `revision` in `request_publication`, along with selected `imageIds` and any explicit existing-file replacements using `expectedSha256` from `read_file`. Review the preview, open the returned review URL yourself and approve only after reviewing all source changes. Check `get_request_status`; for a rollback, use the returned publication ID in `request_rollback` and independently approve that request. The relative article path must be within the configured local policy.
