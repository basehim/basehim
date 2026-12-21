<?php
declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Request;
use App\Core\Response;
use App\Http\Controllers\Controller;
use App\Services\PostService;
use App\Services\CommentService;
use App\Services\SeoService;

class PostController extends Controller
{
    use RendersTheme;

    public function show(Request $request, string $slug): Response
    {
        /** @var PostService $posts */
        $posts = $this->app->make(PostService::class);
        /** @var \App\Services\SettingService $settings */
        $settings = $this->app->make(\App\Services\SettingService::class);

        $post = $posts->findBySlug($slug);

        if (!$post || $post['type'] !== 'post') {
            return $this->notFound('Post not found');
        }
        // Unpublished posts are visible only to a signed-in user who may edit
        // them (draft preview). Everyone else gets the same 404 as before, so a
        // draft URL reveals nothing about whether it exists.
        $isPreview = false;
        if ($post['status'] !== 'published') {
            if (!$this->canPreview($post)) {
                return $this->notFound('Post not found');
            }
            $isPreview = true;
        }

        // Honor the permalink structure setting. The canonical URL for a post
        // depends on `permalinks.structure`:
        //   pretty   → /posts/{slug}             (no redirect needed)
        //   category → /{category-slug}/{slug}   (must redirect away from /posts/...)
        //   flat     → /{slug}                   (must redirect away from /posts/...)
        // Helpers::postUrl() already encodes this logic and falls back to
        // /posts/{slug} when no primary category exists, so we only issue a
        // redirect when the canonical URL actually differs from the URL the
        // visitor asked for.
        //
        // Not for a preview. An unpublished post has no public address to
        // consolidate on, and a 301 is cached by the browser permanently, so
        // redirecting a draft is wrong twice over. It also broke Preview
        // outright: with category permalinks and a category assigned, or with
        // flat permalinks at all, the draft was sent to a URL that did not
        // serve previews and answered 404. The admin's Preview button links
        // here, so this is where a preview renders.
        $structure = $settings->get('permalinks', 'structure', 'pretty');
        if (!$isPreview && ($structure === 'flat' || $structure === 'category')) {
            $canonical = \App\Core\Helpers::postUrl($post);
            if ($canonical !== '' && $canonical !== '/posts/' . $post['slug']) {
                return Response::redirect($canonical, 301);
            }
        }

        // Track view (best-effort, non-blocking-ish). An editor checking a
        // draft is not a reader.
        if (!$isPreview) {
            try { $posts->incrementViewCount((int)$post['id']); } catch (\Throwable $e) {}
        }

        /** @var CommentService $comments */
        $comments = $this->app->make(CommentService::class);
        /** @var SeoService $seo */
        $seo = $this->app->make(SeoService::class);

        $approvedComments = $comments->forPost((int)$post['id'], 'approved');
        $seoMeta = $seo->forPost((int)$post['id']);

        // Run the post body through the `post.content` filter so apps
        // can wrap, append to, or transform the rendered content.
        /** @var \App\Core\HookRegistry $hooks */
        $hooks = $this->app->make(\App\Core\HookRegistry::class);
        $post['content'] = $hooks->applyFilters('post.content', (string)($post['content'] ?? ''), $post);

        return $this->renderTheme('single', [
            'post' => $post,
            'terms' => $posts->terms((int)$post['id']),
            'comments' => $approvedComments,
            'comments_count' => count($approvedComments),
            'is_preview' => $isPreview,
            'comments_open' => $post['comment_status'] === 'open',
            'seo' => [
                'title' => !empty($seoMeta['meta_title']) ? $seoMeta['meta_title'] : $post['title'],
                'description' => !empty($seoMeta['meta_description']) ? $seoMeta['meta_description'] : ($post['excerpt'] ?? ''),
                /*
                 * A manual override always wins. Otherwise the canonical is
                 * derived from the same postUrl() logic that decides where to
                 * redirect from /posts/{slug} — so the tag and the redirect can
                 * never disagree about which URL is authoritative. Previously
                 * no post on the site emitted a canonical tag at all unless an
                 * editor filled in the SEO field by hand, which meant the 301
                 * was the only signal Google had, with nothing on the page
                 * reinforcing it when a crawl bypassed the redirect.
                 */
                'canonical' => !empty($seoMeta['canonical_url'])
                    ? $seoMeta['canonical_url']
                    : (\App\Core\Request::serverIsSecure() ? 'https' : 'http')
                        . '://' . ($_SERVER['HTTP_HOST'] ?? '')
                        . rtrim((defined('BASEHIM_BASE') ? BASEHIM_BASE : ''), '/')
                        . \App\Core\Helpers::postUrl($post),
                // A preview must never be indexed, whatever the post's own setting says.
                'robots' => $isPreview ? 'noindex,nofollow' : ($seoMeta['robots'] ?? 'index,follow'),
                'og_title' => !empty($seoMeta['og_title']) ? $seoMeta['og_title'] : $post['title'],
                'og_description' => !empty($seoMeta['og_description']) ? $seoMeta['og_description'] : ($post['excerpt'] ?? ''),
            ],
            'csrf' => new \App\Core\LazyCsrf(),   // no session until a theme prints it (1.4.3, BH-DEC-10)
        ]);
    }
}
