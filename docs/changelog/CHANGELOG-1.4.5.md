# Basehim 1.4.5

A patch on the 1.4 line: BH-DEC-16 (an app's "not found" page was indexable)
and BH-DEC-17 (media remembers the post it was uploaded from). One migration,
`029_media_post_index` (an index on a column that was already there).

## BH-DEC-16: an app's missing page told search engines to index it

**Problem.** `SitePage::notFound()` renders the theme's 404 template through
`SitePageController`. That controller's `seoContext()` typed every app page
"other", the 404 template included. The SEO head treats only type `404` as
a missing page, so an app's missing page went out with:

- `index, follow`;
- a canonical link to its own address;
- `og:url` and a `WebPage` node.

All of this with status 404. Search engines were asked to keep pages that
don't exist; on cloudhim.com, any mistyped `/apps/…` address.

**Fix.** `SitePageController::seoContext()` keeps type `404` for the 404
template, so the page gets core's 404 head: `noindex`, no canonical, no
`og:url`, no `WebPage` node. Other app pages are unchanged. The 410 and 451
pages of the redirect rules use the same template and get the same head.

## BH-DEC-17: media uploaded from a post is remembered for it

**Problem.** A file uploaded in the editor (an image or gallery block, a file
dropped on the canvas) went to the library with no link to the post. Once it
was taken out of the post, finding it again meant searching the whole
library. `{media}.post_id` has been in the schema since 1.0 and was never
written.

**Fix.**

- **Recording.** `MediaService::postForUpload($user, $postId)` returns the
  post id when the post exists, isn't in the trash and the user may edit it
  (`PostEditorService::canEdit()`), else null. Uploads fill `post_id` with
  it:
  - `media.upload` takes `post_id`;
  - so does `POST /admin/media/upload`;
  - an app passes it in `api()->media()->fromUpload()`'s `$meta`, kept when
    the post exists.

  An id that doesn't qualify is dropped; the upload itself never fails over
  it.
- **Listing.** `media.list` takes `post_id`, and `ids` (a comma list of
  files not filed yet). The type counts follow the same filter. In
  `MediaRepository::where()` the two are joined with OR; an empty `ids`
  matches nothing.
- **A new post.** It has no id until its first save. `media.js` remembers its
  uploads and files them when the post gets one:
  - after an AJAX draft save (`bh:post-saved`), with the new `media.attach`;
  - after a full form save, through the form's new `media_attach` field,
    which `PostController::store()` reads (`attachUploads()`).

  `MediaService::attachToPost()` files only the user's own files from the
  last 24 hours that aren't under a post yet, at most 200 at a time.
  `media.attach` refuses a post the user can't edit.
- **Picker.** The post editor declares its post
  (`BasehimMedia.post = {id, label}`), and `media.js` sends that id with every
  upload made on the screen. On such a screen the picker has a
  **This post's uploads** filter ("This page's uploads", "This project's
  uploads"), once the post has uploads. Its empty state reads "Nothing has
  been uploaded to this post yet."
- **Draft save.** `draftPayload()` skips `media_attach`. A form field the
  draft save doesn't know makes it fall back to a full page submit, and the
  new field would otherwise have done that on every Ctrl+S.
- **Index.** Migration `029_media_post_index` adds `idx_post (post_id,
  created_at)` to `{media}`. Safe to repeat.

Files stay under their post when they're taken out of it and when the post
is deleted: the filter answers "what was uploaded here".

**Files**

- `app/Http/Controllers/Web/SitePageController.php`
- `app/Services/MediaService.php`, `app/Repositories/MediaRepository.php`
- `app/Http/Controllers/Ajax/MediaActions.php`, `routes/ajax.php`
- `app/Http/Controllers/Admin/MediaController.php`, `app/Http/Controllers/Admin/PostController.php`
- `app/Core/Api/MediaApi.php`
- `admin/assets/js/media.js`, `admin/assets/js/block-editor.js`, `admin/views/posts/edit.php`
- `admin/assets/css/src/media-picker.css`, `admin/assets/css/media-picker.css`
- `database/migrations/029_media_post_index.sql` (new)
- `docs/MEDIA-EXTENSIONS.md`, `APP-AJAX.md`, `PUBLIC-ROUTES.md`
- `index.php` (version)

## Tests

- `tests/Unit/Release145Test.php`: version; the 404 type for the 404
  template only; the `post_id` and `ids` filters and an empty list; the
  editor and draft-save wiring; the migration exists.
- `tests/Integration/Release145Test.php`:
  - an app's missing page is noindex, with no canonical or `og:url`, while
    its real pages keep theirs;
  - an upload is filed under the uploader's own post and under another's
    for an editor, not for an author or for a missing post, and still
    succeeds;
  - `media.list` by post and by pending ids, and nothing for an empty list;
  - `media.attach` files only the user's recent loose files, leaves filed
    ones alone, and refuses a post they can't edit;
  - a new post saved with the form files the earlier uploads;
  - an app's `post_id` is kept only for a post that exists.
- Checked in Chrome on a real server: on a new post, an upload through
  `BasehimMedia.uploadFile` was filed under the post at its first draft
  save, and the picker's "This post's uploads" showed exactly it, with no
  script errors.
