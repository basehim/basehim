# Basehim 1.4.6

A patch on the 1.4 line: BH-DEC-18 (uploads from a saved post were refused).
No migration.

## BH-DEC-18: uploads from a saved post failed with "Some fields are not valid."

**Problem.** 1.4.5 (BH-DEC-17) made the post editor's uploads carry the post
they came from. `media.js` `uploadData()` added it as
`d.post_id = String(pid)`, and `media.upload` declares
`'post_id' => 'int|min:1'`.

A gateway upload's `data` is a JSON field, and JSON types are strict outside
GET query strings (`AjaxGateway` validates with `$fromQuery` only for GET).
So `"1424"` was refused with 422 `VALIDATION_FAILED`, "Some fields are not
valid.", and the file was not stored.

- Every upload from a post that had already been saved failed: an image or
  gallery block, a file dropped on the canvas, the picker's upload.
- A new post's uploads worked until its first save (no id, no `post_id`),
  which is why it looked intermittent: in a gallery of nine, the uploads that
  started after the autosave all failed.
- The 1.4.5 tests sent `post_id` as a PHP int, so they never ran the
  browser's payload.

**Fix.** `uploadData()` sends `post_id` as a number:
`parseInt(opts.post_id ?? currentPostId(), 10)`, and only when it is above 0.

- A caller's numeric string (`uploadFile(file, { post_id: el.dataset.post })`)
  still works.
- Anything that isn't a positive number is left out, as for a new post,
  instead of failing the upload.
- The server's rule is unchanged: `media.upload` keeps `post_id` an int, and
  the gateway's strict JSON types are not loosened.
- The legacy route (`POST /admin/media/upload`, FormData) was not affected.
  `MediaService::postForUpload()` accepts its string.
- `media.js` is loaded with `?v=<version>`, so browsers fetch the fixed file
  after the update. A post editor left open across the update keeps the old
  script until it is reloaded.

**Files**

- `admin/assets/js/media.js`: `uploadData()`.
- `docs/MEDIA-EXTENSIONS.md`: `uploadFile()` `post_id` accepts a number or
  numeric string and is sent as a number.
- `docs/APP-AJAX.md`: strict JSON types apply to an upload's `data` too.
- `index.php`: 1.4.6.

**Tests**

- `tests/js/media-upload-data.test.js` + `tests/Unit/MediaUploadDataJsTest.php`
  (new). These run the real `media.js` in Node with a stubbed
  `Basehim.ajax.upload` and check what it sends:
  - `post_id` is the number 1424 from a saved post;
  - a string id from `BasehimMedia.post` or the caller is sent as a number;
  - no `post_id` for a new post, `'abc'` or `-3`;
  - nine parallel uploads (a gallery) all carry it.
  All four fail on 1.4.5's `media.js`.
- `tests/Integration/Release146Test.php` (new). Real multipart requests:
  - a numeric `post_id` is filed under the post;
  - a string `post_id` gets 422 naming the field (the contract the uploader
    must meet);
  - no `post_id` still uploads.
- `tests/Unit/Release145Test.php`: the source check for the editor's upload
  field looked for `d.post_id = String(pid)`, the line that caused this bug. It
  now looks for the numeric form.
- `tests/Unit/Release146Test.php` (new): the version, changelog and notes;
  `media.upload` still declares `post_id` an int and `media.js` no longer
  stringifies it.
